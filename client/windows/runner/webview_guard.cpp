#include "webview_guard.h"

#include <tlhelp32.h>

#include <map>
#include <set>
#include <string>
#include <vector>

namespace {

// HWND -> first tick it was seen on screen.
std::map<HWND, ULONGLONG> g_suspects;
std::set<HWND> g_reported;

std::set<DWORD> OurChildProcesses() {
  std::set<DWORD> ours;
  const DWORD self = GetCurrentProcessId();
  HANDLE snap = CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0);
  if (snap == INVALID_HANDLE_VALUE) return ours;
  std::vector<std::pair<DWORD, DWORD>> all;  // pid, parent
  PROCESSENTRY32W e{sizeof(e)};
  for (BOOL ok = Process32FirstW(snap, &e); ok; ok = Process32NextW(snap, &e)) {
    all.emplace_back(e.th32ProcessID, e.th32ParentProcessID);
  }
  CloseHandle(snap);
  std::set<DWORD> frontier{self};
  // ponytail: repeated sweeps over a few hundred processes; WebView2 is 2-3 levels deep.
  for (bool grew = true; grew;) {
    grew = false;
    for (const auto& [pid, parent] : all) {
      if (frontier.count(parent) && !frontier.count(pid) && pid != 0) {
        frontier.insert(pid);
        grew = true;
      }
    }
  }
  frontier.erase(self);
  return frontier;
}

struct Scan {
  std::set<DWORD> pids;
  std::vector<HWND> on_screen;
};

BOOL CALLBACK Visit(HWND h, LPARAM l) {
  auto* scan = reinterpret_cast<Scan*>(l);
  DWORD pid = 0;
  GetWindowThreadProcessId(h, &pid);
  if (!scan->pids.count(pid) || !IsWindowVisible(h)) return TRUE;
  RECT r;
  if (!GetWindowRect(h, &r) || r.right - r.left <= 1 || r.bottom - r.top <= 1) {
    return TRUE;
  }
  if (MonitorFromRect(&r, MONITOR_DEFAULTTONULL) == nullptr) return TRUE;
  scan->on_screen.push_back(h);
  return TRUE;
}

}  // namespace

void WebViewGuardCheck(flutter::MethodChannel<flutter::EncodableValue>* report) {
  Scan scan{OurChildProcesses(), {}};
  if (scan.pids.empty()) {
    g_suspects.clear();
    return;
  }
  EnumWindows(Visit, reinterpret_cast<LPARAM>(&scan));
  const ULONGLONG now = GetTickCount64();
  std::map<HWND, ULONGLONG> still;
  for (HWND h : scan.on_screen) {
    auto seen = g_suspects.find(h);
    if (seen == g_suspects.end() || now - seen->second < 20000) {
      still[h] = seen == g_suspects.end() ? now : seen->second;
      continue;
    }
    RECT r;
    GetWindowRect(h, &r);
    char cls[128] = "";
    GetClassNameA(h, cls, 128);
    SetWindowLongPtrW(h, GWL_EXSTYLE,
                      GetWindowLongPtrW(h, GWL_EXSTYLE) | WS_EX_TRANSPARENT | WS_EX_LAYERED);
    SetWindowPos(h, nullptr, 32767, 32767, 1, 1,
                 SWP_NOZORDER | SWP_NOACTIVATE | SWP_NOOWNERZORDER);
    if (report != nullptr && g_reported.insert(h).second) {
      const std::string c(cls);
      report->InvokeMethod(
          "webviewParked",
          std::make_unique<flutter::EncodableValue>(
              "rect " + std::to_string(r.left) + "," + std::to_string(r.top) + " " +
              std::to_string(r.right - r.left) + "x" + std::to_string(r.bottom - r.top) +
              " class " + c));
    }
  }
  g_suspects.swap(still);
}
