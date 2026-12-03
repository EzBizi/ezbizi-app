// EzTech: the technicians' companion app (Jose 2026-12-02: "Technician Tools
// Only ... Inspection Tool, Inspection Report, Review QR Code, Profile, Clock
// In - Out ... GPS Tracking Capabilities and Recording as well").
//
// Same repo, backend and accounts as EzBizi, like EzChat (main_ezchat.dart).
// Built with `-t lib/main_eztech.dart` and EZBIZI_APP=eztech. Design 218
// option 1 (UI/UX). GPS tracking and the safety recording are EzBizi's own,
// started by MachineScope as EzBizi starts them; nothing is copied.

import 'dart:async';

import 'package:flutter/material.dart';
import 'widgets/app_switcher.dart';

import 'core/api_client.dart';
import 'core/client_platform.dart';
import 'core/soft_keyboard.dart';
import 'core/field_tracker.dart';
import 'core/issue_reporter.dart';
import 'core/machine_services.dart';
import 'core/os_notifications.dart';
import 'core/punch_position.dart';
import 'core/push_registration.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'core/token_store.dart';
import 'core/version_gate.dart';
import 'screens/eztech/take_payment.dart';
import 'screens/field/record_card.dart';
import 'screens/login_screen.dart';
import 'screens/update_required_screen.dart';
import 'widgets/broken_widget_card.dart';
import 'widgets/centred_page.dart';
import 'screens/customer_experience/review_qr_panel.dart';
import 'screens/hr/records_tab.dart' show MyInfoTab;
import 'screens/inspection/new_tab.dart';
import 'screens/inspection/reports_tab.dart';
import 'widgets/user_avatar.dart';

Future<void> main() async {
  IssueReporter.markLaunch();
  WidgetsFlutterBinding.ensureInitialized();
  await TokenStore.init();
  IssueReporter.install();
  IssueReporter.module = 'eztech';
  BrokenWidgetCard.install();
  PushRegistration.app = 'eztech';
  EzBiziTheme.isEzTech = true;
  // Accounts are made in EzBizi (an invitation); EzTech only signs in, with
  // the authenticator, as EzBizi does: it holds a full session.
  LoginScreen.showCreateAccount = false;
  // Review QR and New inspection sit in the middle (Jose 12-02).
  CentredPage.centreOnPhone = true;
  runApp(const EzTechApp());
}

class EzTechApp extends StatefulWidget {
  const EzTechApp({super.key, this.api});

  /// A test passes its own client.
  final ApiClient? api;

  @override
  State<EzTechApp> createState() => _EzTechAppState();
}

class _EzTechAppState extends State<EzTechApp> {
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
  void dispose() {
    _session.removeListener(_changed);
    _versionGate.removeListener(_changed);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
    title: 'EzTech',
    debugShowCheckedModeBanner: false,
    theme: EzBiziTheme.ezTech(Brightness.light),
    darkTheme: EzBiziTheme.ezTech(Brightness.dark),
    themeMode: EzBiziTheme.modeFor(_session.me?.theme ?? 'system'),
    // The keyboard closes as it does in EzBizi (Bar 01a238ec).
    scrollBehavior: dragClosesKeyboard,
    builder: (context, child) => KeyboardCloser(child: child!),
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
      // The tracker and recorder EzBizi runs, for as long as somebody is
      // signed in (MachineServices starts FieldTracker on a phone).
      return MachineScope(
        api: _api,
        session: _session,
        child: EzTechHome(api: _api, session: _session),
      );
    }
    return LoginScreen(api: _api, session: _session, onCreateAccount: () {});
  }
}

/// The places, in the order the home tiles draw them.
enum FieldPage { home, inspect, reports, qr, pay, clock, you }

/// The punch button's state, handed to the cards that draw it.
typedef Punch = ({bool busy, String? error, VoidCallback onPressed});

class EzTechHome extends StatefulWidget {
  const EzTechHome({
    super.key,
    required this.api,
    required this.session,
    this.start = FieldPage.home,
  });

  final ApiClient api;
  final Session session;
  final FieldPage start;

  @override
  State<EzTechHome> createState() => _EzTechHomeState();
}

class _EzTechHomeState extends State<EzTechHome> with WidgetsBindingObserver {
  late FieldPage _page = widget.start;
  bool _punching = false;
  String? _punchError;

