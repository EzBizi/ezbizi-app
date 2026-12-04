import 'package:web/web.dart' as web;

Future<String?> read(String key) async {
  try {
    return web.window.localStorage.getItem(key);
  } catch (_) {
    return null; // A private mode that throws.
  }
}

Future<void> write(String key, String? value) async {
  try {
    value == null
        ? web.window.localStorage.removeItem(key)
        : web.window.localStorage.setItem(key, value);
  } catch (_) {}
}
