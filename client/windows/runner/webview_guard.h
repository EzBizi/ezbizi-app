#ifndef RUNNER_WEBVIEW_GUARD_H_
#define RUNNER_WEBVIEW_GUARD_H_

#include <flutter/encodable_value.h>
#include <flutter/method_channel.h>
#include <windows.h>

// Natalie 11-30 (suggestion 01a22ca3): clicks dead over part of the window,
// "depending on its size or where it is". A WebView2 host window of ours
// (msedgewebview2.exe, a child process) left visible ON screen swallows clicks
// there; webview_windows draws through a texture, so a healthy one is parked
// 1x1 off screen. This finds one that is not and parks it: seen on screen at
// two checks 20s+ apart (a dropdown open for a moment is left alone), it is
// moved 1x1 off screen and made click-through, and reported once on
// `webviewParked` with its rect (the measurement, without a probe on her PC).
// Platform thread only: called from the window's timer and move/size/focus.
void WebViewGuardCheck(flutter::MethodChannel<flutter::EncodableValue>* report);

#endif  // RUNNER_WEBVIEW_GUARD_H_