  @override
  void initState() {
    super.initState();
    widget.session.addListener(_changed);
    if (!ClientPlatform.isWeb) {
      unawaited(PushRegistration.start(widget.api));
      unawaited(OsNotifications.enable());
    }
    // A tapped push opens Home, not whatever page was last open (review 12-03).
    OsNotifications.onClick = _tapped;
    unawaited(OsNotifications.listenForPushTaps());
    // The open shift's start lives on /time-clock/me, not in /me. Re-read on
    // resume and every minute: a punch in EzBizi or the auto clock-out
    // otherwise leaves the opposite button showing (review 12-03).
    unawaited(_refreshClock());
    WidgetsBinding.instance.addObserver(this);
    _clockPoll = Timer.periodic(
      const Duration(minutes: 1),
      (_) => _refreshClock(),
    );
  }

  Timer? _clockPoll;

  void _tapped(String? _) {
    if (!mounted) return;
    setState(() => _page = FieldPage.home);
    unawaited(_refreshClock());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) unawaited(_refreshClock());
  }

  @override
  void dispose() {
    _clockPoll?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    if (OsNotifications.onClick == _tapped) OsNotifications.onClick = null;
    widget.session.removeListener(_changed);
    super.dispose();
  }

  void _changed() {
    if (mounted) setState(() {});
  }

  /// What this person may open: a page their role cannot reach is not drawn.
  bool _may(FieldPage page) {
    final me = widget.session.me!;
    return switch (page) {
      FieldPage.home || FieldPage.you => true,
      FieldPage.inspect || FieldPage.qr => me.can('inspection.create'),
      // Money's rule for Take payment: change the job and see its money.
      FieldPage.pay => me.can('jobs.edit') && me.can('jobs.financials'),
      FieldPage.reports => me.can('inspection.view'),
      FieldPage.clock => me.timeClock.showButton,
    };
  }

  Future<void> _refreshClock() async {
    final response = await widget.api.get('/time-clock/me');
    final block = (response.data as Map?)?['time_clock'];
    if (!mounted || !response.ok || block is! Map) return;
    widget.session.applyTimeClock(Map<String, dynamic>.from(block));
  }

  /// EzBizi's punch (main.dart): the place only where the company asks for it.
  Future<void> _punch() async {
    final me = widget.session.me;
    if (me == null || _punching || !me.timeClock.showButton) return;
    final clockedIn = me.timeClock.open != null;
    setState(() {
      _punching = true;
      _punchError = null;
    });
    final response = await widget.api.post(
      clockedIn ? '/time-clock/clock-out' : '/time-clock/clock-in',
      await punchPosition(me.timeClock.needsLocation),
    );
    if (!mounted) return;
    final block = (response.data as Map?)?['time_clock'];
    if (response.ok && block is Map) {
      widget.session.applyTimeClock(Map<String, dynamic>.from(block));
    }
    setState(() {
      _punching = false;
      _punchError = response.ok ? null : response.reason;
    });
  }

  Punch get _punchButton =>
      (busy: _punching, error: _punchError, onPressed: _punch);

  List<(FieldPage, IconData, IconData, String)> get _bar => [
    for (final b in const [
      (FieldPage.home, Icons.home_outlined, Icons.home, 'Home'),
      (
        FieldPage.inspect,
        Icons.fact_check_outlined,
        Icons.fact_check,
        'Inspect',
      ),
      (FieldPage.clock, Icons.schedule_outlined, Icons.schedule, 'Clock'),
      (FieldPage.you, Icons.person_outline, Icons.person, 'You'),
    ])
      if (_may(b.$1)) b,
  ];

  void _go(FieldPage page) => setState(() => _page = page);

  @override
  Widget build(BuildContext context) {
    final bar = _bar;
    final onBar = bar.any((b) => b.$1 == _page);
    final body = switch (_page) {
      FieldPage.home => _Home(
        session: widget.session,
        may: _may,
        punch: _punchButton,
        onOpen: _go,
      ),
      FieldPage.inspect => _Titled(
        title: 'New inspection',
        child: NewInspectionTab(api: widget.api, session: widget.session),
      ),
      FieldPage.reports => _Titled(
        title: 'Inspection reports',
        child: ReportsTab(api: widget.api, session: widget.session),
      ),
      FieldPage.qr => _Titled(
        title: 'Review QR code',
        child: ReviewQrPanel(api: widget.api),
      ),
      FieldPage.pay => _Titled(
        title: 'Take payment',
        child: TakePaymentPage(api: widget.api),
      ),
      FieldPage.clock => _ClockPage(
        session: widget.session,
        punch: _punchButton,
      ),
      FieldPage.you => _You(api: widget.api, session: widget.session),
    };
    // Inside EzBizi on a wide screen: a rail and the full width.
    final rail = companionWide(context) && bar.length >= 2;
    final railIndex = bar.indexWhere((b) => b.$1 == _page);
    if (rail) {
      return Scaffold(
        body: railed(
          CompanionRail(
            items: [for (final b in bar) (b.$2, b.$3, b.$4)],
            index: railIndex < 0 ? 0 : railIndex,
            onTap: (i) => _go(bar[i].$1),
          ),
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (!onBar && _page != FieldPage.home)
                Align(
                  alignment: Alignment.centerLeft,
                  child: TextButton.icon(
                    onPressed: () => _go(FieldPage.home),
                    icon: const Icon(Icons.arrow_back),
                    label: const Text('Home'),
                  ),
                ),
              Expanded(child: body),
            ],
          ),
        ),
      );
    }
    return Scaffold(
      bottomNavigationBar: bar.length < 2
          ? null
          : _PillBar(
              items: bar,
              index: bar.indexWhere((b) => b.$1 == _page),
              onTap: (i) => _go(bar[i].$1),
            ),
      // A tablet keeps the phone's column, centred: big buttons, not a
      // stretched grid.
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 680),
            child: Column(
              children: [
                // A page the bar does not name (Reports, QR) opens with a way
                // back to Home.
                if (!onBar && _page != FieldPage.home)
                  Align(
                    alignment: Alignment.centerLeft,
                    child: TextButton.icon(
                      onPressed: () => _go(FieldPage.home),
                      icon: const Icon(Icons.arrow_back),
                      label: const Text('Home'),
                    ),
                  ),
                Expanded(child: body),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Titled extends StatelessWidget {
  const _Titled({required this.title, required this.child});

  final String title;
  final Widget child;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
        child: Text(
          title,
          style: Theme.of(
            context,
          ).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w700),
        ),
      ),
      Expanded(child: child),
    ],
  );
}

