import 'device_prefs_io.dart'
    if (dart.library.js_interop) 'device_prefs_web.dart'
    as store;

/// Small settings that belong to this device, not the account, and outlive a
/// restart: localStorage in a browser, a JSON file in the app's support
/// folder elsewhere. A read that fails is "not set"; a write that fails is
/// remembered for this run only.
abstract final class DevicePrefs {
  static Future<String?> read(String key) => store.read(key);
  static Future<void> write(String key, String? value) =>
      store.write(key, value);
}
