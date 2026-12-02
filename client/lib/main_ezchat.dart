// EzChat: the chat companion app (Jose, 2026-11-25: "separate the new
// Whatsapp style communication into it's own sister app ... easier to use for
// technician ... it would work under the same system though in terms of
// database, accounts, etc").
//
// Same repo, same backend, same EzBizi accounts. This entrypoint is the whole
// difference: sign in, then Chat and its calls, nothing else. Built with
// `-t lib/main_ezchat.dart` and the `ezchat` Android flavor / iOS target.

import 'dart:async';

import 'package:flutter/material.dart';

import 'core/api_client.dart';
import 'core/client_platform.dart';
import 'core/issue_reporter.dart';
import 'core/os_notifications.dart';
import 'core/push_registration.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'core/token_store.dart';
import 'core/version_gate.dart';
import 'screens/login_screen.dart';
import 'screens/phone/chat/chat_calls.dart';
import 'screens/phone/chat/chat_calls_list.dart';
import 'screens/phone/chat/chat_tab.dart';
import 'screens/phone/chat/chat_thread.dart';
import 'screens/update_required_screen.dart';
import 'widgets/broken_widget_card.dart';
import 'widgets/delete_account_card.dart';
import 'widgets/user_avatar.dart';

Future<void> main() async {
  IssueReporter.markLaunch();
  WidgetsFlutterBinding.ensureInitialized();
  await TokenStore.init();
  // Errors reach the staff console as EzBizi's do; EzChat sent none before
  // 12-01, so a grey chat on Jose's iPhone left no trace.
  IssueReporter.install();
  IssueReporter.module = 'ezchat';
  // One widget that throws draws a card, not a grey screen.
  BrokenWidgetCard.install();
  PushRegistration.app = 'ezchat';
  EzBiziTheme.isEzChat = true;
  // Accounts are made in EzBizi (an invitation); EzChat only signs in.
  LoginScreen.showCreateAccount = false;
  LoginScreen.chatOnly = true;
  runApp(const EzChatApp());
}

class EzChatApp extends StatefulWidget {
  const EzChatApp({super.key, this.api});

  /// A test passes its own client.
  final ApiClient? api;

  @override
  State<EzChatApp> createState() => _EzChatAppState();
}

class _EzChatAppState extends State<EzChatApp> {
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
    title: 'EzChat',
    debugShowCheckedModeBanner: false,
    theme: EzBiziTheme.ezChat(Brightness.light),
    darkTheme: EzBiziTheme.ezChat(Brightness.dark),
    themeMode: EzBiziTheme.modeFor(_session.me?.theme ?? 'system'),
    // The ring and the call above every screen, as in EzBizi.
    builder: (context, child) => Stack(
      children: [
        ?child,
        ChatCallLayer(api: _api, session: _session),
      ],
    ),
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
      return EzChatHome(api: _api, session: _session);
    }
    return LoginScreen(api: _api, session: _session, onCreateAccount: () {});
  }
}

/// Signed in: the chat list, a thread, a call. A role without Chat is told so.
class EzChatHome extends StatefulWidget {
  const EzChatHome({super.key, required this.api, required this.session});

  final ApiClient api;
  final Session session;

  @override
  State<EzChatHome> createState() => _EzChatHomeState();
}

class _EzChatHomeState extends State<EzChatHome> {
  int _tab = 0;
  bool _inChat = false;

  @override
  void initState() {
    super.initState();
    if (!ClientPlatform.isWeb) unawaited(PushRegistration.start(widget.api));
    // A tapped push or desktop notification opens its chat (Jose 11-27).
    OsNotifications.onClick = _tapped;
    unawaited(OsNotifications.listenForPushTaps());
    if (!ClientPlatform.isWeb) unawaited(OsNotifications.enable());
  }

  void _tapped(String? payload) {
    final chat = ChatTab.chatOf(payload);
    if (chat == null || !mounted) return;
    setState(() => _tab = 0);
    ChatTab.openFromNotification(payload);
  }

  @override
  void dispose() {
    if (OsNotifications.onClick == _tapped) OsNotifications.onClick = null;
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final me = widget.session.me!;
    final mayChat = me.permissions.contains('phone.chat.view');
    // Chats · Calls · You (design 213 B1).
    // The bar steps aside inside a chat, as WhatsApp's does.
    return Scaffold(
      bottomNavigationBar: !mayChat || _inChat
          ? null
          : _PillBar(
              key: const ValueKey('ezchat-bar'),
              index: _tab,
              onTap: (i) => setState(() => _tab = i),
            ),
      body: SafeArea(
        child: mayChat
            ? IndexedStack(
                index: _tab,
                children: [
                  ChatTab(
                    api: widget.api,
                    session: widget.session,
                    onOpenChanged: (open) => setState(() => _inChat = open),
                  ),
                  // Built when first opened, so it reads fresh calls then.
                  if (_tab == 1)
                    ChatCallsList(
                      api: widget.api,
                      // The (i) on a call opens its chat, on the Chats tab.
                      onOpenChat: (id) {
                        setState(() => _tab = 0);
                        ChatTab.openFromNotification('chat:$id');
                      },
                    )
                  else
                    const SizedBox(),
                  _You(session: widget.session),
                ],
              )
            : Center(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        Icons.forum_outlined,
                        size: 56,
                        color: theme.colorScheme.primary,
                      ),
                      const SizedBox(height: 12),
                      Text(
                        'Chat is not turned on for your role yet. An '
                        'administrator can turn it on under Settings › Roles '
                        'in EzBizi (Communication › Chat).',
                        key: const ValueKey('ezchat-no-access'),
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
      ),
    );
  }
}

/// You: who is signed in, light or dark, and signing out.
/// Chats · Calls · You as a floating pill, as WhatsApp's bar on iOS.
class _PillBar extends StatelessWidget {
  const _PillBar({super.key, required this.index, required this.onTap});