String _since(DateTime? at) {
  if (at == null) return '';
  final h = at.hour % 12 == 0 ? 12 : at.hour % 12;
  final m = at.minute.toString().padLeft(2, '0');
  return '$h:$m ${at.hour < 12 ? 'AM' : 'PM'}';
}

/// The render pins this; the app reads the real clock.
DateTime Function() eztechNow = DateTime.now;

String _running(DateTime? at) {
  if (at == null) return '0h 00m';
  final d = eztechNow().difference(at);
  return '${d.inHours}h ${(d.inMinutes % 60).toString().padLeft(2, '0')}m';
}

class _Home extends StatelessWidget {
  const _Home({
    required this.session,
    required this.may,
    required this.punch,
    required this.onOpen,
  });

  final Session session;
  final bool Function(FieldPage) may;
  final Punch punch;
  final ValueChanged<FieldPage> onOpen;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final me = session.me!;
    final first = me.name.split(' ').first;
    final wide = MediaQuery.sizeOf(context).width >= 600;
    final tiles = [
      for (final t in _tiles)
        if (may(t.$1)) t,
    ];
    final hour = DateTime.now().hour;
    final greeting = hour < 12
        ? 'Good morning'
        : hour < 18
        ? 'Good afternoon'
        : 'Good evening';
    return _homeList(context, theme, me, first, wide, tiles, greeting);
  }

  static const _tiles = [
    (
      FieldPage.inspect,
      Icons.fact_check_outlined,
      'New inspection',
      'Start one at the door',
    ),
    (
      FieldPage.reports,
      Icons.article_outlined,
      'Reports',
      'Every inspection you sent',
    ),
    (FieldPage.qr, Icons.qr_code_2, 'Review QR', 'Show the customer'),
    (
      FieldPage.pay,
      Icons.contactless_outlined,
      'Take payment',
      'Tap to Pay or card reader',
    ),
    (
      FieldPage.you,
      Icons.person_outline,
      'My profile',
      'Your details and documents',
    ),
  ];

  Widget _homeList(
    BuildContext context,
    ThemeData theme,
    Me me,
    String first,
    bool wide,
    List<(FieldPage, IconData, String, String)> tiles,
    String greeting,
  ) {
    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
      children: [
        // Inside EzBizi on a wide screen the shell's top bar carries the logo
        // and the avatar already.
        if (!companionWide(context))
          Row(
            children: [
              // Inside EzBizi this logo switches back (Jose 12-02).
              AppSwitcherMark(session: session, size: 26),
              const Spacer(),
              UserAvatar(
                api: session.api,
                userId: me.id,
                name: me.name,
                hasAvatar: me.hasAvatar,
                radius: 20,
              ),
            ],
          ),
        const SizedBox(height: 16),
        Text(
          '$greeting, $first',
          style: theme.textTheme.headlineSmall?.copyWith(
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: 12),
        if (may(FieldPage.clock)) ...[
          _ClockCard(session: session, punch: punch, big: false),
          const SizedBox(height: 12),
        ],
        _FieldStrip(session: session),
        const SizedBox(height: 16),
        GridView.count(
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          crossAxisCount: companionWide(context) ? 4 : 2,
          mainAxisSpacing: 12,
          crossAxisSpacing: 12,
          childAspectRatio: wide ? 1.5 : 1.0,
          children: [
            for (final t in tiles)
              _Tile(
                icon: t.$2,
                title: t.$3,
                note: t.$4,
                onTap: () => onOpen(t.$1),
              ),
          ],
        ),
      ],
    );
  }
}

