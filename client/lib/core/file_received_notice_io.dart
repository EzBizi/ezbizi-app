import 'dart:io';

import 'file_access_service.dart';
import 'os_notifications.dart';

const _openFolder = 'open-folder:';

/// A file sent to this PC is never silent: a toast "(sender) sent you
/// (name). Saved to (folder)." whose click opens Explorer on it; with toasts
/// off (or not allowed) Explorer opens on it straight away instead.
void install() {
  if (!Platform.isWindows) return;
  OsNotifications.payloadHandlers[_openFolder] = _reveal;
  FileAccessService.onReceived = (sender, name, savedPath) {
    final folder = File(savedPath).parent.path;
    final where = folder.toLowerCase().endsWith(r'\desktop') ? 'Desktop' : folder;
    if (OsNotifications.canShow) {
      OsNotifications.show(
        id: savedPath.hashCode & 0x7fffffff,
        title: '$sender sent you $name',
        body: 'Saved to $where. Click to open the folder.',
        payload: '$_openFolder$savedPath',
      );
    } else {
      _reveal(savedPath);
    }
  };
}

void _reveal(String path) {
  // `/select,` opens the folder with the file highlighted.
  Process.start('explorer.exe', ['/select,', path]);
}
