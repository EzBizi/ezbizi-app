import 'dart:convert';
import 'dart:io';

import 'package:path_provider/path_provider.dart';

/// One JSON file of strings, read once and kept in memory.
Map<String, String>? _cache;

/// What this run wrote: true before the file is read, and kept over it.
final Map<String, String?> _written = {};

Future<File> _file() async =>
    File('${(await getApplicationSupportDirectory()).path}/device_prefs.json');

Future<Map<String, String>> _load() async {
  if (_cache case final c?) return c;
  try {
    final f = await _file();
    final raw = await f.exists() ? jsonDecode(await f.readAsString()) : null;
    return _cache = _over({
      if (raw is Map)
        for (final e in raw.entries)
          if (e.value is String) '${e.key}': e.value as String,
    });
  } catch (_) {
    return _cache = _over({}); // No folder (a test) or a bad file.
  }
}

Map<String, String> _over(Map<String, String> m) {
  for (final e in _written.entries) {
    e.value == null ? m.remove(e.key) : m[e.key] = e.value!;
  }
  return m;
}

Future<String?> read(String key) async =>
    _written.containsKey(key) ? _written[key] : (await _load())[key];

Future<void> write(String key, String? value) async {
  _written[key] = value;
  final all = await _load();
  value == null ? all.remove(key) : all[key] = value;
  try {
    await (await _file()).writeAsString(jsonEncode(all));
  } catch (_) {
    // Remembered for this run only.
  }
}