  final int index;
  final ValueChanged<int> onTap;

  static const _items = [
    (Icons.chat_bubble_outline, Icons.chat_bubble, 'Chats'),
    (Icons.call_outlined, Icons.call, 'Calls'),
    (Icons.person_outline, Icons.person, 'You'),
  ];

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(24, 4, 24, 10),
        child: Material(
          color: scheme.surfaceContainerHigh,
          elevation: 3,
          shadowColor: scheme.shadow.withValues(alpha: 0.3),
          borderRadius: BorderRadius.circular(36),
          child: Padding(
            padding: const EdgeInsets.all(6),
            child: Row(
              children: [
                for (final (i, item) in _items.indexed)
                  Expanded(
                    child: InkWell(
                      borderRadius: BorderRadius.circular(30),
                      onTap: () => onTap(i),
                      child: AnimatedContainer(
                        duration: const Duration(milliseconds: 180),
                        padding: const EdgeInsets.symmetric(vertical: 8),
                        decoration: BoxDecoration(
                          color: i == index
                              ? scheme.secondaryContainer
                              : Colors.transparent,
                          borderRadius: BorderRadius.circular(30),
                        ),
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Icon(
                              i == index ? item.$2 : item.$1,
                              color: i == index
                                  ? scheme.onSecondaryContainer
                                  : scheme.onSurfaceVariant,
                            ),
                            const SizedBox(height: 2),
                            Text(
                              item.$3,
                              style: theme.textTheme.labelSmall?.copyWith(
                                fontWeight: i == index
                                    ? FontWeight.w700
                                    : FontWeight.w500,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          ),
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
      key: const ValueKey('ezchat-you'),
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          'You',
          style: theme.textTheme.headlineMedium?.copyWith(
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: 16),
        // A big photo with the online dot, name and email under it (WhatsApp's
        // You tab, Jose's reference 11-28).
        Center(
          child: Stack(
            children: [
              UserAvatar(
                key: const ValueKey('ezchat-you-photo'),
                api: session.api,
                userId: me.id,
                name: me.name,
                hasAvatar: me.hasAvatar,
                radius: 52,
              ),
              Positioned(
                right: 4,
                bottom: 4,
                child: Container(
                  width: 22,
                  height: 22,
                  decoration: BoxDecoration(
                    color: theme.colorScheme.primary,
                    shape: BoxShape.circle,
                    border: Border.all(
                      color: theme.colorScheme.surface,
                      width: 3,
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: 12),
        Text(
          me.name,
          textAlign: TextAlign.center,
          style: theme.textTheme.titleLarge?.copyWith(
            fontWeight: FontWeight.w600,
          ),
        ),
        Text(
          me.email,
          textAlign: TextAlign.center,
          style: theme.textTheme.bodyMedium?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        const SizedBox(height: 20),
        Card(
          margin: EdgeInsets.zero,
          child: SwitchListTile(
            key: const ValueKey('ezchat-dark'),
            title: const Text('Dark mode'),
            value: !light,
            onChanged: (dark) => session.setPreference(
              'appearance.theme',
              dark ? 'dark' : 'light',
            ),
          ),
        ),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: SwitchListTile(
            key: const ValueKey('ezchat-show-preview'),
            secondary: const Icon(Icons.notifications_outlined),
            title: const Text('Show message text in notifications'),
            value: session.me?.preferences['chat.show_preview'] != false,
            onChanged: (on) => session.setPreference('chat.show_preview', on),
          ),
        ),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: ListTile(
            key: const ValueKey('ezchat-blocked'),
            leading: const Icon(Icons.block),
            title: const Text('Blocked contacts'),
            trailing: const Icon(Icons.chevron_right),
            onTap: () => showBlockedContacts(context, session.api),
          ),
        ),
        const SizedBox(height: 12),
        // Delete my account, above Sign out (App Review 5.1.1(v), 11-30):
        // EzBizi's own card, so the password, DELETE and sole-admin rules match.
        DeleteAccountCard(
          key: const ValueKey('ezchat-delete-account'),
          api: session.api,
          session: session,
        ),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: ListTile(
            key: const ValueKey('ezchat-sign-out'),
            leading: const Icon(Icons.logout),
            title: Text('Sign out ${me.name}'),
            onTap: session.logOut,
          ),
        ),
      ],
    );
  }
}
