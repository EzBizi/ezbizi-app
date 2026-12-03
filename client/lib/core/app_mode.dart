import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../widgets/centred_page.dart';
import 'session.dart';
import 'theme.dart';

/// The companion apps inside EzBizi (Jose 12-02: "have the main EzBizi app
/// also contain the other apps, and if you click on the logo u get to switch
/// between them"). Picking one turns the signed-in shell into that app's own
/// home (main_ezchat / main_eztech / main_ezcall); its logo switches back.
/// EzClient is the customers' app, so it is never in the list.
enum AppMode {
  ezbizi('EzBizi', 'Everything'),
  ezchat('EzChat', 'Team chat and calls'),
  eztech('EzTech', 'Inspections and the clock, for the field'),
  ezcall('EzCall', 'Calls, texts and voicemail');

  const AppMode(this.label, this.blurb);
  final String label;
  final String blurb;
}

class AppModes {
  AppModes._();

  /// The mode on show. EzBizi until [load] says otherwise.
  static final mode = ValueNotifier<AppMode>(AppMode.ezbizi);

  /// True only inside the main EzBizi app, which draws the switcher. A
  /// companion app run on its own (its own store listing) has no switcher.
  static bool hosted = false;

  static const _key = 'ezbizi.app_mode';
  static const _storage = FlutterSecureStorage();

  /// The modes this person may open: the companion's own gate, so the switcher
  /// never offers an app that would open on "not turned on for your role".
  static List<AppMode> allowed(Session session) {
    final me = session.me;
    if (me == null) return const [AppMode.ezbizi];
    return [
      AppMode.ezbizi,
      if (me.permissions.contains('phone.chat.view')) AppMode.ezchat,
      if (me.reaches('field') || me.can('inspection.create')) AppMode.eztech,
      if (me.permissions.contains('phone.view')) AppMode.ezcall,
    ];
  }

  /// The last mode on this device (per device, not per account: a phone can
  /// live in EzTech while the office computer stays in EzBizi).
  static Future<void> load(Session session) async {
    try {
      final saved = await _storage.read(key: _key);
      final m = AppMode.values.where((m) => m.name == saved).firstOrNull;
      _apply(m != null && allowed(session).contains(m) ? m : AppMode.ezbizi);
    } catch (_) {
      _apply(AppMode.ezbizi);
    }
  }

  static Future<void> set(AppMode m) async {
    _apply(m);
    try {
      await _storage.write(key: _key, value: m.name);
    } catch (_) {
      // ponytail: an unwritable store only forgets the choice next launch.
    }
  }

  /// Back to EzBizi's look without forgetting the choice: the sign-in screen
  /// is EzBizi's, and the next sign-in on this device reopens the saved app.
  static void signedOut() => _apply(AppMode.ezbizi);

  /// Whether a shell being taken down should leave the phone desk running:
  /// on any switch between the apps while signed in. The new shell is built
  /// before the old one is disposed, so a stop() there would kill the line the
  /// new one just started; and a phone in EzChat or EzTech is still the same
  /// person's desk, so customers' calls keep ringing it (coexistence review
  /// 12-03: in EzChat the line aged out after 90 minutes). Signing out stops it.
  static bool keepDesk(Session session) => hosted && session.signedIn;

  /// The process-wide flags each companion's own main() sets, set and cleared
  /// here instead. PushRegistration.app stays 'ezbizi': the installed app is
  /// EzBizi's, so its push token is too.
  static void _apply(AppMode m) {
    EzBiziTheme.isEzChat = m == AppMode.ezchat;
    EzBiziTheme.isEzTech = m == AppMode.eztech;
    EzBiziTheme.isEzCall = m == AppMode.ezcall;
    // EzTech centres Review QR and New inspection on a phone (Jose 12-02).
    CentredPage.centreOnPhone = m == AppMode.eztech;
    mode.value = m;
  }
}
