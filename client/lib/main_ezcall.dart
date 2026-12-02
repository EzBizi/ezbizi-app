// EzCall: the calls-and-texts companion app (Jose, 2026-12-02: "the idea is
// basically like the ringcentral app so just the app focused on
// calls/messages with clients from our comm system with twilio").
//
// Same repo, same backend, same EzBizi accounts and permissions. This
// entrypoint is the whole difference: sign in, then the customer side of
// Communication (Dial, Recent calls, Messages, Voicemail) and the ringing desk,
// nothing else. Built with `-t lib/main_ezcall.dart` and EZBIZI_APP=ezcall.
//
// ponytail: part 1 reuses PhoneTab as it is; the layout follows UI-UX's
// approved render when it lands.

import 'dart:async';

import 'package:flutter/material.dart';

import 'core/api_client.dart';
import 'core/client_platform.dart';
import 'core/issue_reporter.dart';
import 'core/os_notifications.dart';
import 'core/phone_call_service.dart';
import 'core/push_registration.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'core/token_store.dart';
import 'core/version_gate.dart';
import 'screens/login_screen.dart';
import 'screens/phone/phone_tab.dart';
import 'screens/update_required_screen.dart';
import 'widgets/broken_widget_card.dart';
import 'widgets/delete_account_card.dart';
import 'widgets/identity_card.dart';
import 'widgets/incoming_call_bar.dart';

Future<void> main() async {
  IssueReporter.markLaunch();
  WidgetsFlutterBinding.ensureInitialized();
  await TokenStore.init();
  IssueReporter.install();
  IssueReporter.module = 'ezcall';
  BrokenWidgetCard.install();
  PushRegistration.app = 'ezcall';
  EzBiziTheme.isEzCall = true;
  // Accounts are made in EzBizi (an invitation); EzCall only signs in.
  LoginScreen.showCreateAccount = false;
  runApp(const EzCallApp());
}

class EzCallApp extends StatefulWidget {
  const EzCallApp({super.key, this.api});

  /// A test passes its own client.
  final ApiClient? api;

  @override
  State<EzCallApp> createState() => _EzCallAppState();
}

class _EzCallAppState extends State<EzCallApp> {
  late final ApiClient _api = widget.api ?? ApiClient();
  late final Session _session = Session(_api);
  final _versionGate = ValueNotifier<UpgradeRequired?>(null);

  @override
  void initState() {
    super.initState();
    if (IssueReporter.installed) IssueReporter.instance.attach(_api);
    _session.addListener(_changed);
    _versionGate.addListener(_changed);
    installVersionGate(_versionGate);
    _session.restore();
  }

  void _changed() {
    if (mounted) setState(() {});
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
    title: 'EzCall',
    debugShowCheckedModeBanner: false,
    theme: EzBiziTheme.ezCall(Brightness.light),
    darkTheme: EzBiziTheme.ezCall(Brightness.dark),
    themeMode: EzBiziTheme.modeFor(_session.me?.theme ?? 'system'),
    home: _home(),
  );

  Widget _home() {
    final blocked = _versionGate.value;
    if (blocked != null) {
      return UpdateRequiredScreen(
        notice: blocked,
        onTryAgain: () => _versionGate.value = null,
        onSignOut: _session.signedIn ? _session.logOut : null,
      );
    }
    if (!_session.restored) {
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }
    if (_session.signedIn) {
      return EzCallHome(api: _api, session: _session);
    }
    return LoginScreen(api: _api, session: _session, onCreateAccount: () {});
  }
}

/// Signed in: Phone (Dial · Team · Messages · Voicemail) and You. A role
/// without Communication is told so — same permission as in EzBizi.
class EzCallHome extends StatefulWidget {
  const EzCallHome({super.key, required this.api, required this.session});

  final ApiClient api;
  final Session session;

  @override
  State<EzCallHome> createState() => _EzCallHomeState();
}

class _EzCallHomeState extends State<EzCallHome> {
  int _tab = 0;

  bool get _mayPhone =>
      widget.session.me?.permissions.contains('phone.view') ?? false;

  @override
  void initState() {
    super.initState();
    if (!ClientPlatform.isWeb) unawaited(PushRegistration.start(widget.api));
    if (!ClientPlatform.isWeb) unawaited(OsNotifications.enable());
    // The desk: this handset rings for its lines, as EzBizi's does.
    if (_mayPhone) unawaited(PhoneCallService.current.start(widget.api));
  }

  @override
  void dispose() {
    PhoneCallService.current.stop();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final me = widget.session.me!;

    if (!_mayPhone) {
      return Scaffold(
        body: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.phone_outlined, size: 56, color: theme.colorScheme.primary),
                const SizedBox(height: 12),
                Text(
                  'Calls are not turned on for your role yet. An administrator '
                  'can turn them on under Settings › Roles in EzBizi '
                  '(Communication › Phone).',
                  key: const ValueKey('ezcall-no-access'),
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodyLarge,
                ),
                const SizedBox(height: 16),
                TextButton(
                  onPressed: widget.session.logOut,
                  child: Text('Sign out ${me.name}'),
                ),
              ],
            ),
          ),
        ),
      );
    }

    return Scaffold(
      bottomNavigationBar: NavigationBar(
        key: const ValueKey('ezcall-bar'),
        selectedIndex: _tab,
        onDestinationSelected: (i) => setState(() => _tab = i),
        destinations: const [
          NavigationDestination(
            icon: Icon(Icons.phone_outlined),
            selectedIcon: Icon(Icons.phone),
            label: 'Phone',
          ),
          NavigationDestination(
            icon: Icon(Icons.person_outline),
            selectedIcon: Icon(Icons.person),
            label: 'You',
          ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            // The ring and the call in progress, above every tab.
            IncomingCallBar(onOpenDial: () => setState(() => _tab = 0)),
            Expanded(
              child: IndexedStack(
                index: _tab,
                children: [
                  PhoneTab(api: widget.api, session: widget.session),
                  _You(session: widget.session),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _You extends StatelessWidget {
  const _You({required this.session});

  final Session session;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final me = session.me!;
    final light = EzBiziTheme.modeFor(me.theme) == ThemeMode.light;
    return ListView(
      key: const ValueKey('ezcall-you'),
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          'You',
          style: theme.textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 12),
        IdentityCard(api: session.api, session: session),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: SwitchListTile(
            key: const ValueKey('ezcall-dark'),
            title: const Text('Dark mode'),
            value: !light,
            onChanged: (dark) =>
                session.setPreference('appearance.theme', dark ? 'dark' : 'light'),
          ),
        ),
        const SizedBox(height: 12),
        // Delete my account above Sign out (App Review 5.1.1(v)).
        DeleteAccountCard(api: session.api, session: session),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: ListTile(
            key: const ValueKey('ezcall-sign-out'),
            leading: const Icon(Icons.logout),
            title: Text('Sign out ${me.name}'),
            onTap: session.logOut,
          ),
        ),
      ],
    );
  }
}