class _Tile extends StatelessWidget {
  const _Tile({
    required this.icon,
    required this.title,
    required this.note,
    required this.onTap,
  });

  final IconData icon;
  final String title;
  final String note;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Card(
      margin: EdgeInsets.zero,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                width: 52,
                height: 52,
                decoration: BoxDecoration(
                  color: scheme.primaryContainer,
                  borderRadius: BorderRadius.circular(16),
                ),
                child: Icon(icon, size: 30, color: scheme.onPrimaryContainer),
              ),
              const Spacer(),
              Text(
                title,
                style: theme.textTheme.titleMedium?.copyWith(
                  fontWeight: FontWeight.w700,
                ),
              ),
              const SizedBox(height: 2),
              // Two lines' room either way, so every tile's title sits level.
              SizedBox(
                height: 34,
                child: Text(
                  note,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// The open shift and the one button that ends or starts it.
class _ClockCard extends StatelessWidget {
  const _ClockCard({
    required this.session,
    required this.punch,
    required this.big,
  });

  final Session session;
  final Punch punch;
  final bool big;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final open = session.me?.timeClock.open != null;
    final clockedInAt = session.me?.timeClock.open?.clockedInAt?.toLocal();
    final today = session.me?.timeClock.today;
    return Card(
      margin: EdgeInsets.zero,
      color: open ? scheme.primaryContainer : null,
      child: Padding(
        padding: EdgeInsets.all(big ? 24 : 16),
        child: Column(
          crossAxisAlignment: big
              ? CrossAxisAlignment.center
              : CrossAxisAlignment.start,
          children: [
            Row(
              mainAxisAlignment: big
                  ? MainAxisAlignment.center
                  : MainAxisAlignment.start,
              children: [
                Icon(
                  open ? Icons.timer_outlined : Icons.timer_off_outlined,
                  color: open
                      ? scheme.onPrimaryContainer
                      : scheme.onSurfaceVariant,
                ),
                const SizedBox(width: 8),
                // A large text size wraps it rather than spilling past the card.
                Flexible(
                  child: Text(
                    open
                        ? 'On the clock since ${_since(clockedInAt)}'
                        : 'Not clocked in',
                    style: theme.textTheme.titleSmall?.copyWith(
                      color: open ? scheme.onPrimaryContainer : null,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Text(
              open ? _running(clockedInAt) : '—',
              style:
                  (big
                          ? theme.textTheme.displayMedium
                          : theme.textTheme.headlineMedium)
                      ?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: open ? scheme.onPrimaryContainer : null,
                      ),
            ),
            if (today != null)
              Text(
                'Today ${today.start} – ${today.end}',
                style: theme.textTheme.bodyMedium?.copyWith(
                  color: open
                      ? scheme.onPrimaryContainer
                      : scheme.onSurfaceVariant,
                ),
              ),
            SizedBox(height: big ? 20 : 12),
            SizedBox(
              width: double.infinity,
              height: big ? 64 : 52,
              child: FilledButton.icon(
                key: const ValueKey('eztech-punch'),
                onPressed: punch.busy ? null : punch.onPressed,
                icon: punch.busy
                    ? const SizedBox.square(
                        dimension: 20,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : Icon(open ? Icons.logout : Icons.login),
                label: Text(
                  open ? 'Clock out' : 'Clock in',
                  style: TextStyle(
                    fontSize: big ? 20 : 17,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
            ),
            if (punch.error != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(
                  punch.error!,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.error,
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// What the phone is doing in the background, said plainly: GPS while it is
/// shared (FieldTracker's /field/me), and EzBizi's own safety-recording card,
/// which carries the disclosure, the notice and the state rules.
class _FieldStrip extends StatelessWidget {
  const _FieldStrip({required this.session});

  final Session session;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final me = FieldTracker.current?.me;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (me != null)
          ValueListenableBuilder<Map<String, dynamic>?>(
            valueListenable: me,
            builder: (context, field, _) {
              if (field == null || field['tracked'] != true) {
                return const SizedBox.shrink();
              }
              final sharing = field['should_track'] == true;
              return Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 10,
                ),
                decoration: BoxDecoration(
                  color: scheme.surfaceContainerHigh,
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Row(
                  children: [
                    Icon(
                      sharing
                          ? Icons.location_on_outlined
                          : Icons.location_off_outlined,
                      size: 20,
                      color: scheme.primary,
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        '${field['reason'] ?? ''}',
                        style: theme.textTheme.bodySmall?.copyWith(
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                  ],
                ),
              );
            },
          ),
        const RecordCard(),
      ],
    );
  }
}

class _ClockPage extends StatelessWidget {
  const _ClockPage({required this.session, required this.punch});

  final Session session;
  final Punch punch;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
      children: [
        Text(
          'Clock',
          style: theme.textTheme.headlineSmall?.copyWith(
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: 12),
        _ClockCard(session: session, punch: punch, big: true),
        const SizedBox(height: 12),
        _FieldStrip(session: session),
      ],
    );
  }
}

class _You extends StatelessWidget {
  const _You({required this.api, required this.session});

  final ApiClient api;
  final Session session;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 8, 4),
        child: Row(
          children: [
            Text(
              'My profile',
              style: Theme.of(
                context,
              ).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w700),
            ),
            const Spacer(),
            TextButton.icon(
              onPressed: session.logOut,
              icon: const Icon(Icons.logout),
              label: const Text('Sign out'),
            ),
          ],
        ),
      ),
      Expanded(
        child: MyInfoTab(api: api, session: session),
      ),
    ],
  );
}

class _PillBar extends StatelessWidget {
  const _PillBar({
    required this.items,
    required this.index,
    required this.onTap,
  });

  final List<(FieldPage, IconData, IconData, String)> items;
  final int index;
  final ValueChanged<int> onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    // The home indicator's inset once, trimmed as EzChat's bar does (Jose
    // 12-03: a gap under the bar on an iPhone).
    final inset = MediaQuery.viewPaddingOf(context).bottom;
    return SafeArea(
      top: false,
      bottom: false,
      minimum: EdgeInsets.only(bottom: inset >= 30 ? inset - 24 : inset),
      child: Center(
        heightFactor: 1,
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 520),
          child: Padding(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 10),
            child: Material(
              color: scheme.surfaceContainerHigh,
              elevation: 3,
              shadowColor: scheme.shadow.withValues(alpha: 0.3),
              borderRadius: BorderRadius.circular(36),
              child: Padding(
                padding: const EdgeInsets.all(6),
                child: Row(
                  children: [
                    for (final (i, item) in items.indexed)
                      Expanded(
                        child: InkWell(
                          borderRadius: BorderRadius.circular(30),
                          onTap: () => onTap(i),
                          child: Container(
                            padding: const EdgeInsets.symmetric(vertical: 8),
                            decoration: BoxDecoration(
                              color: i == index
                                  ? scheme.primaryContainer
                                  : Colors.transparent,
                              borderRadius: BorderRadius.circular(30),
                            ),
                            child: Column(
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                Icon(
                                  i == index ? item.$3 : item.$2,
                                  color: i == index
                                      ? scheme.onPrimaryContainer
                                      : scheme.onSurfaceVariant,
                                ),
                                const SizedBox(height: 2),
                                Text(
                                  item.$4,
                                  maxLines: 1,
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
        ),
      ),
    );
  }
}
