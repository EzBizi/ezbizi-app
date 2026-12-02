// EzTech: the technicians' companion app (Jose 2026-12-02). PROTOTYPE for
// the UI/UX renders; Field owns the build.
//
// Same repo, backend and accounts as EzBizi, like EzChat (main_ezchat.dart).
// Five things a technician does in the field: an inspection, its report, the
// review QR code, their profile and the clock, with GPS tracking and the
// field recording running as they do in EzBizi.

import 'package:flutter/material.dart';

import 'core/api_client.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'screens/customer_experience/review_qr_panel.dart';
import 'screens/hr/records_tab.dart' show MyInfoTab;
import 'screens/inspection/new_tab.dart';
import 'screens/inspection/reports_tab.dart';
import 'widgets/user_avatar.dart';

/// The five places, in the order the home tiles draw them.
enum FieldPage { home, inspect, reports, qr, clock, you }

class EzTechHome extends StatefulWidget {
  const EzTechHome({
    super.key,
    required this.api,
    required this.session,
    this.layout = 1,
    this.start = FieldPage.home,
    this.clockedInAt,
  });

  final ApiClient api;
  final Session session;

  /// Gallery options: 1 home + 4-item bar, 2 five-item bar, 3 home tiles only.
  final int layout;
  final FieldPage start;

  /// When the open shift began (the real app reads it from /time-clock/me).
  final DateTime? clockedInAt;

  @override
  State<EzTechHome> createState() => _EzTechHomeState();
}

class _EzTechHomeState extends State<EzTechHome> {
  late FieldPage _page = widget.layout == 2 && widget.start == FieldPage.home
      ? FieldPage.inspect
      : widget.start;

  List<(FieldPage, IconData, IconData, String)> get _bar =>
      switch (widget.layout) {
        1 => const [
          (FieldPage.home, Icons.home_outlined, Icons.home, 'Home'),
          (
            FieldPage.inspect,
            Icons.fact_check_outlined,
            Icons.fact_check,
            'Inspect',
          ),
          (FieldPage.clock, Icons.schedule_outlined, Icons.schedule, 'Clock'),
          (FieldPage.you, Icons.person_outline, Icons.person, 'You'),
        ],
        2 => const [
          (
            FieldPage.inspect,
            Icons.fact_check_outlined,
            Icons.fact_check,
            'Inspect',
          ),
          (FieldPage.reports, Icons.article_outlined, Icons.article, 'Reports'),
          (FieldPage.qr, Icons.qr_code_2, Icons.qr_code_2, 'Review QR'),
          (FieldPage.clock, Icons.schedule_outlined, Icons.schedule, 'Clock'),
          (FieldPage.you, Icons.person_outline, Icons.person, 'You'),
        ],
        _ => const [],
      };

  void _go(FieldPage page) => setState(() => _page = page);

  @override
  Widget build(BuildContext context) {
    final bar = _bar;
    final onBar = bar.any((b) => b.$1 == _page);
    final body = switch (_page) {
      FieldPage.home => _Home(
        session: widget.session,
        clockedInAt: widget.clockedInAt,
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
      FieldPage.clock => _ClockPage(
        session: widget.session,
        clockedInAt: widget.clockedInAt,
      ),
      FieldPage.you => _You(api: widget.api, session: widget.session),
    };
    return Scaffold(
      bottomNavigationBar: bar.isEmpty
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
                // A page the bar does not name (option 1's Reports and QR, every
                // page of option 3) opens with a way back to Home.
                if (!onBar && _page != FieldPage.home)
                  Align(
                    alignment: Alignment.centerLeft,
                    child: TextButton.icon(
                      onPressed: () => _go(FieldPage.home),
                      icon: const Icon(Icons.arrow_back),
                      label: const Text('Home'),
                    ),
                  ),
                // Option 2 has no home, so the field strip rides on every page.
                if (widget.layout == 2) _FieldStrip(compact: true),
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
    required this.clockedInAt,
    required this.onOpen,
  });

  final Session session;
  final DateTime? clockedInAt;
  final ValueChanged<FieldPage> onOpen;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final me = session.me!;
    final first = me.name.split(' ').first;
    final wide = MediaQuery.sizeOf(context).width >= 600;
    final tiles = [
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
        FieldPage.you,
        Icons.person_outline,
        'My profile',
        'Your details and documents',
      ),
    ];
    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
      children: [
        Row(
          children: [
            EzBiziTheme.wordmark(context, size: 26),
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
          'Good morning, $first',
          style: theme.textTheme.headlineSmall?.copyWith(
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: 12),
        _ClockCard(clockedInAt: clockedInAt, session: session, big: false),
        const SizedBox(height: 12),
        _FieldStrip(),
        const SizedBox(height: 16),
        GridView.count(
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          crossAxisCount: 2,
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
    required this.clockedInAt,
    required this.session,
    required this.big,
  });

  final DateTime? clockedInAt;
  final Session session;
  final bool big;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final open = session.me?.timeClock.open != null;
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
                Text(
                  open
                      ? 'On the clock since ${_since(clockedInAt)}'
                      : 'Not clocked in',
                  style: theme.textTheme.titleSmall?.copyWith(
                    color: open ? scheme.onPrimaryContainer : null,
                    fontWeight: FontWeight.w600,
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
                onPressed: () {},
                icon: Icon(open ? Icons.logout : Icons.login),
                label: Text(
                  open ? 'Clock out' : 'Clock in',
                  style: TextStyle(
                    fontSize: big ? 20 : 17,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// What the phone is doing in the background, said plainly: GPS while on the
/// clock, and the field recording with its own Start/Stop.
class _FieldStrip extends StatelessWidget {
  const _FieldStrip({this.compact = false});

  final bool compact;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    Widget pill(IconData icon, String text, {Widget? action}) => Expanded(
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerHigh,
          borderRadius: BorderRadius.circular(14),
        ),
        child: Row(
          children: [
            Icon(icon, size: 20, color: scheme.primary),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                text,
                maxLines: 2,
                style: theme.textTheme.bodySmall?.copyWith(
                  fontWeight: FontWeight.w600,
                ),
              ),
            ),
            ?action,
          ],
        ),
      ),
    );
    return Padding(
      padding: compact
          ? const EdgeInsets.fromLTRB(16, 8, 16, 0)
          : EdgeInsets.zero,
      child: Row(
        children: [
          pill(
            Icons.location_on_outlined,
            'Location shared while on the clock',
          ),
          const SizedBox(width: 8),
          pill(
            Icons.mic_none,
            'Recording off',
            action: TextButton(onPressed: () {}, child: const Text('Start')),
          ),
        ],
      ),
    );
  }
}

class _ClockPage extends StatelessWidget {
  const _ClockPage({required this.session, required this.clockedInAt});

  final Session session;
  final DateTime? clockedInAt;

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
        _ClockCard(clockedInAt: clockedInAt, session: session, big: true),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: Column(
            children: [
              ListTile(
                leading: const Icon(Icons.login),
                title: const Text('Clocked in'),
                subtitle: const Text('At the shop, Springfield'),
                trailing: Text(_since(clockedInAt)),
              ),
              const Divider(height: 1),
              const ListTile(
                leading: Icon(Icons.location_on_outlined),
                title: Text(
                  'Your location is shared while you are on the clock',
                ),
                subtitle: Text('It stops when you clock out.'),
              ),
              const Divider(height: 1),
              ListTile(
                leading: const Icon(Icons.edit_calendar_outlined),
                title: const Text('Missed a punch?'),
                subtitle: const Text('Ask for a correction'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () {},
              ),
            ],
          ),
        ),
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
    return SafeArea(
      top: false,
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
