import 'repair_teams_tab.dart';
import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../core/app_window.dart';
import '../core/api_client.dart';
import '../core/deep_links.dart';
import '../core/job_money.dart';
import '../core/live_changes.dart';
import '../core/job_status.dart';
import '../core/phone_numbers.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/timestamps.dart';
import '../widgets/async_body.dart';
import '../widgets/calendar_day_field.dart';
import '../widgets/colour_field.dart';
import '../widgets/error_note.dart';
import '../widgets/lead_source_details.dart' show LeadAvatar;
import '../widgets/lead_thread.dart' show leadWhen, messageWhen, threadDay;
import '../widgets/list_search.dart';
import '../widgets/search_picker.dart';
import '../widgets/list_table.dart';
import '../widgets/pdf_panel.dart';
import '../widgets/placeholder_text.dart';
import '../widgets/side_panel.dart';
import '../widgets/status_pill.dart';
import '../widgets/tab_bar_like.dart';
import '../widgets/tag.dart';
import 'jobs/job_labels.dart';
import 'jobs/job_detail_panel.dart';
import 'jobs/job_notes.dart';
import 'phone/call_tab.dart';
import 'jobs/job_lines_tab.dart' show pickJobTechnician;
import '../core/soft_keyboard.dart';
import '../widgets/formatted_notes.dart';

/// Project Management (Jose, 2026-11-06): six sub-tabs of jobs, from
/// unscheduled to complete, each with a Franchise filter (All by default),
/// and a Settings sub-tab. Nothing about the table is fixed here: which
/// statuses make a sub-tab, the columns (name, order, shown, drawn as a
/// label) and the labels' colours are the company's settings, which the
/// server sends with the rows. Money only with Financials: the server leaves
/// the keys out, and so do the columns.
class ProjectBoardScreen extends StatefulWidget {
  const ProjectBoardScreen({
    super.key,
    required this.api,
    required this.session,
  });

  final ApiClient api;
  final Session session;

  @override
  State<ProjectBoardScreen> createState() => _ProjectBoardScreenState();
}

class _ProjectBoardScreenState extends State<ProjectBoardScreen>
    with WidgetsBindingObserver {
  bool _loading = true;
  bool _loaded = false;
  bool _fetching = false;
  String? _error;
  List<Map<String, dynamic>> _rows = const [];
  List<Map<String, dynamic>> _franchises = const [];
  List<Map<String, dynamic>> _columns = const [];
  Map<String, dynamic> _labels = const {};

  /// The company's suppliers and same-day pickup stores (Settings).
  List<Map<String, dynamic>> _suppliers = const [];

  /// Who can have paid for a part themselves (Merav, 2026-11-19).
  List<Map<String, dynamic>> _technicians = const [];
  Map<String, String> _scope = const {};
  Map<String, dynamic> _counts = const {};

  /// Total Paid, Remaining Balance and Amount over the whole tab (Jose,
  /// 2026-11-10); null without Financials.
  Map<String, dynamic>? _totals;

  /// The repair-team and contractor tags on offer (Workiz's), and whether
  /// this person may change a job.

  bool _canEditJobs = false;

  /// Status Time colours: yellow from [warn] days, red from [bad] (Settings).
  ({int warn, int bad}) _days = (warn: 2, bad: 3);

  /// The columns the server can sort by, and the sort in force: per person,
  /// on every device (Jose, 2026-11-10: "clicking the column orders it").
  Set<String> _sortable = const {};
  late final List<String> _savedSort =
      '${widget.session.me?.preferences['project_board.sort'] ?? ''}'.split(
        ':',
      );
  late String? _sortKey = _savedSort.first.isEmpty ? null : _savedSort.first;
  late bool _sortDesc = _savedSort.length > 1 && _savedSort[1] == 'desc';

  void _sortBy(String key) {
    setState(() {
      _sortDesc = _sortKey == key ? !_sortDesc : false;
      _sortKey = key;
      // Rows stay on screen (Jose, 2026-11-16: "the tab seems to reload
      // entirely"). Every row here: sort them in place. Paged: the same
      // pages come back in the new order, swapped in when they arrive.
      if (_rows.length >= _total) {
        final dir = _sortDesc ? -1 : 1;
        _rows = [..._rows]..sort((a, b) => _compare(a[key], b[key], dir));
      }
    });
    widget.session.setPreference(
      'project_board.sort',
      '$key:${_sortDesc ? 'desc' : 'asc'}',
    );
    // The server's order is the answer (Jose, 2026-11-10); the local sort
    // only fills the wait.
    _load(quiet: true);
  }

  /// Blanks last either way, numbers as numbers, text without case.
  static int _compare(Object? a, Object? b, int dir) {
    bool blank(Object? v) => v == null || (v is String && v.isEmpty);
    if (blank(a) || blank(b)) {
      return blank(a) == blank(b) ? 0 : (blank(a) ? 1 : -1);
    }
    if (a is num && b is num) return dir * a.compareTo(b);
    return dir * '$a'.toLowerCase().compareTo('$b'.toLowerCase());
  }

  String _tab = _tabs.first.$1;

  /// A tab of jobs, not Settings or the Dashboard.
  bool get _isBoard =>
      _tab != 'settings' &&
      _tab != 'dashboard' &&
      _tab != 'inbox' &&
      _tab != 'teams';
  String? _franchise;
  final _search = TextEditingController();
  Timer? _debounce;

  /// Live refresh (Jose, 2026-11-10: "if I stay on this window, will I see
  /// changes?"): Workiz syncs every minute, so the board looks again every
  /// minute while it is on screen, and whenever the window comes back.
  Timer? _live;
  DateTime? _updated;
  String _q = '';
  int _page = 1;
  int _loadSeq = 0;
  int _lastPage = 1;
  int _total = 0;

  bool get _money => widget.session.me?.can('jobs.financials') ?? false;
  // Settings is its own grant (roles audit 2026-11-24), which declares that
  // it needs Organization settings › Edit, the key its writes ask for.
  bool get _canSet =>
      (widget.session.me?.can('project_board.settings.view') ?? false) &&
      (widget.session.me?.can('organizations.edit') ?? false);
  List<(String, String, IconData)> get _shown => [
    // Jose, 2026-11-17: parts waiting, late, and reminders.
    ('dashboard', 'Dashboard', Icons.space_dashboard_outlined),
    // The clients' texts, one thread per job (Jose, 2026-11-17).
    ('inbox', 'Inbox', Icons.forum_outlined),
    // Each team's open jobs, listed and on a field map (Jose + Shoval, 2026-11-23).
    ('teams', 'Repair teams', Icons.engineering_outlined),
    ..._tabs,
    if (_canSet) ('settings', 'Settings', Icons.tune),
  ];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _live = Timer.periodic(const Duration(seconds: 60), (_) => _refresh());
    // A job saved anywhere (Workiz sync, webhook, automation) within ~10 s.
    _feed = LiveChanges.of(
      widget.api,
    ).subscribe({'jobs'}, (_) => _refresh(), active: LiveChanges.visible(this));
    _takeLink();
    DeepLinks.pending.addListener(_takeLink);
    _load();
  }

  /// A part alert (late, or a reminder) opens the Dashboard (Jose, 2026-11-17).
  void _takeLink() {
    final link = DeepLinks.take('project_board');
    // A phone bottom-bar slot (design 208).
    if (link?.type == 'tab') {
      if (mounted) setState(() => _tab = link!.id);
      return;
    }
    if (link == null || link.type != 'job_part') return;
    if (mounted) setState(() => _tab = 'dashboard');
  }

  LiveSubscription? _feed;

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _refresh();
  }

  /// A quiet reload of what is on screen: the same rows and counts, no
  /// spinner, so the scroll stays where it is. Skipped while the screen is
  /// hidden (another module, or a sub-tab off stage) or Settings is open.
  void _refresh() {
    if (!mounted || _fetching || !_isBoard) return;
    if (!TickerMode.valuesOf(context).enabled) return;
    if (WidgetsBinding.instance.lifecycleState case final s?
        when s != AppLifecycleState.resumed) {
      return;
    }
    _load(quiet: true);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    DeepLinks.pending.removeListener(_takeLink);
    _live?.cancel();
    _feed?.cancel();
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  /// The search stays as it is across sub-tabs and franchises.
  void _searched(String text) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 400), () {
      if (!mounted) return;
      setState(() => _q = text.trim());
      _load();
    });
  }

  Future<void> _load({int page = 1, bool quiet = false}) async {
    // Quiet: every page already shown, in one call of the same rows.
    final shownPages = quiet ? _page.clamp(1, 20) : page;
    // Only the newest request's answer lands (audit 2026-11-27).
    final seq = ++_loadSeq;
    setState(() {
      if (!quiet) _loading = true;
      _fetching = true;
    });
    final tab = _isBoard ? _tab : _tabs.first.$1;
    final franchise = _franchise;
    final q = _q;
    final response = await widget.api.get('/project-board/jobs', {
      'tab': tab,
      'page': quiet ? '1' : '$page',
      if (quiet) 'per_page': '${50 * shownPages}',
      if (franchise != null && franchise.startsWith('company:'))
        'company_id': franchise.substring(8)
      else
        'franchise_id': ?franchise,
      if (q.isNotEmpty) 'q': q,
      'sort': ?_sortKey,
      if (_sortKey != null) 'dir': _sortDesc ? 'desc' : 'asc',
    });
    if (!mounted || seq != _loadSeq || franchise != _franchise || q != _q) {
      return;
    }
    setState(() {
      _loading = false;
      _fetching = false;
      _loaded = true;
      _error = response.ok ? null : response.message;
      if (!response.ok) return;
      final rows = _maps(response.body['data']);
      _rows = page == 1 || quiet ? rows : [..._rows, ...rows];
      final meta = (response.body['meta'] as Map?) ?? const {};
      _total = meta['total'] as int? ?? _rows.length;
      _lastPage = quiet
          ? (_total / 50).ceil().clamp(1, 1 << 30)
          : meta['last_page'] as int? ?? 1;
      _updated = DateTime.now();
      _counts = (meta['counts'] as Map?)?.cast<String, dynamic>() ?? _counts;
      _totals = (meta['totals'] as Map?)?.cast<String, dynamic>();
      _franchises = _maps(meta['places']);
      _columns = _maps(meta['columns']);
      _labels = (meta['labels'] as Map?)?.cast<String, dynamic>() ?? const {};
      _suppliers = _maps(meta['suppliers']);
      _technicians = _maps(meta['technicians']);
      _canEditJobs = meta['can_edit'] == true;
      final days = (meta['status_days'] as Map?) ?? const {};
      _days = (
        warn: (days['warn'] as num?)?.toInt() ?? 2,
        bad: (days['bad'] as num?)?.toInt() ?? 3,
      );
      _sortable = {
        for (final k in (meta['sortable'] as List?) ?? const []) '$k',
      };

      _scope = ((meta['settings_scope'] as Map?) ?? const {}).map(
        (k, v) => MapEntry('$k', '$v'),
      );
      _page = quiet ? shownPages : page;
    });
  }

  /// Widths by column KEY, so a width dragged on one sub-tab lands on the
  /// same column on every other (Jose, 2026-11-16); the Action column
  /// shifted every position. Old position-keyed saves still read on
  /// Unscheduled, where they were made.
  Map<int, double> _widths(List<String> keys) {
    final saved = widget.session.me?.preferences['lists.column_widths'];
    final byKey = saved is Map ? saved : const {};
    final legacy = _tab == 'unscheduled'
        ? widget.session.me?.listColumnWidths('project-board') ?? const {}
        : const <int, double>{};
    final out = <int, double>{};
    for (var i = 0; i < keys.length; i++) {
      final w = byKey['project-board-col:${keys[i]}'];
      final width = w is num ? w.toDouble() : legacy[i];
      if (width != null) out[i] = width;
    }
    return out;
  }

  void _resize(String key, double width) {
    final all = {
      if (widget.session.me?.preferences['lists.column_widths']
          case final Map saved)
        ...saved,
      'project-board-col:$key': width.roundToDouble(),
    };
    widget.session.setPreference('lists.column_widths', all);
    setState(() {});
  }

  /// The job's parts, each "Need to order" (item, quantity, price,
  /// delivery date) or "In stock" (item, quantity, price), in a side panel.
  Future<void> _editParts(Map<String, dynamic> row) async {
    final parts = [
      for (final p in (row['parts'] as List?) ?? const [])
        if (p is Map) Map<String, dynamic>.from(p),
    ];
    final saved = await showSidePanel<List<Map<String, dynamic>>>(
      context,
      builder: (panel) => _PartsPanel(
        customer: '${row['customer'] ?? ''}',
        parts: parts,
        suppliers: _suppliers,
        technicians: _technicians,
        formats: widget.session.me?.display ?? DisplayFormats.fallback,
      ),
    );
    if (saved == null || !mounted) return;
    final r = await widget.api.put('/project-board/jobs/${row['id']}/parts', {
      'parts': saved,
    });
    if (!mounted) return;
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.reason)));
      return;
    }
    _load(quiet: true);
  }

  /// Settings scrolls as a page; a board is a column whose table takes
  /// the rest of the window. Short windows keep the page scroll.
  Widget _page_(BuildContext context, List<Widget> kids) {
    const pad = EdgeInsets.fromLTRB(16, 16, 16, 16);
    // The Inbox sizes itself: its list and its thread scroll on their own,
    // so the composer stays on screen (Jose, 2026-11-18).
    if (_tab == 'inbox' || _tab == 'teams') {
      return Padding(padding: pad, child: kids.single);
    }
    if (!_isBoard || !_fills(context)) {
      return ListView(padding: pad, children: kids);
    }
    return Padding(
      padding: pad,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: kids,
      ),
    );
  }

  /// The room this screen is given, keyboard added back so focusing the
  /// search never flips the layout (set by [build]).
  double _room = double.infinity;

  /// By the room the board gets, not the screen: an iPhone Duo's cover screen
  /// is 678 tall but leaves the board ~430, and the table ran 81 px past the
  /// bottom (mobile review 11-24).
  bool _fills(BuildContext context) => _room >= 560;

  Widget _fill(Widget Function(double height) table) => _fills(context)
      ? Expanded(
          child: LayoutBuilder(builder: (context, box) => table(box.maxHeight)),
        )
      : table(MediaQuery.sizeOf(context).height - 120);

  /// Always the same height, so the table's bottom edge (and its
  /// sideways bar) does not move when the last page arrives.
  Widget _more() => SizedBox(
    height: 44,
    child: Center(
      child: _page < _lastPage
          ? TextButton(
              key: const Key('project-board-more'),
              onPressed: _fetching ? null : () => _load(page: _page + 1),
              child: Text(
                _fetching
                    ? 'Loading…'
                    : 'Load more (${_total - _rows.length} left)',
              ),
            )
          : Text(
              'All $_total jobs shown',
              style: Theme.of(context).textTheme.bodySmall,
            ),
    ),
  );

  /// Three tinted tiles, a fourth for Overpaid when there is any (design: docs/previews/pm-totals-strip.html, option 1,
  /// Jose 2026-11-12). Remaining is caution, not red: an open balance is
  /// normal. Under 600 px they stack as label-left, figure-right rows.
  Widget _totalsStrip(Map<String, dynamic> t) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final currency = '${t['currency'] ?? 'USD'}';
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: LayoutBuilder(
        builder: (context, box) {
          final narrow = box.maxWidth < 600;
          Widget tile(String key, String label, Color fill, Color ink) {
            final value = Text(
              formatMoney((t[key] as num?)?.toInt() ?? 0, currency: currency),
              key: Key('project-board-total-$key'),
              style:
                  (narrow
                          ? theme.textTheme.titleMedium
                          : theme.textTheme.headlineSmall)
                      ?.copyWith(
                        fontWeight: FontWeight.w700,
                        color: ink,
                        fontFeatures: const [FontFeature.tabularFigures()],
                      ),
            );
            final caption = Text(
              label,
              style: theme.textTheme.labelMedium?.copyWith(
                fontWeight: FontWeight.w600,
                color: ink,
              ),
            );
            return Container(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
              decoration: BoxDecoration(
                color: fill,
                borderRadius: BorderRadius.circular(10),
              ),
              child: narrow
                  ? Row(
                      children: [
                        Expanded(child: caption),
                        value,
                      ],
                    )
                  : Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        caption,
                        // A figure shrinks, never breaks: the unfolded Duo
                        // (951 wide) split $1,221,901.42 over two lines.
                        FittedBox(
                          fit: BoxFit.scaleDown,
                          alignment: AlignmentDirectional.centerStart,
                          child: value,
                        ),
                      ],
                    ),
            );
          }

          final ok = ToneColours.of(context, Tone.ok);
          final due = ToneColours.of(context, Tone.caution);
          final neutral = ToneColours.of(context, Tone.neutral);
          final tiles = [
            tile('paid', 'Total Paid', ok.fill, ok.ink),
            tile('due', 'Total Remaining Balance', due.fill, due.ink),
            tile(
              'total',
              'Total Amount of Jobs',
              scheme.primaryContainer,
              scheme.onPrimaryContainer,
            ),
            // Paid - Overpaid + Remaining = Total (Jobs 208341af3). Not a
            // problem, so neutral, never red.
            if (((t['over'] as num?) ?? 0) > 0)
              Tooltip(
                message: 'Paid beyond the job totals',
                child: tile('over', 'Overpaid', neutral.fill, neutral.ink),
              ),
          ];
          if (narrow) {
            return Column(
              children: [
                for (final (i, w) in tiles.indexed)
                  Padding(
                    padding: EdgeInsets.only(top: i == 0 ? 0 : 8),
                    child: w,
                  ),
              ],
            );
          }
          // Equal tiles: a one-line caption (Overpaid) keeps its tile as
          // tall as a wrapped one.
          return IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                for (final (i, w) in tiles.indexed) ...[
                  if (i > 0) const SizedBox(width: 10),
                  Expanded(child: w),
                ],
              ],
            ),
          );
        },
      ),
    );
  }

  void _switch(int i) {
    setState(() {
      _tab = _shown[i].$1;
      if (_tab != 'settings') _rows = const [];
    });
    if (_tab != 'settings') _load();
  }

  void _pick(String? franchise) {
    setState(() {
      _franchise = franchise;
      _rows = const [];
    });
    _load();
  }

  void _open(Map<String, dynamic> row, {String tab = 'job'}) =>
      showSidePanel<bool>(
        context,
        builder: (_) => JobDetailPanel(
          api: widget.api,
          session: widget.session,
          id: '${row['id']}',
          initialTab: tab,
        ),
      ).then((_) => _load(quiet: true));

  /// A heading that drags onto another to take its place, with Move left
  /// and Move right beside it; one order for everyone on the board (Jose,
  /// 2026-11-17: "Just let me drag them", like the Task Board).
  Widget _dragHeading(String key, Widget heading) {
    final visible = [
      for (final c in _columns)
        if (c['visible'] != false) '${c['key']}',
    ];
    final at = visible.indexOf(key);
    return Row(
      children: [
        Expanded(
          child: DragTarget<String>(
            onWillAcceptWithDetails: (d) => d.data != key,
            onAcceptWithDetails: (d) => _placeColumn(d.data, key),
            builder: (context, over, _) => Draggable<String>(
              key: ValueKey('project-board-column-drag-$key'),
              data: key,
              axis: Axis.horizontal,
              feedback: Material(
                elevation: 4,
                child: Opacity(
                  opacity: 0.85,
                  child: SizedBox(width: 160, height: 40, child: heading),
                ),
              ),
              childWhenDragging: Opacity(opacity: 0.4, child: heading),
              child: DecoratedBox(
                decoration: BoxDecoration(
                  border: over.isEmpty
                      ? null
                      : Border(
                          left: BorderSide(
                            color: Theme.of(context).colorScheme.primary,
                            width: 3,
                          ),
                        ),
                ),
                child: heading,
              ),
            ),
          ),
        ),
        MenuAnchor(
          menuChildren: [
            MenuItemButton(
              key: ValueKey('project-board-column-left-$key'),
              leadingIcon: const Icon(Icons.chevron_left, size: 18),
              onPressed: at > 0
                  ? () => _placeColumn(key, visible[at - 1])
                  : null,
              child: const Text('Move left'),
            ),
            MenuItemButton(
              key: ValueKey('project-board-column-right-$key'),
              leadingIcon: const Icon(Icons.chevron_right, size: 18),
              onPressed: at >= 0 && at < visible.length - 1
                  ? () => _placeColumn(
                      key,
                      at + 2 < visible.length ? visible[at + 2] : null,
                    )
                  : null,
              child: const Text('Move right'),
            ),
          ],
          builder: (context, menu, _) => InkWell(
            key: ValueKey('project-board-column-menu-$key'),
            onTap: () => menu.isOpen ? menu.close() : menu.open(),
            child: Icon(
              Icons.more_vert,
              size: 16,
              color: Theme.of(context).colorScheme.onSurfaceVariant,
            ),
          ),
        ),
      ],
    );
  }

  /// Puts column [key] just before [before] (null: last), for everyone.
  Future<void> _placeColumn(String key, String? before) async {
    final was = _columns;
    final moving = was.firstWhere((c) => c['key'] == key);
    final rest = [
      for (final c in was)
        if (c['key'] != key) c,
    ];
    final at = before == null ? -1 : rest.indexWhere((c) => c['key'] == before);
    at < 0 ? rest.add(moving) : rest.insert(at, moving);
    setState(() => _columns = rest);
    final r = await widget.api.put('/project-board/column-order', {
      'order': [for (final c in rest) '${c['key']}'],
    });
    if (!mounted || r.ok) return;
    setState(() => _columns = was);
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(r.reason)));
  }

  /// Opens the job's work order in the app, with Print, Share and Download
  /// there (Jose, 2026-11-17; opened first since 2026-11-18).
  Future<void> _workOrder(Map<String, dynamic> row) async {
    final r = await widget.api.getBytesResponse(
      '/project-board/jobs/${row['id']}/work-order',
    );
    if (!mounted) return;
    final bytes = r.bytes;
    if (!r.ok || bytes == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(r.message ?? 'The work order could not be made.'),
        ),
      );
      return;
    }
    await showPdfPanel(
      context,
      title: 'Work order ${row['number'] ?? ''}'.trim(),
      filename: 'Work order ${row['number'] ?? row['id']}.pdf',
      bytes: Uint8List.fromList(bytes),
    );
  }

  /// The job's notes alone, in a side panel of their own.
  void _openNotes(Map<String, dynamic> row) => showSidePanel<void>(
    context,
    builder: (_) => _NotesPanel(
      api: widget.api,
      jobId: '${row['id']}',
      title: [
        row['customer'],
        row['number'],
      ].where((s) => s != null).join(' · '),
      formats: widget.session.me?.display ?? DisplayFormats.fallback,
      addRefusal: widget.session.me?.refusal('jobs.edit', 'add a note'),
    ),
  ).then((_) => _load(quiet: true));

  String _date(Object? ymd) {
    final at = ymd is String ? DateTime.tryParse(ymd) : null;
    return at == null
        ? '—'
        : (widget.session.me?.display ?? DisplayFormats.fallback).formatDate(
            at,
          );
  }

  /// Shoval's Unscheduled columns (Jose, 2026-11-10).
  Widget? _unscheduledCell(
    Map<String, dynamic> row,
    String key,
    Object? value,
  ) {
    final theme = Theme.of(context);
    switch (key) {
      case 'part_status':
        // The job's parts (Jose, 2026-11-10), else its part tags.
        final parts = [
          for (final p in (row['parts'] as List?) ?? const [])
            if (p is Map) p,
        ];
        if (parts.isEmpty && !_canEditJobs) return null;
        // Jose, 2026-11-17: in stock is green and done, ordered red, a
        // same-day pickup yellow; three days ordered and not received is
        // late, red like a lead.
        bool open(Map p) => p['kind'] != 'stock' && p['received_at'] == null;
        final order = parts.where((p) => p['kind'] == 'order' && open(p));
        final pickup = parts.where((p) => p['kind'] == 'pickup' && open(p));
        final late = parts.where((p) => p['late'] == true).length;
        final ready = parts.length - order.length - pickup.length;
        final eta = [
          for (final p in order)
            ?DateTime.tryParse('${p['delivery_on'] ?? ''}'),
        ]..sort();
        final formats = widget.session.me?.display ?? DisplayFormats.fallback;
        final summary = [
          if (late > 0) '$late late',
          if (order.isNotEmpty) '${order.length} ordered',
          if (eta.isNotEmpty) 'ETA ${formats.formatDate(eta.last)}',
          if (pickup.isNotEmpty) '${pickup.length} to pick up',
          if (ready > 0) '$ready ready',
        ].join(' · ');
        final tone = late > 0 || order.isNotEmpty
            ? Tone.bad
            : pickup.isNotEmpty
            ? Tone.caution
            : Tone.ok;
        return InkWell(
          key: ValueKey('project-board-parts:${row['id']}'),
          onTap: _canEditJobs ? () => _editParts(row) : null,
          child: Align(
            alignment: Alignment.centerLeft,
            child: parts.isEmpty
                ? (value == null
                      ? const Text('Add parts…')
                      : StatusPill('$value', tone: Tone.caution))
                : StatusPill(summary, tone: tone),
          ),
        );
      case 'status_days':
        if (value is! int) return const Text('—');
        // Days in the current stage (Jose, 2026-11-23): 1 green, 2 yellow,
        // 3 and up red, by the thresholds the server sends.
        return Align(
          alignment: Alignment.centerLeft,
          child: StatusPill(
            value == 1 ? '1 day' : '$value days',
            tone: value < _days.warn
                ? Tone.ok
                : value < _days.bad
                ? Tone.caution
                : Tone.bad,
          ),
        );
      case 'job_cost':
        // Job Cost and Production job (desk, 2026-11-20), edited together.
        final text = value is int
            ? formatMoney(value, currency: '${row['currency'] ?? 'USD'}')
            : (_canEditJobs ? 'Add cost…' : '—');
        if (!_canEditJobs) return Text(text);
        return Align(
          alignment: Alignment.centerLeft,
          child: TextButton(
            key: ValueKey('project-board-cost:${row['id']}'),
            onPressed: () => _editCost(row),
            child: Text(text),
          ),
        );
      case 'production':
        return Text(value == true ? 'Yes' : '—');
      case 'project_costs':
        // A Project job's Parts and Labor costs (Jose with Shoval, 2026-11-23):
        // red until both are in, since it cannot be completed before.
        if (row['project'] != true) return const Text('—');
        final missing = [
          for (final m in (row['project_missing'] as List?) ?? const []) '$m',
        ];
        final money = '${row['currency'] ?? 'USD'}';
        final pill = StatusPill(
          missing.isEmpty
              ? 'Parts ${formatMoney(row['parts_cost'] as int, currency: money)} · Labor ${formatMoney(row['labor_cost'] as int, currency: money)}'
              : 'Missing ${missing.map((m) => m.split(' (').first).join(', ')}',
          tone: missing.isEmpty ? Tone.ok : Tone.bad,
        );
        return InkWell(
          key: ValueKey('project-board-project-costs:${row['id']}'),
          onTap: _canEditJobs ? () => _editProjectCosts(row) : null,
          child: Align(alignment: Alignment.centerLeft, child: pill),
        );
      case 'payment_date':
        final at = value is String
            ? DateTime.tryParse(value.replaceFirst(' ', 'T'))
            : null;
        if (at == null) return const Text('—');
        final formats = widget.session.me?.display ?? DisplayFormats.fallback;
        return Text(
          '${formats.formatDate(at)} at ${TimeOfDay.fromDateTime(at).format(context)}',
        );
      case 'repair_team':
        // The job's Workiz repair-team / contractor tag (Jose, 2026-11-10).
        final current = value as String?;
        // Only that job's own Workiz account's tags (Jose, 2026-11-10).
        final options = [
          for (final t in (row['repair_options'] as List?) ?? const [])
            if (t is Map) ('${t['name']}', ColourField.parse('${t['colour']}')),
        ];
        if (!_canEditJobs || options.isEmpty) {
          return current == null
              ? const Text('—')
              : Align(
                  alignment: Alignment.centerLeft,
                  child: Tag(current, colour: jobTagColours(row)[current]),
                );
        }
        return MenuAnchor(
          menuChildren: [
            if (current != null)
              MenuItemButton(
                key: ValueKey('project-board-repair:${row['id']}:none'),
                leadingIcon: const Icon(Icons.close, size: 18),
                onPressed: () => _setRepairTeam(row, null),
                child: const Text('Unassign'),
              ),
            for (final (t, colour) in options)
              MenuItemButton(
                key: ValueKey('project-board-repair:${row['id']}:$t'),
                onPressed: () => _setRepairTeam(row, t),
                child: Tag(t, colour: colour),
              ),
          ],
          builder: (context, menu, _) => TextButton(
            key: ValueKey('project-board-repair:${row['id']}'),
            onPressed: () => menu.isOpen ? menu.close() : menu.open(),
            // The one tag, as its coloured chip on one line.
            child: current == null
                ? const Text('Assign…')
                : Tag(current, colour: jobTagColours(row)[current]),
          ),
        );
      case 'technician':
        final name = value as String?;
        if (!_canEditJobs) return Text(name ?? '—', softWrap: true);
        return Align(
          alignment: Alignment.centerLeft,
          child: TextButton(
            key: ValueKey('project-board-technician:${row['id']}'),
            onPressed: () async {
              if (await pickJobTechnician(
                context,
                widget.api,
                '${row['id']}',
                row['performed_by_user_id'] as String?,
              )) {
                _load(quiet: true);
              }
            },
            child: Text(name ?? 'Assign…', softWrap: true),
          ),
        );
      case 'attachments':
        final n = value is int ? value : 0;
        return Align(
          alignment: Alignment.centerLeft,
          child: TextButton.icon(
            key: ValueKey('project-board-files:${row['id']}'),
            onPressed: () => _open(row, tab: 'files'),
            icon: const Icon(Icons.attach_file, size: 18),
            label: Text('$n'),
          ),
        );
      case 'work_order':
        // Jose, 2026-11-17: the job's work order for the crew, as a PDF.
        return Align(
          alignment: Alignment.centerLeft,
          child: TextButton.icon(
            key: ValueKey('project-board-work-order:${row['id']}'),
            onPressed: () => _workOrder(row),
            icon: const Icon(Icons.picture_as_pdf_outlined, size: 18),
            label: const Text('PDF'),
          ),
        );
      case 'notes':
        // Jose, 2026-11-17: "Clicking Notes should open only the notes
        // sidebar, nothing else."
        // Read plain in the cell; bold/italic/underline show in the panel.
        final text = value is String ? NotesMarkup.parse(value).$1 : null;
        return InkWell(
          key: ValueKey('project-board-notes:${row['id']}'),
          onTap: () => _openNotes(row),
          child: Align(
            alignment: Alignment.centerLeft,
            child: text == null
                ? Text(
                    _canEditJobs ? 'Add a note…' : '—',
                    style: theme.textTheme.bodySmall,
                  )
                : Tooltip(
                    message: text,
                    child: Text(
                      text,
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.bodySmall,
                    ),
                  ),
          ),
        );
      case 'required':
        // Line by line, a small gap between items so a long one reads as
        // one (Jose, 2026-11-10).
        if (value == null) return const Text('—');
        // Two items, then "+N more" with all of them on hover, so one job
        // does not make its row five times taller (Jose, 2026-11-16).
        final items = '$value'.split(_newline);
        return Tooltip(
          message: items.length > 2 ? items.join(String.fromCharCode(10)) : '',
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              for (final (i, item) in items.take(2).indexed)
                Padding(
                  padding: EdgeInsets.only(top: i == 0 ? 0 : 5),
                  child: Text(
                    item,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                  ),
                ),
              if (items.length > 2)
                Text(
                  '+${items.length - 2} more',
                  key: ValueKey('project-board-required-more:${row['id']}'),
                  style: TextStyle(
                    color: Theme.of(context).colorScheme.primary,
                  ),
                ),
            ],
          ),
        );
    }
    return null;
  }

  /// The job's repair team, here and in Workiz: a pick replaces the old
  /// one, null unassigns (Jose, 2026-11-10).
  /// Job Cost and Production job: a production job adds 10% of the job's
  /// amount to its Total Cost, as on the Monday boards.
  Future<void> _editCost(Map<String, dynamic> row) async {
    final cost = TextEditingController(
      text: row['job_cost'] is int
          ? ((row['job_cost'] as int) / 100).toStringAsFixed(2)
          : '',
    );
    var production = row['production'] == true;
    final saved = await showSidePanel<bool>(
      context,
      builder: (panel) => StatefulBuilder(
        builder: (context, set) => SidePanel(
          title: 'Job cost',
          subtitle: '${row['customer'] ?? ''}',
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              key: const Key('project-board-cost-save'),
              onPressed: () => Navigator.of(context).pop(true),
              child: const Text('Save'),
            ),
          ],
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              TextField(
                key: const Key('project-board-cost-field'),
                controller: cost,
                autofocus: autofocusOnOpen,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: const InputDecoration(
                  labelText: 'Job cost',
                  prefixText: r'$',
                  border: OutlineInputBorder(),
                ),
              ),
              CheckboxListTile(
                key: const Key('project-board-cost-production'),
                contentPadding: EdgeInsets.zero,
                controlAffinity: ListTileControlAffinity.leading,
                title: const Text('Production job (+10% of the amount)'),
                value: production,
                onChanged: (v) => set(() => production = v ?? false),
              ),
            ],
          ),
        ),
      ),
    );
    final amount = moneyMinor(cost.text);
    cost.dispose();
    if (saved != true || !mounted) return;
    if (amount == badMoney) return _badMoney();
    final r = await widget.api.patch('/project-board/jobs/${row['id']}/cost', {
      'job_cost_minor': amount,
      'production': production,
    });
    if (!mounted) return;
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.reason)));
    }
    if (r.ok) _load(quiet: true);
  }

  /// A Project job's Parts cost and Labor: a contractor's set price, or a
  /// repair team's days, alone or with a helper, at the Settings day rate.
  void _badMoney() => ScaffoldMessenger.of(context).showSnackBar(
    const SnackBar(
      content: Text(
        'Not saved: the amount is not a number. Use digits, like 1300 or 1,300.50.',
      ),
    ),
  );

  Future<void> _editProjectCosts(Map<String, dynamic> row) async {
    String money(Object? minor) =>
        minor is int ? (minor / 100).toStringAsFixed(2) : '';
    int? minor(TextEditingController c) => moneyMinor(c.text);
    final parts = TextEditingController(text: money(row['parts_cost']));
    final price = TextEditingController(text: money(row['labor_price']));
    final days = TextEditingController(text: '${row['labor_days'] ?? ''}');
    var kind = row['labor_kind'] as String?;
    var helper = row['labor_helper'] == true;
    final saved = await showSidePanel<bool>(
      context,
      builder: (panel) => StatefulBuilder(
        builder: (context, set) => SidePanel(
          title: 'Project costs',
          subtitle: '${row['customer'] ?? ''}',
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              key: const Key('project-board-project-costs-save'),
              onPressed: () => Navigator.of(context).pop(true),
              child: const Text('Save'),
            ),
          ],
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              TextField(
                key: const Key('project-board-parts-cost'),
                controller: parts,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: const InputDecoration(
                  labelText: 'Parts cost',
                  prefixText: r'$',
                  border: OutlineInputBorder(),
                ),
              ),
              const SizedBox(height: 12),
              SegmentedButton<String>(
                key: const Key('project-board-labor-kind'),
                emptySelectionAllowed: true,
                showSelectedIcon: false,
                segments: const [
                  ButtonSegment(value: 'contractor', label: Text('Contractor')),
                  ButtonSegment(value: 'team', label: Text('Repair team')),
                ],
                selected: {?kind},
                onSelectionChanged: (v) =>
                    set(() => kind = v.isEmpty ? null : v.first),
              ),
              const SizedBox(height: 12),
              if (kind == 'contractor')
                TextField(
                  key: const Key('project-board-labor-price'),
                  controller: price,
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  decoration: const InputDecoration(
                    labelText: 'Contractor price',
                    prefixText: r'$',
                    border: OutlineInputBorder(),
                  ),
                ),
              if (kind == 'team') ...[
                TextField(
                  key: const Key('project-board-labor-days'),
                  controller: days,
                  keyboardType: TextInputType.number,
                  decoration: const InputDecoration(
                    labelText: 'Days',
                    border: OutlineInputBorder(),
                  ),
                ),
                CheckboxListTile(
                  key: const Key('project-board-labor-helper'),
                  contentPadding: EdgeInsets.zero,
                  controlAffinity: ListTileControlAffinity.leading,
                  title: const Text('With a helper'),
                  value: helper,
                  onChanged: (v) => set(() => helper = v ?? false),
                ),
              ],
            ],
          ),
        ),
      ),
    );
    final body = {
      'parts_cost_minor': minor(parts),
      'labor_kind': kind,
      if (kind == 'contractor') 'labor_price_minor': minor(price),
      if (kind == 'team') ...{
        'labor_days': int.tryParse(days.text.trim()),
        'labor_helper': helper,
      },
    };
    parts.dispose();
    price.dispose();
    days.dispose();
    if (saved != true || !mounted) return;
    if (body.values.contains(badMoney)) return _badMoney();
    final r = await widget.api.patch(
      '/project-board/jobs/${row['id']}/project-costs',
      body,
    );
    if (!mounted) return;
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.reason)));
    }
    if (r.ok) _load(quiet: true);
  }

  Future<void> _setRepairTeam(Map<String, dynamic> row, String? team) async {
    final r = await widget.api.patch(
      '/project-board/jobs/${row['id']}/repair-team',
      {'repair_team': team},
    );
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(
          !r.ok
              ? r.reason
              : team == null
              ? 'Unassigned.'
              : '$team assigned.',
        ),
      ),
    );
    if (r.ok) _load(quiet: true);
  }

  /// "Ready to schedule": adds READY TO SCHEDULE in Workiz; only once
  /// every column it needs is filled.
  Widget _readyButton(Map<String, dynamic> row) {
    final missing = [
      for (final m in (row['ready_missing'] as List?) ?? const []) '$m',
    ];
    final button = FilledButton(
      key: ValueKey('project-board-ready:${row['id']}'),
      // Roomier, and centred in its cell (Jose, 2026-11-10).
      style: FilledButton.styleFrom(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
      ),
      onPressed: missing.isEmpty && _canEditJobs ? () => _ready(row) : null,
      child: const Text('Ready to schedule'),
    );
    return Center(
      child: missing.isEmpty
          ? button
          : Tooltip(
              message: 'Still needs ${missing.join(', ')}',
              child: button,
            ),
    );
  }

  Widget _reviewButton(Map<String, dynamic> row) => Center(
    child: OutlinedButton(
      key: ValueKey('project-board-review:${row['id']}'),
      onPressed: _canEditJobs ? () => _review(row) : null,
      child: const Text('Review'),
    ),
  );

  /// The PM's two sign-offs before Done: the quality review, and the
  /// financials, shown with the job's money; and what still holds Done.
  Future<void> _review(Map<String, dynamic> row) async {
    final id = '${row['id']}';
    final first = await widget.api.get('/project-board/jobs/$id/review');
    if (!mounted) return;
    if (!first.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(first.reason)));
      return;
    }
    var data = Map<String, dynamic>.from(first.data as Map);
    final note = TextEditingController();
    final currency = '${row['currency'] ?? 'USD'}';
    String money(Object? v) =>
        v is int ? formatMoney(v, currency: currency) : '—';
    await showSidePanel<void>(
      context,
      builder: (panel) => StatefulBuilder(
        builder: (context, set) {
          final review = (data['review'] as Map?) ?? const {};
          final m = (data['money'] as Map?) ?? const {};
          final missing = [
            for (final x in (data['missing'] as List?) ?? const []) '$x',
          ];
          Future<void> sign(String step, {bool undo = false}) async {
            final r = await widget.api.post('/project-board/jobs/$id/review', {
              'step': step,
              if (note.text.trim().isNotEmpty) 'note': note.text.trim(),
              'undo': undo,
            });
            if (!r.ok) {
              if (context.mounted) {
                ScaffoldMessenger.of(
                  context,
                ).showSnackBar(SnackBar(content: Text(r.reason)));
              }
              return;
            }
            note.clear();
            set(() => data = Map<String, dynamic>.from(r.data as Map));
          }

          Widget step(String key, String title) {
            final done = review[key] as Map?;
            return ListTile(
              key: ValueKey('project-board-review-$key'),
              contentPadding: EdgeInsets.zero,
              leading: Icon(
                done == null
                    ? Icons.radio_button_unchecked
                    : Icons.check_circle,
              ),
              title: Text(title),
              subtitle: done == null
                  ? null
                  : Text(
                      '${done['by'] ?? ''}${done['note'] == null ? '' : ' · ${done['note']}'}',
                    ),
              trailing: done == null
                  ? FilledButton(
                      key: ValueKey('project-board-review-sign-$key'),
                      onPressed: () => sign(key),
                      child: const Text('Sign off'),
                    )
                  : TextButton(
                      onPressed: () => sign(key, undo: true),
                      child: const Text('Undo'),
                    ),
            );
          }

          return SidePanel(
            title: 'Review',
            subtitle: '${row['number'] ?? ''}',
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  'Total ${money(m['total_minor'])} · Paid ${money(m['paid_minor'])} · Due ${money(m['due_minor'])}',
                ),
                Text(
                  'Parts ${money(m['parts_minor'])} · Labor ${money(m['labor_minor'])} · Margin ${money(m['margin_minor'])}',
                ),
                const SizedBox(height: 12),
                TextField(
                  key: const Key('project-board-review-note'),
                  controller: note,
                  decoration: const InputDecoration(
                    labelText: 'Note with the next sign-off (optional)',
                  ),
                ),
                step('quality', 'Quality review'),
                step('financials', 'Financials review'),
                const SizedBox(height: 8),
                Text(
                  key: const Key('project-board-review-missing'),
                  missing.isEmpty
                      ? 'Ready to be set Done.'
                      : 'Before Done: ${missing.join(', ')}.',
                ),
              ],
            ),
          );
        },
      ),
    );
    if (mounted) _load(quiet: true);
  }

  Future<void> _ready(Map<String, dynamic> row) async {
    final times = await _askTimes(row, title: 'Ready to schedule');
    if (times == null || !mounted) return;
    final r = await widget.api.post(
      '/project-board/jobs/${row['id']}/ready',
      times,
    );
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(r.ok ? 'Moved to Ready to Schedule.' : r.reason)),
    );
    if (r.ok) _load(quiet: true);
  }

  /// Date, time slot, alternative date, alternative time slot, in a side
  /// panel (Jose, 2026-11-10). Pops the four, or null when cancelled.
  Future<Map<String, String>?> _askTimes(
    Map<String, dynamic> row, {
    required String title,
  }) {
    final had = (row['schedule_proposal'] as Map?) ?? const {};
    final fields = {
      for (final k in const ['date', 'slot', 'alt_date', 'alt_slot'])
        k: TextEditingController(text: '${had[k] ?? ''}'),
    };
    final formats = widget.session.me?.display ?? DisplayFormats.fallback;
    return showSidePanel<Map<String, String>>(
      context,
      builder: (panel) => StatefulBuilder(
        builder: (panel, set) {
          final done = fields.values.every((c) => c.text.trim().isNotEmpty);
          Widget slot(String key, String label) => Autocomplete<String>(
            initialValue: TextEditingValue(text: fields[key]!.text),
            optionsBuilder: (v) => _slots.where(
              (s) => s.toLowerCase().contains(v.text.toLowerCase()),
            ),
            onSelected: (v) => set(() => fields[key]!.text = v),
            fieldViewBuilder: (context, c, focus, submit) => TextField(
              key: Key('project-board-times-$key'),
              controller: c,
              focusNode: focus,
              onChanged: (v) => set(() => fields[key]!.text = v),
              decoration: InputDecoration(
                labelText: label,
                hintText: 'e.g. 8 - 11 AM',
                border: const OutlineInputBorder(),
              ),
            ),
          );
          Widget day(String key, String label) => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(label, style: Theme.of(panel).textTheme.labelLarge),
              const SizedBox(height: 4),
              CalendarDayField(
                key: Key('project-board-times-$key'),
                controller: fields[key]!,
                formats: formats,
                dense: true,
                onChanged: (_) => set(() {}),
              ),
            ],
          );
          return SidePanel(
            title: title,
            subtitle: '${row['customer'] ?? ''}',
            actions: [
              TextButton(
                onPressed: () => Navigator.of(panel).pop(),
                child: const Text('Cancel'),
              ),
              FilledButton(
                key: const Key('project-board-times-save'),
                onPressed: done
                    ? () => Navigator.of(panel).pop({
                        for (final e in fields.entries)
                          e.key: e.value.text.trim(),
                      })
                    : null,
                child: const Text('Save'),
              ),
            ],
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                day('date', 'Date'),
                const SizedBox(height: 12),
                slot('slot', 'Time slot'),
                const SizedBox(height: 20),
                day('alt_date', 'Alternative date'),
                const SizedBox(height: 12),
                slot('alt_slot', 'Alternative time slot'),
              ],
            ),
          );
        },
      ),
    );
  }

  /// The Schedule column on Ready to Schedule: the offered times; a click
  /// shows and changes them.
  Widget _proposalCell(Map<String, dynamic> row) {
    final p = (row['schedule_proposal'] as Map?) ?? const {};
    final formats = widget.session.me?.display ?? DisplayFormats.fallback;
    String day(Object? v) {
      final at = DateTime.tryParse('${v ?? ''}');
      return at == null ? '—' : formats.formatDate(at);
    }

    return InkWell(
      key: ValueKey('project-board-proposal:${row['id']}'),
      onTap: _canEditJobs
          ? () async {
              final times = await _askTimes(row, title: 'Schedule');
              if (times == null || !mounted) return;
              final r = await widget.api.patch(
                '/project-board/jobs/${row['id']}/proposal',
                times,
              );
              if (!mounted) return;
              if (!r.ok) {
                ScaffoldMessenger.of(
                  context,
                ).showSnackBar(SnackBar(content: Text(r.reason)));
                return;
              }
              _load(quiet: true);
            }
          : null,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          p.isEmpty
              ? const Text('Set times…')
              : Text(
                  '${day(p['date'])} · ${p['slot']}\nor ${day(p['alt_date'])} · ${p['alt_slot']}',
                ),
          // Several visits, each its own crew and items (Jose + Shoval, 2026-11-23).
          TextButton(
            key: ValueKey('project-board-appointments:${row['id']}'),
            style: TextButton.styleFrom(
              padding: EdgeInsets.zero,
              visualDensity: VisualDensity.compact,
            ),
            onPressed: _canEditJobs ? () => _editAppointments(row) : null,
            child: Text(switch ((row['appointments'] as List?)?.length ?? 0) {
              0 => 'Appointments…',
              1 => '1 appointment',
              final n => '$n appointments',
            }),
          ),
        ],
      ),
    );
  }

  /// The job's visits: when, which crew (a repair team or a technician) and
  /// what each brings. The client's scheduled text lists them all.
  Future<void> _editAppointments(Map<String, dynamic> row) async {
    final rows = [
      for (final a in (row['appointments'] as List?) ?? const [])
        if (a is Map)
          (
            when: TextEditingController(text: '${a['starts_at'] ?? ''}'),
            crew: TextEditingController(text: '${a['crew'] ?? ''}'),
            items: TextEditingController(text: '${a['items'] ?? ''}'),
          ),
    ];
    final crews = {
      for (final t in (row['repair_options'] as List?) ?? const [])
        if (t is Map) '${t['name']}',
      for (final u in _technicians) '${u['name']}',
    }.toList();
    String? error;
    final saved = await showSidePanel<bool>(
      context,
      builder: (panel) => StatefulBuilder(
        builder: (context, set) => SidePanel(
          title: 'Appointments',
          subtitle: '${row['number'] ?? ''}',
          actions: [
            TextButton(
              onPressed: () => Navigator.of(panel).pop(false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              key: const Key('project-board-appointments-save'),
              onPressed: () {
                final bad = rows.any(
                  (r) => !RegExp(
                    r'^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$',
                  ).hasMatch(r.when.text.trim()),
                );
                if (bad) {
                  set(() => error = 'Write each time like 2026-12-01 09:00.');
                  return;
                }
                Navigator.of(panel).pop(true);
              },
              child: const Text('Save'),
            ),
          ],
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (error != null) ...[
                ErrorNote(error!),
                const SizedBox(height: 8),
              ],
              for (final (i, r) in rows.indexed) ...[
                Row(
                  children: [
                    Text(
                      'Visit ${i + 1}',
                      style: Theme.of(context).textTheme.titleSmall,
                    ),
                    const Spacer(),
                    IconButton(
                      tooltip: 'Remove visit',
                      icon: const Icon(Icons.close, size: 18),
                      onPressed: () => set(() => rows.removeAt(i)),
                    ),
                  ],
                ),
                TextField(
                  key: ValueKey('appointment-when-$i'),
                  controller: r.when,
                  decoration: const InputDecoration(
                    labelText: 'When',
                    hintText: '2026-12-01 09:00',
                  ),
                ),
                const SizedBox(height: 8),
                DropdownMenu<String>(
                  key: ValueKey('appointment-crew-$i'),
                  controller: r.crew,
                  expandedInsets: EdgeInsets.zero,
                  enableFilter: true,
                  requestFocusOnTap: true,
                  label: const Text('Repair team or technician'),
                  dropdownMenuEntries: [
                    for (final c in crews)
                      DropdownMenuEntry(value: c, label: c),
                  ],
                ),
                const SizedBox(height: 8),
                TextField(
                  key: ValueKey('appointment-items-$i'),
                  controller: r.items,
                  minLines: 1,
                  maxLines: 3,
                  decoration: const InputDecoration(
                    labelText: 'Items for this visit',
                  ),
                ),
                const SizedBox(height: 16),
              ],
              OutlinedButton.icon(
                key: const Key('project-board-appointment-add'),
                onPressed: () => set(
                  () => rows.add((
                    when: TextEditingController(),
                    crew: TextEditingController(),
                    items: TextEditingController(),
                  )),
                ),
                icon: const Icon(Icons.add),
                label: const Text('Add a visit'),
              ),
            ],
          ),
        ),
      ),
    );
    final body = [
      for (final r in rows)
        {
          'starts_at': r.when.text.trim(),
          'crew': r.crew.text.trim(),
          'items': r.items.text.trim(),
        },
    ];
    // ponytail: not disposed; the closing panel still draws them for a frame or two.
    if (saved != true || !mounted) return;
    final res = await widget.api.put(
      '/project-board/jobs/${row['id']}/appointments',
      {'appointments': body},
    );
    if (!mounted) return;
    if (!res.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(res.reason)));
      return;
    }
    _load(quiet: true);
  }

  Widget _cell(Map<String, dynamic> row, Map<String, dynamic> column) {
    final key = '${column['key']}';
    final value = row[key];
    if (_unscheduledCell(row, key, value) case final special?) return special;
    if (_moneyKeys.contains(key)) {
      return Text(
        value is int
            ? formatMoney(value, currency: '${row['currency'] ?? 'USD'}')
            : '—',
        // Digits line up while centred (Jose, 2026-11-12).
        style: const TextStyle(fontFeatures: [FontFeature.tabularFigures()]),
      );
    }
    if (value is List) {
      // Tags: one chip each, in its Workiz colour where known (Jose,
      // 2026-11-10), else coloured like any label column.
      if (value.isEmpty) return const Text('—');
      final workiz = key == 'tags'
          ? jobTagColours(row)
          : const <String, Color>{};
      if (workiz.isNotEmpty) {
        return Wrap(
          spacing: 4,
          runSpacing: 4,
          children: [for (final t in value) Tag('$t', colour: workiz['$t'])],
        );
      }
      final named = (_labels[key] as Map?) ?? const {};
      return Wrap(
        spacing: 4,
        runSpacing: 4,
        children: [
          for (final t in value)
            StatusPill(
              '$t',
              tone:
                  Tone.values
                      .where(
                        (tone) =>
                            tone.name ==
                            '${named.entries.where((e) => '${e.key}'.toLowerCase() == '$t'.toLowerCase()).firstOrNull?.value}',
                      )
                      .firstOrNull ??
                  Tone.neutral,
            ),
        ],
      );
    }
    final text = key == 'created' || key == 'scheduled'
        ? _date(value)
        : (value == null || '$value'.isEmpty ? '—' : '$value');
    if (column['as_label'] == true && text != '—') {
      final named = ((_labels[key] as Map?) ?? const {}).entries
          .where((e) => '${e.key}'.toLowerCase() == text.toLowerCase())
          .firstOrNull
          ?.value;
      final tone =
          Tone.values.where((t) => t.name == '$named').firstOrNull ??
          (key == 'status' ? toneForJobStatus(text) : Tone.neutral);
      return Align(
        alignment: Alignment.centerLeft,
        child: StatusPill(text, tone: tone),
      );
    }
    return Text(
      text,
      style: key == 'customer'
          ? Theme.of(
              context,
            ).textTheme.bodyMedium?.copyWith(fontWeight: FontWeight.w700)
          : null,
    );
  }

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, box) {
      final view = View.of(context);
      _room = box.maxHeight + view.viewInsets.bottom / view.devicePixelRatio;
      return _board(context);
    },
  );

  /// The Board chip's own key; never a server tab.
  static const _boardKey = 'board';

  /// The stage last open, so the Board chip returns to it.
  String? _lastStage;

  Widget _board(BuildContext context) {
    final theme = Theme.of(context);
    final rows = _rows;
    final shown = _shown;
    final selected = shown.indexWhere((t) => t.$1 == _tab);
    final stageKeys = {for (final t in _tabs) t.$1};
    final stages = [
      for (final t in shown)
        if (stageKeys.contains(t.$1)) t,
    ];
    final onStage = stageKeys.contains(_tab);
    if (onStage) _lastStage = _tab;
    // The top strip: every tab that is not a stage, with one Board where
    // the stages were (before Settings).
    final top = <(String, String, IconData)>[
      for (final t in shown)
        if (!stageKeys.contains(t.$1)) t,
    ];
    if (stages.isNotEmpty) {
      final at = top.indexWhere((t) => t.$1 == 'settings');
      top.insert(at < 0 ? top.length : at, (
        _boardKey,
        'Board',
        Icons.view_kanban_outlined,
      ));
    }
    final columns = [
      for (final c in _columns)
        if (c['visible'] != false && (_money || !_moneyKeys.contains(c['key'])))
          c,
    ];
    // A first Action column where the sub-tab has an action (Jose,
    // 2026-11-16); every sub-tab is otherwise the same table.
    final Widget Function(Map<String, dynamic>)? action = switch (_tab) {
      'unscheduled' => _readyButton,
      'ready_to_schedule' => _proposalCell,
      // The PM's quality and financials sign-off (Jose's PM flow, 2026-11-23).
      'in_progress' || 'done_waiting_payment' => _reviewButton,
      _ => null,
    };
    final keys = [
      if (action != null) '_action',
      for (final c in columns) '${c['key']}',
    ];

    // The sub-tabs stay drawn while a sub-tab loads or fails.
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        // One Board (design 218, Jose 2026-12-01): the six stages are pills
        // under it; Dashboard, Inbox, Repair teams and Settings stay tabs.
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
          child: TabBarLike(
            key: const Key('project-board-tabs'),
            windowPaths: [
              for (final (key, _, _) in top)
                AppWindow.pathFor(
                  'project_board',
                  tab: key == _boardKey ? (stages.firstOrNull?.$1 ?? key) : key,
                ),
            ],
            labels: [for (final (_, name, icon) in top) (name, icon)],
            selected: top.indexWhere(
              (t) => t.$1 == (onStage ? _boardKey : _tab),
            ),
            onSelected: (i) => _switch(
              shown.indexWhere(
                (t) =>
                    t.$1 ==
                    (top[i].$1 == _boardKey
                        ? (_lastStage ?? stages.first.$1)
                        : top[i].$1),
              ),
            ),
          ),
        ),
        if (onStage)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: TabBarLike(
              key: const Key('project-board-stages'),
              level: TabLevel.secondary,
              windowPaths: [
                for (final (key, _, _) in stages)
                  AppWindow.pathFor('project_board', tab: key),
              ],
              labels: [
                for (final (key, name, icon) in stages)
                  (
                    _counts[key] is int ? '$name · ${_counts[key]}' : name,
                    icon,
                  ),
              ],
              selected: stages.indexWhere((t) => t.$1 == _tab),
              onSelected: (i) =>
                  _switch(shown.indexWhere((t) => t.$1 == stages[i].$1)),
            ),
          ),
        Expanded(
          child: AsyncBody(
            loading: _loading && !_loaded,
            error: _error,
            onRetry: _load,
            child: _page_(context, [
              if (_tab == 'inbox')
                _ProjectInbox(
                  api: widget.api,
                  session: widget.session,
                  canReply: _canEditJobs,
                )
              else if (_tab == 'teams')
                RepairTeamsTab(api: widget.api)
              else if (_tab == 'dashboard')
                _PartsDashboard(
                  api: widget.api,
                  formats:
                      widget.session.me?.display ?? DisplayFormats.fallback,
                  canEdit: _canEditJobs,
                )
              else if (_tab == 'settings')
                _BoardSettings(
                  api: widget.api,
                  session: widget.session,
                  scope: _scope,
                  columns: _columns,
                  labels: _labels,
                  onSaved: _load,
                )
              else ...[
                // The search takes what is left of the row (Jose,
                // 2026-11-10); on a narrow window it wraps below.
                LayoutBuilder(
                  builder: (context, box) {
                    final search = ListSearch(
                      key: const Key('project-board-search'),
                      controller: _search,
                      hint:
                          'Customer, job number, phone, address or technician',
                      width: box.maxWidth >= 900 ? double.infinity : 280,
                      onChanged: _searched,
                    );
                    final items = <Widget>[
                      Text(
                        '${shown[selected].$2} · $_total jobs',
                        style: theme.textTheme.titleMedium,
                      ),
                      if (_updated case final at?)
                        Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Text(
                              'Updated ${TimeOfDay.fromDateTime(at).format(context)}',
                              key: const Key('project-board-updated'),
                              style: theme.textTheme.bodySmall,
                            ),
                            IconButton(
                              key: const Key('project-board-refresh'),
                              tooltip: 'Refresh now',
                              icon: const Icon(Icons.refresh, size: 18),
                              onPressed: _fetching
                                  ? null
                                  : () => _load(quiet: true),
                            ),
                          ],
                        ),
                      DropdownMenu<String>(
                        enableFilter: true,
                        requestFocusOnTap: true,
                        key: const Key('project-board-franchise'),
                        // The same size as the search beside it, and a
                        // list that scrolls past the screen's height
                        // (Jose, 2026-11-10).
                        width: 280,
                        menuHeight: 420,
                        hintText: 'Franchise',
                        leadingIcon: const Icon(Icons.store_outlined, size: 18),
                        inputDecorationTheme: InputDecorationTheme(
                          isDense: true,
                          constraints: BoxConstraints.tightFor(
                            height: ListSearch.height,
                          ),
                          contentPadding: const EdgeInsets.symmetric(
                            horizontal: 12,
                          ),
                          border: OutlineInputBorder(
                            borderRadius: BorderRadius.circular(8),
                          ),
                        ),
                        initialSelection: _franchise ?? '',
                        onSelected: (v) =>
                            _pick(v == null || v.isEmpty ? null : v),
                        dropdownMenuEntries: [
                          const DropdownMenuEntry(value: '', label: 'All'),
                          // Hierarchy order from the server, indented by level.
                          for (final f in _franchises)
                            DropdownMenuEntry(
                              value: '${f['value']}',
                              label: '${f['label']}',
                              labelWidget: Padding(
                                padding: EdgeInsets.only(
                                  left: 16.0 * ((f['depth'] as int?) ?? 0),
                                ),
                                child: Text('${f['label']}'),
                              ),
                            ),
                        ],
                      ),
                    ];
                    if (box.maxWidth < 900) {
                      return Wrap(
                        spacing: 16,
                        runSpacing: 8,
                        crossAxisAlignment: WrapCrossAlignment.center,
                        children: [...items, search],
                      );
                    }
                    return Row(
                      children: [
                        for (final w in items) ...[
                          w,
                          const SizedBox(width: 16),
                        ],
                        Expanded(child: search),
                      ],
                    );
                  },
                ),
                const SizedBox(height: 12),
                if (rows.isEmpty && _fetching)
                  const LinearProgressIndicator()
                else if (rows.isEmpty)
                  Text(
                    _q.isNotEmpty
                        ? 'No job matches "$_q".'
                        : 'No jobs in ${shown[selected].$2}.',
                  )
                else ...[
                  // A thin bar while new rows are on their way; the old
                  // ones stay put (Jose, 2026-11-16).
                  SizedBox(
                    height: 2,
                    child: _fetching
                        ? const LinearProgressIndicator(
                            key: Key('project-board-refreshing'),
                          )
                        : null,
                  ),
                  // Typing on a phone the totals fold: with them the table
                  // ran 35 px past the bottom (mobile review 11-24).
                  if (_totals case final t?)
                    FoldWhileTyping(child: _totalsStrip(t)),
                  _fill(
                    (height) => ListTable(
                      key: ValueKey('project-board-table:$_tab'),
                      // Fills the window down to its bottom edge: rows scroll
                      // inside, so the headings and the sideways bar never
                      // move, also as more rows load (Jose, 2026-11-16).
                      height: height,
                      footer: _more(),
                      // Dragged widths, per person on every device (Jose,
                      // 2026-11-10), by column key.
                      widths: _widths(keys),
                      onResize: (i, w) => _resize(keys[i], w),
                      rowKey: (i) =>
                          ValueKey('project-board-job:${rows[i]['id']}'),
                      onTap: (i) => _open(rows[i]),
                      columns: [
                        // First, so the button is on screen before any
                        // sideways scroll (Jose, 2026-11-16: "Ready to sch").
                        if (action != null) const ListColumn('Action', flex: 4),
                        for (final c in columns)
                          ListColumn(
                            '${c['label'] ?? c['key']}',
                            flex: c['key'] == 'required' || c['key'] == 'tags'
                                ? 4
                                : 2,
                            center: _moneyKeys.contains(c['key']),
                            onSort: _sortable.contains(c['key'])
                                ? () => _sortBy('${c['key']}')
                                : null,
                            sorted: _sortKey == c['key'] ? _sortDesc : null,
                            // Jose, 2026-11-17: "Just let me drag them".
                            frame: _canEditJobs
                                ? (h) => _dragHeading('${c['key']}', h)
                                : null,
                          ),
                      ],
                      rows: [
                        for (final row in rows)
                          [
                            if (action != null) action(row),
                            for (final c in columns) _cell(row, c),
                          ],
                      ],
                    ),
                  ),
                ],
              ],
            ]),
          ),
        ),
      ],
    );
  }
}

/// The Settings sub-tab: the company's columns, label colours, which job
/// statuses make each sub-tab, and the tags that are a part status. Saved
/// as the settings they are (project_board.*), so MCP and Settings read the
/// same values.
class _BoardSettings extends StatefulWidget {
  const _BoardSettings({
    required this.api,
    required this.session,
    required this.scope,
    required this.columns,
    required this.labels,
    required this.onSaved,
  });

  final ApiClient api;
  final Session session;
  final Map<String, String> scope;
  final List<Map<String, dynamic>> columns;
  final Map<String, dynamic> labels;
  final VoidCallback onSaved;

  @override
  State<_BoardSettings> createState() => _BoardSettingsState();
}

class _BoardSettingsState extends State<_BoardSettings> {
  /// The sub-tab open, kept for this person.
  late String _sub = switch (widget
      .session
      .me
      ?.preferences['project_board.settings_tab']) {
    final String saved when _settingsTabs.any((t) => t.$1 == saved) => saved,
    _ => 'columns',
  };

  late final List<Map<String, dynamic>> _columns = [
    for (final c in widget.columns) {...c},
  ];
  late final Map<String, List<(TextEditingController, String)>> _labels = {
    for (final MapEntry(:key, :value) in widget.labels.entries)
      key: [
        for (final MapEntry(key: v, value: tone) in (value as Map).entries)
          (TextEditingController(text: '$v'), '$tone'),
      ],
  };
  final Map<String, List<String>> _statuses = {};
  final Map<String, bool?> _scheduled = {};
  final Map<String, List<String>> _tabTags = {};
  final Map<String, bool> _anyTag = {};
  List<String> _partTags = [];

  /// Suppliers and same-day pickup stores (Jose, 2026-11-17: "we need to set
  /// up list of supplier"): id, name, address, phone, kind.
  final List<_SupplierRow> _suppliers = [];

  /// The texts to the client (Jose, 2026-11-17), each a switch, its wording
  /// and when it was switched on; all OFF until he approves the wording.
  final Map<String, ({bool on, String? since, PlaceholderTextController text})>
  _clientTexts = {};
  final Map<String, List<String>> _tabNoTags = {};

  /// The company's real job statuses and tags, most used first.
  List<String> _knownStatuses = const [];
  List<String> _knownTags = const [];
  Map<String, Color> _tagColours = const {};

  /// Settings for the new columns (Jose, 2026-11-10).
  List<Map<String, dynamic>> _repairTeams = [];
  List<Map<String, dynamic>> _users = const [];
  List<String> _repairColours = const [];

  /// The team whose Delete is waiting for its confirmation, in the card.
  String? _deletingTeam;
  final Set<String> _readyNeeds = {};

  /// Roles that can be picked as Technician (Jose, 2026-11-16).
  List<String> _knownRoles = const [];
  List<String> _techRoles = [];
  final _warnDays = TextEditingController();
  final _badDays = TextEditingController();
  bool _ready = false;

  /// Settings › Stages (design 215): the stage open, the search over the
  /// stages, and the rules as last saved, to tell an unsaved change.
  String _stage = _tabs.first.$1;
  String _stageQuery = '';
  String? _stagesSaved;
  // The settings could not be read: nothing is shown or saved, so defaults
  // never overwrite real settings (audit 2026-11-27).
  bool _readFailed = false;
  String? _saving;
  String? _error;

  @override
  void initState() {
    super.initState();
    _read();
  }

  @override
  void dispose() {
    for (final list in _labels.values) {
      for (final (c, _) in list) {
        c.dispose();
      }
    }
    _warnDays.dispose();
    _badDays.dispose();
    for (final r in _suppliers) {
      r.dispose();
    }
    for (final t in _clientTexts.values) {
      t.text.dispose();
    }
    super.dispose();
  }

  Future<void> _read() async {
    final (r, o, t) = await (
      widget.api.get('/settings', widget.scope),
      widget.api.get('/project-board/options'),
      widget.api.get('/project-board/repair-teams'),
    ).wait;
    if (!mounted) return;
    final byKey = {
      for (final s in (r.ok && r.data is List ? r.data as List : const []))
        '${(s as Map)['key']}': s['value'],
    };
    final tabs = (byKey['project_board.tabs'] as Map?) ?? const {};
    final options = o.ok && o.data is Map ? o.data as Map : const {};
    setState(() {
      _error = r.ok ? null : r.message;
      _readFailed = !r.ok;
      _knownStatuses = [
        for (final s in (options['statuses'] as List?) ?? const []) '$s',
      ];
      _knownTags = [
        for (final t in (options['tags'] as List?) ?? const []) '$t',
      ];
      // The teams already there, before the company's first change too
      // (Jose, 2026-11-16), in their Workiz colours.
      final teams = t.ok && t.data is Map ? t.data as Map : const {};
      _tagColours = {
        ...jobTagColours({'tag_colours': teams['tag_colours']}),
        ...jobTagColours({'tag_colours': options['tag_colours']}),
      };
      _repairTeams = [
        for (final t
            in (teams['list'] as List?) ??
                (byKey['project_board.repair_tags'] as List?) ??
                const [])
          t is Map ? Map<String, dynamic>.from(t) : {'name': '$t'},
      ];
      _users = [
        for (final u in (options['users'] as List?) ?? const [])
          if (u is Map) Map<String, dynamic>.from(u),
      ];
      _repairColours = [
        for (final c in (options['repair_colours'] as List?) ?? const []) '$c',
      ];
      _knownRoles = [
        for (final r in (options['roles'] as List?) ?? const []) '$r',
      ];
      _techRoles = [
        for (final r
            in (byKey['project_board.technician_roles'] as List?) ??
                const ['Technician', 'Local Manager'])
          '$r',
      ];
      _readyNeeds
        ..clear()
        ..addAll([
          for (final k
              in (byKey['project_board.ready_requires'] as List?) ??
                  const [
                    'service_area',
                    'technician',
                    'repair_team',
                    'attachment',
                    'note',
                  ])
            '$k',
        ]);
      final days = (byKey['project_board.status_days'] as Map?) ?? const {};
      _warnDays.text = '${days['warn'] ?? 2}';
      _badDays.text = '${days['bad'] ?? 3}';
      _applyStages(tabs);
      _partTags = [
        for (final t in (byKey['project_board.part_tags'] as List?) ?? const [])
          '$t',
      ];
      final texts =
          (byKey['project_board.client_messages'] as Map?) ?? const {};
      for (final (kind, _) in _clientTextKinds) {
        final t = (texts[kind] as Map?) ?? const {};
        _clientTexts[kind]?.text.dispose();
        _clientTexts[kind] = (
          on: t['on'] == true,
          since: t['since'] as String?,
          text: PlaceholderTextController(
            text: t['text'] as String? ?? '',
            known: _clientTextTokens,
          ),
        );
      }
      for (final r in _suppliers) {
        r.dispose();
      }
      _suppliers
        ..clear()
        ..addAll([
          for (final v
              in (byKey['project_board.suppliers'] as List?) ?? const [])
            if (v is Map) _SupplierRow(Map<String, dynamic>.from(v)),
        ]);
      // Job Status starts from the company's own statuses, not an empty list.
      final status = _labels['status'];
      if (status != null && status.isEmpty) {
        for (final s in _knownStatuses) {
          status.add((
            TextEditingController(text: s),
            toneForJobStatus(s).name,
          ));
        }
      }
      _stagesSaved = jsonEncode(_stageValues());
      _ready = true;
    });
  }

  void _applyStages(Map tabs) {
    for (final (key, _, _) in _tabs) {
      final rule = (tabs[key] as Map?) ?? const {};
      _statuses[key] = [
        for (final s in (rule['statuses'] as List?) ?? const []) '$s',
      ];
      _scheduled[key] = rule['scheduled'] as bool?;
      _tabTags[key] = [
        for (final t in (rule['tags'] as List?) ?? const []) '$t',
      ];
      _anyTag[key] = rule['tags_mode'] == 'any';
      _tabNoTags[key] = [
        for (final t in (rule['tags_none'] as List?) ?? const []) '$t',
      ];
    }
  }

  /// Every stage's rule and what Ready to Schedule needs, as saved.
  Map<String, Object> _stageValues() => {
    'project_board.tabs': {
      for (final (key, _, _) in _tabs)
        key: {
          'statuses': _statuses[key]!,
          if (_tabTags[key]!.isNotEmpty) ...{
            'tags': _tabTags[key]!,
            'tags_mode': _anyTag[key] == true ? 'any' : 'all',
          },
          if (_tabNoTags[key]!.isNotEmpty) 'tags_none': _tabNoTags[key]!,
          if (_scheduled[key] != null) 'scheduled': _scheduled[key]!,
        },
    },
    'project_board.ready_requires': [..._readyNeeds]..sort(),
  };

  void _undoStages() {
    final saved = jsonDecode(_stagesSaved!) as Map;
    setState(() {
      _applyStages(saved['project_board.tabs'] as Map);
      _readyNeeds
        ..clear()
        ..addAll([
          for (final k in saved['project_board.ready_requires'] as List) '$k',
        ]);
    });
  }

  /// A stage's rule in one line, for the list of stages.
  String _stageSummary(String key) {
    final tags = _tabTags[key]!;
    final none = _tabNoTags[key]!;
    return [
      if (_statuses[key]!.isEmpty)
        'No status: lists nothing'
      else
        _statuses[key]!.join(', '),
      if (tags.isNotEmpty)
        '${tags.length < 2
                ? ''
                : _anyTag[key] == true
                ? 'any of '
                : 'all of '}'
            '${tags.join(', ')}',
      if (none.isNotEmpty) 'not ${none.join(', ')}',
      if (_scheduled[key] case final set?) set ? 'date set' : 'no date',
    ].join(' · ');
  }

  /// Settings › Stages (design 215, Jose 2026-11-30: "it looks poorly
  /// done"): the stages in a list, each with its rule in one line, and the
  /// open one's rule as a labelled form beside it; on a phone it opens in
  /// place. One Save writes every stage.
  Widget _stagesPane(bool phone) {
    final theme = Theme.of(context);
    final q = _stageQuery.trim().toLowerCase();
    final shown = [
      for (final t in _tabs)
        if (q.isEmpty ||
            '${t.$2} ${_stageSummary(t.$1)}'.toLowerCase().contains(q))
          t,
    ];
    final search = ListSearch(
      key: const Key('project-board-stage-search'),
      hint: 'Find a stage, status or tag',
      width: double.infinity,
      onChanged: (v) => setState(() => _stageQuery = v),
    );
    Widget tile((String, String, IconData) t, {Widget? trailing}) => ListTile(
      key: ValueKey('project-board-stage:${t.$1}'),
      selected: t.$1 == _stage,
      selectedTileColor: phone ? null : theme.colorScheme.primaryContainer,
      selectedColor: theme.colorScheme.onSurface,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
      contentPadding: const EdgeInsets.symmetric(horizontal: 12),
      title: Text(t.$2, style: const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: Text(
        _stageSummary(t.$1),
        maxLines: 2,
        overflow: TextOverflow.ellipsis,
        style: theme.textTheme.bodySmall,
      ),
      trailing: trailing,
      onTap: () => setState(() => _stage = t.$1),
    );
    const nothing = Padding(
      padding: EdgeInsets.all(12),
      child: Text('No stage matches.'),
    );

    if (phone) {
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          search,
          const SizedBox(height: 8),
          if (shown.isEmpty) nothing,
          for (final t in shown)
            Card(
              margin: const EdgeInsets.only(bottom: 8),
              shape: t.$1 == _stage
                  ? RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(14),
                      side: BorderSide(color: theme.colorScheme.primary),
                    )
                  : null,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  tile(
                    t,
                    trailing: Icon(
                      t.$1 == _stage ? Icons.expand_less : Icons.expand_more,
                    ),
                  ),
                  if (t.$1 == _stage)
                    Padding(
                      padding: const EdgeInsets.fromLTRB(12, 0, 12, 12),
                      child: _stageEditor(t.$1, t.$2, phone: true),
                    ),
                ],
              ),
            ),
        ],
      );
    }
    final open = _tabs.firstWhere((t) => t.$1 == _stage);
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SizedBox(
          width: 290,
          child: Card(
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.all(10),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  search,
                  const SizedBox(height: 6),
                  if (shown.isEmpty) nothing,
                  for (final t in shown)
                    Padding(
                      padding: const EdgeInsets.only(top: 4),
                      child: tile(t),
                    ),
                ],
              ),
            ),
          ),
        ),
        const SizedBox(width: 16),
        Expanded(
          child: Card(
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(20, 16, 20, 16),
              child: _stageEditor(open.$1, open.$2, phone: false),
            ),
          ),
        ),
      ],
    );
  }

  /// One stage's rule: a label beside each line on a desktop, above it on
  /// a phone; buttons, not dropdowns.
  Widget _stageEditor(String key, String name, {required bool phone}) {
    final theme = Theme.of(context);
    final muted = theme.textTheme.bodySmall;
    Widget field(String label, Widget child) {
      final text = Text(
        label,
        style: theme.textTheme.labelLarge?.copyWith(
          color: theme.colorScheme.onSurfaceVariant,
        ),
      );
      return Padding(
        padding: const EdgeInsets.only(bottom: 16),
        child: phone
            ? Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [text, const SizedBox(height: 6), child],
              )
            : Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  SizedBox(
                    width: 170,
                    child: Padding(
                      padding: const EdgeInsets.only(top: 8),
                      child: text,
                    ),
                  ),
                  Expanded(child: child),
                ],
              ),
      );
    }

    Widget choice(
      String k,
      String value,
      List<(String, String)> options,
      ValueChanged<String> onChanged,
    ) => Align(
      alignment: Alignment.centerLeft,
      child: SegmentedButton<String>(
        key: ValueKey(k),
        showSelectedIcon: false,
        segments: [
          for (final (v, l) in options) ButtonSegment(value: v, label: Text(l)),
        ],
        selected: {value},
        onSelectionChanged: (v) => setState(() => onChanged(v.first)),
      ),
    );

    return Column(
      key: ValueKey('project-board-tab-card:$key'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (!phone) Text(name, style: theme.textTheme.titleLarge),
        Text(
          'A job shows here when it matches every line below.',
          style: muted,
        ),
        const SizedBox(height: 16),
        field(
          'Status is one of',
          _chips(
            'project-board-statuses:$key',
            _knownStatuses,
            _statuses[key]!,
          ),
        ),
        field(
          'Has tags',
          Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Wrap(
                spacing: 8,
                runSpacing: 8,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  choice(
                    'project-board-tags-mode:$key',
                    _anyTag[key] == true ? 'any' : 'all',
                    const [('all', 'All of'), ('any', 'Any of')],
                    (v) => _anyTag[key] = v == 'any',
                  ),
                  _tagPicker('project-board-tab-tags:$key', _tabTags[key]!),
                ],
              ),
              const SizedBox(height: 4),
              Text("None chosen: tags don't matter.", style: muted),
            ],
          ),
        ),
        field(
          'Never with tags',
          _tagPicker('project-board-tab-no-tags:$key', _tabNoTags[key]!),
        ),
        field(
          'Scheduled date',
          choice(
            'project-board-scheduled:$key',
            switch (_scheduled[key]) {
              true => 'yes',
              false => 'no',
              null => 'any',
            },
            const [
              ('any', 'Any'),
              ('yes', 'Must be set'),
              ('no', 'Must be empty'),
            ],
            (v) => _scheduled[key] = switch (v) {
              'yes' => true,
              'no' => false,
              _ => null,
            },
          ),
        ),
        if (key == 'ready_to_schedule')
          field(
            'Needs before it moves on',
            Wrap(
              spacing: 6,
              runSpacing: 6,
              children: [
                for (final (k, label) in const [
                  ('service_area', 'Service Area'),
                  ('technician', 'Technician'),
                  ('repair_team', 'Repair Team / Contractor'),
                  ('attachment', 'At least one attachment'),
                  ('note', 'At least one note'),
                ])
                  FilterChip(
                    key: ValueKey('project-board-ready-needs:$k'),
                    label: Text(label),
                    selected: _readyNeeds.contains(k),
                    onSelected: (on) => setState(
                      () => on ? _readyNeeds.add(k) : _readyNeeds.remove(k),
                    ),
                  ),
              ],
            ),
          ),
        _stagesSaveBar(),
      ],
    );
  }

  /// The one Save for every stage, saying when something is not saved yet.
  Widget _stagesSaveBar() {
    final theme = Theme.of(context);
    final changed = jsonEncode(_stageValues()) != _stagesSaved;
    return Container(
      padding: const EdgeInsets.only(top: 12),
      decoration: BoxDecoration(
        border: Border(top: BorderSide(color: theme.dividerColor)),
      ),
      child: Row(
        children: [
          if (changed) ...[
            Icon(
              Icons.circle,
              size: 8,
              color: ToneColours.of(context, Tone.caution).ink,
            ),
            const SizedBox(width: 8),
            Flexible(
              child: Text('Not saved yet', style: theme.textTheme.bodySmall),
            ),
          ],
          const Spacer(),
          if (changed)
            TextButton(
              key: const Key('project-board-undo:stages'),
              onPressed: _saving != null ? null : _undoStages,
              child: const Text('Undo'),
            ),
          const SizedBox(width: 8),
          FilledButton(
            key: const Key('project-board-save:stages'),
            onPressed: _saving != null || !changed
                ? null
                : () async {
                    final values = _stageValues();
                    if (await _save('stages', values) && mounted) {
                      setState(() => _stagesSaved = jsonEncode(values));
                    }
                  },
            child: Text(_saving == 'stages' ? 'Saving…' : 'Save stages'),
          ),
        ],
      ),
    );
  }

  Future<bool> _save(String card, Map<String, Object> values) async {
    if (_readFailed) return false;
    setState(() => _saving = card);
    String? failed;
    for (final MapEntry(:key, :value) in values.entries) {
      final r = await widget.api.patch('/settings/$key', {
        'value': value,
      }, widget.scope);
      if (!r.ok) failed ??= r.message;
    }
    if (!mounted) return false;
    setState(() => _saving = null);
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(failed ?? 'Project Management settings saved.')),
    );
    if (failed == null) widget.onSaved();
    return failed == null;
  }

  Map<String, Object> _labelValues() => {
    'project_board.labels': {
      for (final MapEntry(:key, :value) in _labels.entries)
        key: {
          for (final (c, tone) in value)
            if (c.text.trim().isNotEmpty) c.text.trim(): tone,
        },
    },
  };

  /// Where parts are ordered from (red on the board) and the same-day pickup
  /// stores (yellow), offered in each part's Supplier box.
  Widget _suppliersCard() => _card(
    'suppliers',
    'Suppliers',
    'Where parts are ordered from, and the stores for a same-day pickup.',
    [
      for (final (i, r) in _suppliers.indexed)
        Padding(
          key: ValueKey('project-board-supplier-$i'),
          padding: const EdgeInsets.only(bottom: 10),
          child: Wrap(
            spacing: 8,
            runSpacing: 8,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              for (final (c, label, w) in [
                (r.name, 'Name', 200.0),
                (r.address, 'Address', 260.0),
                (r.phone, 'Phone', 150.0),
              ])
                SizedBox(
                  width: w,
                  child: TextField(
                    controller: c,
                    decoration: InputDecoration(
                      isDense: true,
                      labelText: label,
                      border: const OutlineInputBorder(),
                    ),
                  ),
                ),
              SegmentedButton<String>(
                showSelectedIcon: false,
                segments: const [
                  ButtonSegment(value: 'order', label: Text('Order')),
                  ButtonSegment(
                    value: 'pickup',
                    label: Text('Same-day pickup'),
                  ),
                ],
                selected: {r.kind},
                onSelectionChanged: (v) => setState(() => r.kind = v.first),
              ),
              IconButton(
                tooltip: 'Remove',
                icon: const Icon(Icons.close, size: 18),
                onPressed: () =>
                    setState(() => _suppliers.removeAt(i).dispose()),
              ),
            ],
          ),
        ),
      Align(
        alignment: Alignment.centerLeft,
        child: TextButton.icon(
          key: const Key('project-board-supplier-add'),
          onPressed: () =>
              setState(() => _suppliers.add(_SupplierRow(const {}))),
          icon: const Icon(Icons.add, size: 18),
          label: const Text('Add a supplier'),
        ),
      ),
    ],
    () => {
      'project_board.suppliers': [
        for (final r in _suppliers)
          if (r.name.text.trim().isNotEmpty) r.value,
      ],
    },
  );

  /// What ClientMessages::fill replaces, in its order.
  static const _clientTextTokens = [
    '{client_first}',
    '{company}',
    '{date}',
    '{appointments}',
    '{link}',
    '{job}',
    '{balance}',
    '{work_order}',
    '{pm_name}',
    '{pm_phone}',
  ];

  static const _clientTextKinds = [
    ('project_link', 'When a job reaches the board: the project link'),
    (
      'scheduled',
      'When it is scheduled (also sends the work order to the crew)',
    ),
    ('day_before', 'The day before the appointment'),
    ('complete', 'When it is complete: thank you'),
  ];

  /// Each text to the client: its switch and wording (Jose, 2026-11-17).
  /// Switching one on only reaches jobs from then on; replies land in Inbox.
  Widget _clientTextsCard() => _card(
    'client-texts',
    'Texts to the client',
    'Off until switched on. ${_clientTextTokens.join(', ')} fill in. '
        'Replies land in Inbox.',
    [
      for (final (kind, label) in _clientTextKinds)
        if (_clientTexts[kind] case final t?)
          Padding(
            key: ValueKey('project-board-client-text-$kind'),
            padding: const EdgeInsets.only(bottom: 12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                SwitchListTile(
                  key: ValueKey('project-board-client-text-on-$kind'),
                  contentPadding: EdgeInsets.zero,
                  dense: true,
                  title: Text(label),
                  value: t.on,
                  onChanged: (on) => setState(
                    () => _clientTexts[kind] = (
                      on: on,
                      // Only jobs from now on: never the backlog.
                      since: on
                          ? DateTime.now().toUtc().toIso8601String()
                          : null,
                      text: t.text,
                    ),
                  ),
                ),
                TextField(
                  controller: t.text,
                  minLines: 2,
                  maxLines: 5,
                  decoration: const InputDecoration(
                    isDense: true,
                    border: OutlineInputBorder(),
                  ),
                ),
              ],
            ),
          ),
    ],
    () => {
      'project_board.client_messages': {
        for (final MapEntry(key: kind, value: t) in _clientTexts.entries)
          kind: {'on': t.on, 'since': t.since, 'text': t.text.text.trim()},
      },
    },
  );

  /// A titled card with its one-line explanation and its own Save.
  Widget _card(
    String id,
    String title,
    String explain,
    List<Widget> body,
    Map<String, Object> Function() values,
  ) {
    final theme = Theme.of(context);
    return Card(
      margin: const EdgeInsets.only(bottom: 16),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(title, style: theme.textTheme.titleMedium),
            PlaceholderText(explain, style: theme.textTheme.bodySmall),
            const SizedBox(height: 12),
            ...body,
            const SizedBox(height: 12),
            Align(
              alignment: Alignment.centerRight,
              child: FilledButton(
                key: Key('project-board-save:$id'),
                onPressed: _saving != null ? null : () => _save(id, values()),
                child: Text(_saving == id ? 'Saving…' : 'Save'),
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// The Repair Team / Contractor list (Jose, 2026-11-10): managed here,
  /// each a Workiz tag on every account, with a phone or a user. Each change
  /// is saved at once and shows what every Workiz account answered.
  Widget _repairCard() {
    final theme = Theme.of(context);
    String? userName(Object? id) =>
        _users.where((u) => u['id'] == id).firstOrNull?['name'] as String?;
    return Card(
      key: const Key('project-board-repair-teams'),
      margin: const EdgeInsets.only(bottom: 16),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Repair teams / contractors',
              style: theme.textTheme.titleMedium,
            ),
            Text(
              'Each is a job tag in every Workiz account: adding, renaming or deleting one here does it there too.',
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: 12),
            for (final t in _repairTeams)
              ListTile(
                key: ValueKey('project-board-repair-team:${t['name']}'),
                dense: true,
                contentPadding: EdgeInsets.zero,
                title: Align(
                  alignment: Alignment.centerLeft,
                  child: Tag('${t['name']}', colour: _tagColours[t['name']]),
                ),
                subtitle: _deletingTeam == t['name']
                    ? Text(
                        'Delete ${t['name']} from every Workiz account?',
                        style: TextStyle(color: theme.colorScheme.error),
                      )
                    : Text(
                        [
                          if ('${t['phone'] ?? ''}'.isNotEmpty) '${t['phone']}',
                          ?userName(t['user_id']),
                        ].join(' · '),
                      ),
                trailing: Wrap(
                  spacing: 4,
                  children: _deletingTeam == t['name']
                      ? [
                          TextButton(
                            key: ValueKey(
                              'project-board-repair-team-keep:${t['name']}',
                            ),
                            onPressed: () =>
                                setState(() => _deletingTeam = null),
                            child: const Text('Keep'),
                          ),
                          FilledButton(
                            key: ValueKey(
                              'project-board-repair-team-confirm:${t['name']}',
                            ),
                            style: FilledButton.styleFrom(
                              backgroundColor: theme.colorScheme.error,
                              foregroundColor: theme.colorScheme.onError,
                            ),
                            onPressed: _saving != null
                                ? null
                                : () => _sendRepairTeam({
                                    'op': 'delete',
                                    'name': t['name'],
                                  }),
                            child: const Text('Delete'),
                          ),
                        ]
                      : [
                          TextButton(
                            key: ValueKey(
                              'project-board-repair-team-rename:${t['name']}',
                            ),
                            onPressed: _saving != null
                                ? null
                                : () => _editRepairTeam(t),
                            child: const Text('Rename'),
                          ),
                          TextButton(
                            key: ValueKey(
                              'project-board-repair-team-remove:${t['name']}',
                            ),
                            onPressed: _saving != null
                                ? null
                                : () => setState(
                                    () => _deletingTeam = '${t['name']}',
                                  ),
                            child: const Text('Delete'),
                          ),
                        ],
                ),
              ),
            Align(
              alignment: Alignment.centerLeft,
              child: TextButton.icon(
                key: const Key('project-board-repair-tags-add'),
                onPressed: _saving != null ? null : () => _editRepairTeam(null),
                icon: const Icon(Icons.add, size: 18),
                label: const Text('Add a repair team / contractor'),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _editRepairTeam(Map<String, dynamic>? team) async {
    final body = await showSidePanel<Map<String, Object?>>(
      context,
      builder: (_) =>
          _RepairTeamPanel(team: team, users: _users, colours: _repairColours),
    );
    if (body == null || !mounted) return;
    await _sendRepairTeam(body);
  }

  /// One add, rename or delete, here and on every Workiz account.
  Future<void> _sendRepairTeam(Map<String, Object?> body) async {
    setState(() => _saving = 'repair');
    final r = await widget.api.post('/project-board/repair-teams', body);
    if (!mounted) return;
    setState(() {
      _saving = null;
      _deletingTeam = null;
    });
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.message)));
      return;
    }
    final data = r.data as Map;
    final outcomes = (data['outcomes'] as Map?) ?? const {};
    setState(
      () => _repairTeams = [
        for (final t in (data['list'] as List?) ?? const [])
          Map<String, dynamic>.from(t as Map),
      ],
    );
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(
        SnackBar(
          content: Text(
            outcomes.isEmpty
                ? 'Saved.'
                : [
                    for (final e in outcomes.entries) '${e.key}: ${e.value}',
                  ].join(_newline),
          ),
        ),
      );
  }

  /// The chosen tags as coloured chips, and "+ Add tag" opening a searchable
  /// list (Jose, 2026-11-10: the ~95 chips were a wall, four times over).
  Widget _tagPicker(String key, List<String> chosen) => Wrap(
    key: Key(key),
    spacing: 6,
    runSpacing: 6,
    crossAxisAlignment: WrapCrossAlignment.center,
    children: [
      for (final t in chosen)
        InputChip(
          label: Text(
            t,
            style: _tagColours[t] == null
                ? null
                : TextStyle(color: inkOn(_tagColours[t]!)),
          ),
          backgroundColor: _tagColours[t],
          onDeleted: () => setState(() => chosen.remove(t)),
        ),
      ActionChip(
        key: Key('$key-add'),
        avatar: const Icon(Icons.add, size: 16),
        label: const Text('Add tag'),
        onPressed: () async {
          final picked = await showSearchPicker<String>(
            context,
            title: 'Add a tag',
            options: [
              for (final t in _knownTags)
                if (!chosen.contains(t))
                  SearchOption(
                    value: t,
                    label: t,
                    child: Align(
                      alignment: Alignment.centerLeft,
                      child: Tag(t, colour: _tagColours[t]),
                    ),
                  ),
            ],
          );
          if (picked != null && mounted) setState(() => chosen.add(picked));
        },
      ),
    ],
  );

  /// Every known value as a chip, the chosen ones ticked; a chosen value the
  /// company no longer uses stays listed so it can be unticked.
  Widget _chips(String key, List<String> known, List<String> chosen) {
    bool same(String a, String b) => a.toLowerCase() == b.toLowerCase();
    return Wrap(
      key: Key(key),
      spacing: 6,
      runSpacing: 6,
      children: [
        for (final v in [
          ...known,
          ...chosen.where((c) => !known.any((k) => same(k, c))),
        ])
          FilterChip(
            label: Text(v),
            selected: chosen.any((c) => same(c, v)),
            onSelected: (on) => setState(() {
              chosen.removeWhere((c) => same(c, v));
              if (on) chosen.add(v);
            }),
          ),
      ],
    );
  }

  Widget _labelRow(
    String column,
    int i,
    TextEditingController text,
    String tone,
  ) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        children: [
          Expanded(
            child: TextField(
              controller: text,
              onChanged: (_) => setState(() {}),
              decoration: const InputDecoration(
                isDense: true,
                hintText: 'Value, as it reads',
              ),
            ),
          ),
          const SizedBox(width: 12),
          for (final (t, name) in _swatches)
            Tooltip(
              message: name,
              child: InkWell(
                key: ValueKey('project-board-swatch:$column:$i:${t.name}'),
                customBorder: const CircleBorder(),
                onTap: () =>
                    setState(() => _labels[column]![i] = (text, t.name)),
                child: Container(
                  width: 24,
                  height: 24,
                  margin: const EdgeInsets.symmetric(horizontal: 2),
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: ToneColours.of(context, t).ink,
                    border: tone == t.name
                        ? Border.all(
                            color: theme.colorScheme.onSurface,
                            width: 3,
                          )
                        : null,
                  ),
                ),
              ),
            ),
          const SizedBox(width: 12),
          SizedBox(
            width: 180,
            child: Align(
              alignment: Alignment.centerLeft,
              child: StatusPill(
                text.text.isEmpty ? 'Preview' : text.text,
                tone:
                    Tone.values.where((t) => t.name == tone).firstOrNull ??
                    Tone.neutral,
              ),
            ),
          ),
          IconButton(
            tooltip: 'Remove',
            icon: const Icon(Icons.close),
            onPressed: () => setState(() => _labels[column]!.removeAt(i)),
          ),
        ],
      ),
    );
  }

  /// One column's row: its name, drag handle, Shown and coloured label.
  /// Below 600 px the name takes a line of its own above the controls; beside
  /// them it was squeezed to nothing, and the rows could not be told apart
  /// (mobile review 2026-11-13).
  Widget _columnRow(int i, Map<String, dynamic> c, {required bool phone}) {
    final name = TextFormField(
      key: ValueKey('project-board-column-name:${c['key']}'),
      initialValue: '${c['label'] ?? ''}',
      decoration: const InputDecoration(isDense: true),
      onChanged: (v) => c['label'] = v,
    );
    final controls = [
      const Text('Shown'),
      Switch(
        value: c['visible'] != false,
        onChanged: (v) => setState(() => c['visible'] = v),
      ),
      Flexible(
        child: Tooltip(
          message:
              'Draw each value as a coloured chip. Pick the colours under Label colours.',
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Checkbox(
                value: c['as_label'] == true,
                onChanged: (v) => setState(() {
                  c['as_label'] = v == true;
                  if (v == true) {
                    _labels.putIfAbsent('${c['key']}', () => []);
                  }
                }),
              ),
              const Flexible(
                child: Text(
                  'Show as coloured label',
                  overflow: TextOverflow.ellipsis,
                ),
              ),
            ],
          ),
        ),
      ),
    ];
    final handle = ReorderableDragStartListener(
      index: i,
      child: const Icon(Icons.drag_indicator),
    );
    final key = ValueKey('project-board-column:${c['key']}');
    if (phone) {
      return Padding(
        key: key,
        padding: const EdgeInsets.only(bottom: 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                handle,
                const SizedBox(width: 8),
                Expanded(child: name),
              ],
            ),
            Padding(
              padding: const EdgeInsets.only(left: 32),
              child: Row(children: controls),
            ),
          ],
        ),
      );
    }
    return Row(
      key: key,
      children: [
        handle,
        const SizedBox(width: 8),
        Expanded(child: name),
        const SizedBox(width: 8),
        ...controls,
      ],
    );
  }

  @override
  Widget build(BuildContext context) {
    if (!_ready) return const LinearProgressIndicator();
    if (_readFailed) {
      return Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          ErrorNote('The settings could not be read: ${_error ?? 'try again'}'),
          const SizedBox(height: 8),
          OutlinedButton.icon(
            key: const Key('project-board-settings-retry'),
            onPressed: () {
              setState(() => _ready = false);
              _read();
            },
            icon: const Icon(Icons.refresh),
            label: const Text('Retry'),
          ),
        ],
      );
    }
    final theme = Theme.of(context);
    final phone = MediaQuery.sizeOf(context).width < 600;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (_error != null) Text(_error!),
        // Five sub-tabs instead of one long page (Shoval, 2026-11-18): the
        // same cards and the same saves, grouped by what they are about.
        TabBarLike(
          key: const Key('project-board-settings-tabs'),
          level: TabLevel.secondary,
          labels: [for (final t in _settingsTabs) (t.$2, t.$3)],
          selected: _settingsTabs.indexWhere((t) => t.$1 == _sub),
          onSelected: (i) {
            setState(() => _sub = _settingsTabs[i].$1);
            widget.session.setPreference(
              'project_board.settings_tab',
              _settingsTabs[i].$1,
            );
          },
        ),
        const SizedBox(height: 12),
        if (_sub == 'columns') ...[
          _card(
            'columns',
            'Columns',
            'Rename, drag to reorder, and choose which columns show.',
            [
              ReorderableListView(
                key: const Key('project-board-columns'),
                shrinkWrap: true,
                buildDefaultDragHandles: false,
                physics: const NeverScrollableScrollPhysics(),
                onReorder: (from, to) => setState(() {
                  final c = _columns.removeAt(from);
                  _columns.insert(to > from ? to - 1 : to, c);
                }),
                children: [
                  for (final (i, c) in _columns.indexed)
                    _columnRow(i, c, phone: phone),
                ],
              ),
            ],
            () => {'project_board.columns': _columns, ..._labelValues()},
          ),
          _card(
            'labels',
            'Label colours',
            'The colour each value gets in a column shown as coloured labels.',
            [
              for (final c in _columns)
                if (c['as_label'] == true) ...[
                  Text(
                    '${c['label'] ?? c['key']}',
                    style: theme.textTheme.titleSmall,
                  ),
                  for (final (i, (text, tone))
                      in (_labels['${c['key']}'] ?? []).indexed)
                    _labelRow('${c['key']}', i, text, tone),
                  TextButton.icon(
                    key: ValueKey('project-board-add-label:${c['key']}'),
                    onPressed: () => setState(
                      () => (_labels['${c['key']}'] ??= []).add((
                        TextEditingController(),
                        Tone.neutral.name,
                      )),
                    ),
                    icon: const Icon(Icons.add),
                    label: const Text('Add value'),
                  ),
                  const SizedBox(height: 8),
                ],
            ],
            _labelValues,
          ),
          _card(
            'status_days',
            'Status Time colours',
            'Green below the first number of days, yellow from it, red from the second.',
            [
              Wrap(
                spacing: 12,
                runSpacing: 8,
                children: [
                  for (final (c, label, key) in [
                    (
                      _warnDays,
                      'Yellow from (days)',
                      'project-board-warn-days',
                    ),
                    (_badDays, 'Red from (days)', 'project-board-bad-days'),
                  ])
                    SizedBox(
                      width: 180,
                      child: TextField(
                        key: Key(key),
                        controller: c,
                        keyboardType: TextInputType.number,
                        decoration: InputDecoration(
                          isDense: true,
                          labelText: label,
                          border: const OutlineInputBorder(),
                        ),
                      ),
                    ),
                ],
              ),
            ],
            () => {
              'project_board.status_days': {
                'warn': int.tryParse(_warnDays.text.trim()) ?? 2,
                'bad': int.tryParse(_badDays.text.trim()) ?? 3,
              },
            },
          ),
        ],
        if (_sub == 'stages') _stagesPane(phone),
        if (_sub == 'team') ...[
          _card(
            'tech_roles',
            'Roles that can be picked as Technician',
            'The technician picker lists only active users holding one of these roles.',
            [
              Wrap(
                key: const Key('project-board-tech-roles'),
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final r in {..._knownRoles, ..._techRoles})
                    FilterChip(
                      key: ValueKey('project-board-tech-role:$r'),
                      label: Text(r),
                      selected: _techRoles.any(
                        (t) => t.toLowerCase() == r.toLowerCase(),
                      ),
                      onSelected: (on) => setState(() {
                        _techRoles.removeWhere(
                          (t) => t.toLowerCase() == r.toLowerCase(),
                        );
                        if (on) _techRoles.add(r);
                      }),
                    ),
                ],
              ),
            ],
            () => {'project_board.technician_roles': _techRoles},
          ),
          _repairCard(),
        ],
        if (_sub == 'parts') ...[
          _card(
            'parts',
            'Part status',
            'The job tags shown in the Part Status column.',
            [
              KeyedSubtree(
                key: const Key('project-board-part-tags'),
                child: _tagPicker('project-board-part-tags-chips', _partTags),
              ),
            ],
            () => {'project_board.part_tags': _partTags},
          ),
          _suppliersCard(),
        ],
        if (_sub == 'texts') ...[_clientTextsCard()],
      ],
    );
  }
}

/// Settings' sub-tabs (Shoval, 2026-11-18): key, label, icon.
const _settingsTabs = [
  ('columns', 'Columns', Icons.view_column_outlined),
  ('stages', 'Stages', Icons.view_kanban_outlined),
  ('team', 'Team', Icons.groups_outlined),
  ('parts', 'Parts & suppliers', Icons.inventory_2_outlined),
  ('texts', 'Client texts', Icons.sms_outlined),
];

/// The label colours, named as a person sees them.
const _swatches = [
  (Tone.neutral, 'Grey'),
  (Tone.info, 'Blue'),
  (Tone.caution, 'Amber'),
  (Tone.review, 'Teal'),
  (Tone.ok, 'Green'),
  (Tone.bad, 'Red'),
];

List<Map<String, dynamic>> _maps(Object? list) => [
  for (final m in (list as List?) ?? const [])
    (m as Map).cast<String, dynamic>(),
];

const _moneyKeys = {
  'paid',
  'pending',
  'total',
  'job_cost',
  'total_cost',
  'production',
  'project_costs',
};

/// Jose's six sub-tabs (2026-11-06): the server's key, the label, the icon.
const _tabs = [
  ('unscheduled', 'Unscheduled', Icons.event_busy_outlined),
  ('ready_to_schedule', 'Ready to Schedule', Icons.event_available_outlined),
  ('scheduled', 'Scheduled', Icons.calendar_month_outlined),
  ('in_progress', 'In Progress', Icons.construction_outlined),
  ('done_waiting_payment', 'Done Waiting Payment', Icons.payments_outlined),
  ('complete', 'Complete', Icons.task_alt),
];

/// One required item per line, as the server joins them.
const _newline = '\n';

/// Time slots offered in the Ready to schedule questions; any other can be typed.
const _slots = ['8 - 11 AM', '11 AM - 2 PM', '2 - 5 PM'];

/// The parts selector (Jose, 2026-11-10, and 2026-11-17): each part's
/// item, quantity and price; In stock (green, done), Order from a supplier
/// (red) or Same-day pickup at a store (yellow); where it goes; and
/// Received once it is here. Pops the list to save, or null.
class _PartsPanel extends StatefulWidget {
  const _PartsPanel({
    required this.customer,
    required this.parts,
    required this.formats,
    this.suppliers = const [],
    this.technicians = const [],
  });

  final String customer;
  final List<Map<String, dynamic>> parts;
  final DisplayFormats formats;
  final List<Map<String, dynamic>> suppliers;
  final List<Map<String, dynamic>> technicians;

  @override
  State<_PartsPanel> createState() => _PartsPanelState();
}

/// One part being edited.
class _PartRow {
  _PartRow(Map<String, dynamic> p)
    : id = p['id'] as String?,
      kind = '${p['kind'] ?? 'stock'}',
      was = p['supplier'] is Map
          ? Map<String, dynamic>.from(p['supplier'] as Map)
          : null,
      supplierId = (p['supplier'] as Map?)?['id'] as String?,
      destination = p['destination'] as String?,
      received = p['received_at'] != null,
      paidBy = p['paid_by_user_id'] as String?,
      paidByName = p['paid_by'] as String?,
      techPaid = p['paid_by_user_id'] != null,
      reimbursed = p['reimbursed_at'] != null,
      item = TextEditingController(text: '${p['item'] ?? ''}'),
      quantity = TextEditingController(text: '${p['quantity'] ?? 1}'),
      price = TextEditingController(
        text: p['price_minor'] is num
            ? ((p['price_minor'] as num) / 100).toStringAsFixed(2)
            : '',
      ),
      delivery = TextEditingController(text: '${p['delivery_on'] ?? ''}'),
      remind = TextEditingController(
        text: () {
          final at = DateTime.tryParse('${p['remind_at'] ?? ''}')?.toLocal();
          return at == null
              ? ''
              : at.toIso8601String().substring(0, 16).replaceFirst('T', ' ');
        }(),
      ),
      remindNote = TextEditingController(text: p['remind_note'] as String?);

  final String? id;
  String kind;

  /// The supplier as it was picked, for one that has left the list since.
  final Map<String, dynamic>? was;
  String? supplierId;
  String? destination;
  bool received;

  /// Bought by the technician with his own money (Merav, 2026-11-19).
  bool techPaid;
  String? paidBy;
  final String? paidByName;
  bool reimbursed;
  final TextEditingController item;
  final TextEditingController quantity;
  final TextEditingController price;
  final TextEditingController delivery;

  /// A reminder on this part (Jose, 2026-11-17): `YYYY-MM-DD HH:MM`, local.
  final TextEditingController remind;
  final TextEditingController remindNote;

  /// The reminder as the server takes it, UTC, or null.
  String? get remindAt => DateTime.tryParse(
    remind.text.trim().replaceFirst(' ', 'T'),
  )?.toUtc().toIso8601String();

  void dispose() {
    item.dispose();
    quantity.dispose();
    price.dispose();
    delivery.dispose();
    remind.dispose();
    remindNote.dispose();
  }
}

class _PartsPanelState extends State<_PartsPanel> {
  late final List<_PartRow> _rows = [for (final p in widget.parts) _PartRow(p)];

  @override
  void dispose() {
    for (final r in _rows) {
      r.dispose();
    }
    super.dispose();
  }

  List<Map<String, dynamic>> get _value => [
    for (final r in _rows)
      if (r.item.text.trim().isNotEmpty)
        {
          'id': ?r.id,
          'kind': r.kind,
          'item': r.item.text.trim(),
          'quantity': int.tryParse(r.quantity.text.trim()) ?? 1,
          'price_minor': moneyMinor(r.price.text),
          if (r.kind == 'order' && r.delivery.text.trim().isNotEmpty)
            'delivery_on': r.delivery.text.trim(),
          if (r.kind != 'stock') ...{
            'supplier_id': r.supplierId,
            'destination': r.destination,
            'received': r.received,
          },
          if (r.techPaid && r.paidBy != null) ...{
            'paid_by_user_id': r.paidBy,
            'reimbursed': r.reimbursed,
          },
          if (r.remindAt case final at?) ...{
            'remind_at': at,
            if (r.remindNote.text.trim().isNotEmpty)
              'remind_note': r.remindNote.text.trim(),
          },
        },
  ];

  Map<String, dynamic>? _supplier(_PartRow r) {
    for (final s in widget.suppliers) {
      if (s['id'] == r.supplierId) return s;
    }
    return r.was != null && r.was!['id'] == r.supplierId ? r.was : null;
  }

  String _where(
    _PartRow r,
    Map<String, dynamic>? supplier,
  ) => switch (r.destination) {
    'warehouse' => 'Work order: warehouse pickup.',
    'customer' => "At the customer's location.",
    'supplier' =>
      supplier == null
          ? 'Collected at the supplier.'
          : 'Collected at ${[supplier['name'], supplier['address']].whereType<String>().join(', ')}.',
    _ => '',
  };

  Widget _part(BuildContext context, int i, _PartRow r) {
    final theme = Theme.of(context);
    InputDecoration box(String label) => InputDecoration(
      isDense: true,
      labelText: label,
      border: const OutlineInputBorder(),
    );
    final fill = ToneColours.of(context, switch (r.kind) {
      'stock' => Tone.ok,
      'pickup' => Tone.caution,
      _ => Tone.bad,
    }).fill;
    final picked = _supplier(r);
    final choices = [
      for (final s in widget.suppliers)
        if (s['kind'] == r.kind) s,
    ];

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: TextField(
                    key: ValueKey('project-board-part-item-$i'),
                    controller: r.item,
                    decoration: box('Item'),
                  ),
                ),
                IconButton(
                  tooltip: 'Remove',
                  icon: const Icon(Icons.close, size: 18),
                  onPressed: () => setState(() => _rows.removeAt(i).dispose()),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: r.quantity,
                    keyboardType: TextInputType.number,
                    decoration: box('Quantity'),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: TextField(
                    controller: r.price,
                    keyboardType: const TextInputType.numberWithOptions(
                      decimal: true,
                    ),
                    decoration: box('Price'),
                  ),
                ),
              ],
            ),
            CheckboxListTile(
              key: ValueKey('project-board-part-tech-paid-$i'),
              contentPadding: EdgeInsets.zero,
              dense: true,
              controlAffinity: ListTileControlAffinity.leading,
              title: const Text('Paid by technician (reimburse)'),
              value: r.techPaid,
              onChanged: (v) => setState(() => r.techPaid = v ?? false),
            ),
            if (r.techPaid) ...[
              SearchPickerField<String?>(
                key: ValueKey('project-board-part-paid-by-$i'),
                value: r.paidBy,
                label: 'Technician',
                hint: 'Who paid',
                isDense: true,
                options: [
                  for (final u in widget.technicians)
                    SearchOption<String?>(
                      value: '${u['id']}',
                      label: '${u['name']}',
                    ),
                  if (r.paidBy != null &&
                      !widget.technicians.any((u) => u['id'] == r.paidBy))
                    SearchOption<String?>(
                      value: r.paidBy,
                      label: r.paidByName ?? 'Former user',
                    ),
                ],
                onChanged: (v) => setState(() => r.paidBy = v),
              ),
              CheckboxListTile(
                key: ValueKey('project-board-part-reimbursed-$i'),
                contentPadding: EdgeInsets.zero,
                dense: true,
                controlAffinity: ListTileControlAffinity.leading,
                title: const Text('Reimbursed'),
                value: r.reimbursed,
                onChanged: (v) => setState(() => r.reimbursed = v ?? false),
              ),
            ],
            const SizedBox(height: 8),
            SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              child: SegmentedButton<String>(
                key: ValueKey('project-board-part-kind-$i'),
                showSelectedIcon: false,
                style: ButtonStyle(
                  backgroundColor: WidgetStateProperty.resolveWith(
                    (states) =>
                        states.contains(WidgetState.selected) ? fill : null,
                  ),
                ),
                segments: const [
                  ButtonSegment(value: 'stock', label: Text('In stock')),
                  ButtonSegment(value: 'order', label: Text('Order')),
                  ButtonSegment(
                    value: 'pickup',
                    label: Text('Same-day pickup'),
                  ),
                ],
                selected: {r.kind},
                onSelectionChanged: (v) => setState(() {
                  r.kind = v.first;
                  if (_supplier(r)?['kind'] != r.kind) r.supplierId = null;
                  r.destination ??= r.kind == 'pickup'
                      ? 'supplier'
                      : 'warehouse';
                }),
              ),
            ),
            if (r.kind != 'stock') ...[
              const SizedBox(height: 8),
              SearchPickerField<String?>(
                key: ValueKey('project-board-part-supplier-$i'),
                value: r.supplierId,
                label: r.kind == 'pickup' ? 'Pickup store' : 'Supplier',
                hint: choices.isEmpty ? 'Add them in Settings' : 'Choose one',
                isDense: true,
                options: [
                  for (final s in choices)
                    SearchOption<String?>(
                      value: '${s['id']}',
                      label: '${s['name']}',
                      detail: s['address'] as String?,
                    ),
                  if (picked != null &&
                      !choices.any((s) => s['id'] == picked['id']))
                    SearchOption<String?>(
                      value: '${picked['id']}',
                      label: '${picked['name']}',
                      detail: 'No longer on the list',
                    ),
                ],
                onChanged: (v) => setState(() => r.supplierId = v),
              ),
              const SizedBox(height: 8),
              Text('Goes to', style: theme.textTheme.labelLarge),
              const SizedBox(height: 4),
              SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: SegmentedButton<String>(
                  key: ValueKey('project-board-part-where-$i'),
                  showSelectedIcon: false,
                  emptySelectionAllowed: true,
                  segments: const [
                    ButtonSegment(value: 'warehouse', label: Text('Warehouse')),
                    ButtonSegment(
                      value: 'customer',
                      label: Text('Customer location'),
                    ),
                    ButtonSegment(value: 'supplier', label: Text('Supplier')),
                  ],
                  selected: {?r.destination},
                  onSelectionChanged: (v) => setState(
                    () => r.destination = v.isEmpty ? null : v.first,
                  ),
                ),
              ),
              if (_where(r, picked) case final where when where.isNotEmpty) ...[
                const SizedBox(height: 4),
                Text(
                  where,
                  key: ValueKey('project-board-part-where-line-$i'),
                  style: theme.textTheme.bodySmall,
                ),
              ],
              if (r.kind == 'order') ...[
                const SizedBox(height: 8),
                Text('Delivery date', style: theme.textTheme.labelLarge),
                const SizedBox(height: 4),
                CalendarDayField(
                  controller: r.delivery,
                  formats: widget.formats,
                  dense: true,
                ),
              ],
              Text('Remind me', style: theme.textTheme.labelLarge),
              const SizedBox(height: 4),
              CalendarDayField(
                key: ValueKey('project-board-part-remind-$i'),
                controller: r.remind,
                formats: widget.formats,
                withTime: true,
                dense: true,
              ),
              const SizedBox(height: 6),
              TextField(
                controller: r.remindNote,
                decoration: box('Reminder note'),
              ),
              CheckboxListTile(
                key: ValueKey('project-board-part-received-$i'),
                contentPadding: EdgeInsets.zero,
                dense: true,
                controlAffinity: ListTileControlAffinity.leading,
                title: const Text('Received'),
                value: r.received,
                onChanged: (v) => setState(() => r.received = v ?? false),
              ),
            ],
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) => SidePanel(
    title: 'Parts',
    subtitle: widget.customer,
    actions: [
      TextButton(
        onPressed: () => Navigator.of(context).pop(),
        child: const Text('Cancel'),
      ),
      FilledButton(
        key: const Key('project-board-parts-save'),
        onPressed: () => _value.any((p) => p['price_minor'] == badMoney)
            ? ScaffoldMessenger.of(context).showSnackBar(
                const SnackBar(
                  content: Text(
                    'A price is not a number. Use digits, like 1300 or 1,300.50.',
                  ),
                ),
              )
            : Navigator.of(context).pop(_value),
        child: const Text('Save'),
      ),
    ],
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final (i, r) in _rows.indexed) _part(context, i, r),
        Align(
          alignment: Alignment.centerLeft,
          child: TextButton.icon(
            key: const Key('project-board-part-add'),
            onPressed: () => setState(
              () => _rows.add(_PartRow(const {'kind': 'order', 'quantity': 1})),
            ),
            icon: const Icon(Icons.add, size: 18),
            label: const Text('Add a part'),
          ),
        ),
      ],
    ),
  );
}

/// Adding or changing one repair team / contractor: its name, (new) its
/// Workiz colour, a phone or a user; Delete removes it everywhere. Pops the
/// request body for POST /project-board/repair-teams, or null.
class _RepairTeamPanel extends StatefulWidget {
  const _RepairTeamPanel({
    required this.team,
    required this.users,
    required this.colours,
  });

  final Map<String, dynamic>? team;
  final List<Map<String, dynamic>> users;
  final List<String> colours;

  @override
  State<_RepairTeamPanel> createState() => _RepairTeamPanelState();
}

class _RepairTeamPanelState extends State<_RepairTeamPanel> {
  late final _name = TextEditingController(
    text: '${widget.team?['name'] ?? ''}',
  );
  late final _phone = TextEditingController(
    text: '${widget.team?['phone'] ?? ''}',
  );
  late String? _userId = widget.team?['user_id'] as String?;
  late String? _colour = widget.colours.firstOrNull;
  bool _deleting = false;

  @override
  void dispose() {
    _name.dispose();
    _phone.dispose();
    super.dispose();
  }

  bool get _isNew => widget.team == null;

  @override
  Widget build(BuildContext context) {
    final user = widget.users.where((u) => u['id'] == _userId).firstOrNull;
    return SidePanel(
      title: _isNew
          ? 'Add a repair team / contractor'
          : 'Repair team / contractor',
      actions: [
        if (!_isNew)
          TextButton(
            key: const Key('project-board-repair-team-delete'),
            onPressed: () => _deleting
                ? Navigator.of(context).pop(<String, Object?>{
                    'op': 'delete',
                    'name': widget.team!['name'],
                  })
                : setState(() => _deleting = true),
            child: Text(
              _deleting ? 'Delete from every Workiz account' : 'Delete',
            ),
          ),
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: const Text('Cancel'),
        ),
        ValueListenableBuilder(
          valueListenable: _name,
          builder: (context, name, _) => FilledButton(
            key: const Key('project-board-repair-team-save'),
            onPressed: name.text.trim().isEmpty
                ? null
                : () => Navigator.of(context).pop(<String, Object?>{
                    'op': _isNew ? 'create' : 'update',
                    'name': _isNew ? name.text.trim() : widget.team!['name'],
                    if (!_isNew) 'to': name.text.trim(),
                    if (_isNew) 'color': _colour,
                    'phone': _phone.text.trim().isEmpty
                        ? null
                        : _phone.text.trim(),
                    'user_id': _userId,
                  }),
            child: const Text('Save'),
          ),
        ),
      ],
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          TextField(
            key: const Key('project-board-repair-team-name'),
            controller: _name,
            decoration: const InputDecoration(
              labelText: 'Name (the Workiz tag)',
              border: OutlineInputBorder(),
            ),
          ),
          if (_isNew) ...[
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              children: [
                for (final c in widget.colours)
                  ChoiceChip(
                    key: ValueKey('project-board-repair-colour:$c'),
                    showCheckmark: false,
                    label: const SizedBox(width: 16, height: 16),
                    backgroundColor: ColourField.parse(c),
                    selectedColor: ColourField.parse(c),
                    side: _colour == c ? const BorderSide(width: 3) : null,
                    selected: _colour == c,
                    onSelected: (_) => setState(() => _colour = c),
                  ),
              ],
            ),
          ],
          const SizedBox(height: 12),
          TextField(
            key: const Key('project-board-repair-team-phone'),
            controller: _phone,
            keyboardType: TextInputType.phone,
            decoration: const InputDecoration(
              labelText: 'Phone',
              border: OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 12),
          OutlinedButton.icon(
            key: const Key('project-board-repair-team-user'),
            icon: const Icon(Icons.person_outline, size: 18),
            label: Text('${user?['name'] ?? 'Pick a user'}'),
            onPressed: () async {
              final picked = await showSearchPicker<String>(
                context,
                title: 'User',
                value: _userId,
                options: [
                  const SearchOption(value: '', label: 'Nobody'),
                  for (final u in widget.users)
                    SearchOption(value: '${u['id']}', label: '${u['name']}'),
                ],
              );
              if (picked != null && mounted) {
                setState(() => _userId = picked.isEmpty ? null : picked);
              }
            },
          ),
        ],
      ),
    );
  }
}

/// Clicking Notes on the board (Jose, 2026-11-17): the job's notes and
/// nothing else, read with the job and added in place.
class _NotesPanel extends StatefulWidget {
  const _NotesPanel({
    required this.api,
    required this.jobId,
    required this.title,
    required this.formats,
    this.addRefusal,
  });

  final ApiClient api;
  final String jobId;
  final String title;
  final DisplayFormats formats;
  final String? addRefusal;

  @override
  State<_NotesPanel> createState() => _NotesPanelState();
}

class _NotesPanelState extends State<_NotesPanel> {
  final _draft = FormattedNotesController();
  List<Map<String, dynamic>>? _notes;
  String? _workiz;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _draft.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final response = await widget.api.get('/jobs/${widget.jobId}');
    if (!mounted) return;
    final row = response.data;
    setState(() {
      if (!response.ok || row is! Map) {
        _error = response.reason;
        return;
      }
      _notes = jobNotes(row['notes']);
      _workiz = row['workiz_notes'] as String?;
    });
  }

  @override
  Widget build(BuildContext context) => SidePanel(
    key: const ValueKey('project-board-notes-panel'),
    title: 'Notes',
    subtitle: widget.title,
    width: 460,
    child: _notes == null
        ? (_error == null
              ? const Padding(
                  padding: EdgeInsets.all(32),
                  child: Center(child: CircularProgressIndicator()),
                )
              : Text(_error!))
        : JobNotes(
            api: widget.api,
            jobId: widget.jobId,
            notes: _notes!,
            draft: _draft,
            formats: widget.formats,
            addRefusal: widget.addRefusal,
            workizNotes: _workiz,
            onAdded: (note) => setState(() => _notes = [note, ..._notes!]),
            onChanged: (notes) => setState(() => _notes = notes),
          ),
  );
}

/// One supplier in Settings while it is edited.
class _SupplierRow {
  _SupplierRow(Map<String, dynamic> v)
    : id =
          v['id'] as String? ??
          's-${DateTime.now().microsecondsSinceEpoch.toRadixString(36)}',
      kind = v['kind'] == 'pickup' ? 'pickup' : 'order',
      name = TextEditingController(text: v['name'] as String? ?? ''),
      address = TextEditingController(text: v['address'] as String? ?? ''),
      phone = TextEditingController(text: v['phone'] as String? ?? '');

  /// Kept across edits: a part points at its supplier by it.
  final String id;
  String kind;
  final TextEditingController name;
  final TextEditingController address;
  final TextEditingController phone;

  Map<String, Object?> get value => {
    'id': id,
    'name': name.text.trim(),
    'address': address.text.trim().isEmpty ? null : address.text.trim(),
    'phone': phone.text.trim().isEmpty ? null : phone.text.trim(),
    'kind': kind,
  };

  void dispose() {
    name.dispose();
    address.dispose();
    phone.dispose();
  }
}

/// Project Management › Dashboard (Jose, 2026-11-17): how many items and
/// jobs are waiting for parts, the parts three days late (red, like a lead),
/// and the reminders, each movable or clearable.
class _PartsDashboard extends StatefulWidget {
  const _PartsDashboard({
    required this.api,
    required this.formats,
    required this.canEdit,
  });

  final ApiClient api;
  final DisplayFormats formats;
  final bool canEdit;

  @override
  State<_PartsDashboard> createState() => _PartsDashboardState();
}

class _PartsDashboardState extends State<_PartsDashboard> {
  Map<String, dynamic>? _data;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/project-board/dashboard');
    if (!mounted) return;
    setState(() {
      if (r.ok && r.data is Map) {
        _data = Map<String, dynamic>.from(r.data as Map);
        _error = null;
      } else {
        _error = r.reason;
      }
    });
  }

  List<Map<String, dynamic>> _list(String key) => [
    for (final m in (_data?[key] as List?) ?? const [])
      if (m is Map) Map<String, dynamic>.from(m),
  ];

  String _when(Object? iso) {
    final at = DateTime.tryParse('${iso ?? ''}')?.toLocal();
    if (at == null) return '';
    return '${widget.formats.formatDate(at)} ${TimeOfDay.fromDateTime(at).format(context)}';
  }

  /// Moves a reminder to a new time, or clears it with null.
  Future<void> _remind(Map<String, dynamic> part, String? at) async {
    final r = await widget.api.patch(
      '/project-board/parts/${part['id']}/reminder',
      {'remind_at': at},
    );
    if (!mounted) return;
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.reason)));
      return;
    }
    _load();
  }

  Future<void> _reschedule(Map<String, dynamic> part) async {
    final at = await showSidePanel<String>(
      context,
      builder: (_) => _ReminderPanel(
        item: '${part['item'] ?? ''}',
        initial: part['remind_at'] as String?,
        formats: widget.formats,
      ),
    );
    if (at != null) await _remind(part, at);
  }

  Widget _tile(String key, String label, Object? n, Tone tone) {
    final theme = Theme.of(context);
    final c = ToneColours.of(context, tone);
    return Container(
      key: ValueKey('project-board-dashboard-$key'),
      width: 200,
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: c.fill,
        borderRadius: BorderRadius.circular(EzBiziTheme.controlRadius),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            '${n ?? 0}',
            style: theme.textTheme.headlineSmall?.copyWith(
              color: c.ink,
              fontWeight: FontWeight.w700,
            ),
          ),
          Text(label, style: theme.textTheme.bodySmall?.copyWith(color: c.ink)),
        ],
      ),
    );
  }

  Widget _part(Map<String, dynamic> p, {Widget? trailing, String? when}) {
    final supplier = (p['supplier'] as Map?)?['name'];
    return ListTile(
      key: ValueKey('project-board-dashboard-part-${p['id']}'),
      contentPadding: EdgeInsets.zero,
      dense: true,
      title: Text('${p['item'] ?? ''}'),
      subtitle: Text(
        [
          p['job_number'],
          p['customer'],
          supplier,
          when,
          p['remind_note'],
        ].where((s) => s != null && '$s'.isNotEmpty).join(' · '),
      ),
      trailing: trailing,
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    if (_data == null) {
      return _error == null
          ? const Padding(
              padding: EdgeInsets.all(32),
              child: Center(child: CircularProgressIndicator()),
            )
          : ErrorNote(_error!);
    }
    final late = _list('late');
    final reminders = _list('reminders');
    final due = reminders.where((r) => r['due'] == true).length;

    return Column(
      key: const Key('project-board-dashboard'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Wrap(
          spacing: 12,
          runSpacing: 12,
          children: [
            _tile(
              'items',
              'Items waiting for parts',
              _data!['waiting_items'],
              Tone.caution,
            ),
            _tile(
              'jobs',
              'Jobs waiting for parts',
              _data!['waiting_jobs'],
              Tone.caution,
            ),
            _tile(
              'late',
              'Parts 3+ days late',
              late.length,
              late.isEmpty ? Tone.ok : Tone.bad,
            ),
            _tile(
              'due',
              'Reminders due',
              due,
              due == 0 ? Tone.ok : Tone.caution,
            ),
          ],
        ),
        const SizedBox(height: 20),
        Text('Late parts', style: theme.textTheme.titleMedium),
        if (late.isEmpty)
          const Padding(
            padding: EdgeInsets.symmetric(vertical: 8),
            child: Text('Nothing is late.'),
          )
        else
          for (final p in late)
            _part(
              p,
              when: 'ordered ${_when(p['ordered_at'])}',
              trailing: const StatusPill('Late', tone: Tone.bad),
            ),
        const SizedBox(height: 20),
        Text('Reminders', style: theme.textTheme.titleMedium),
        if (reminders.isEmpty)
          const Padding(
            padding: EdgeInsets.symmetric(vertical: 8),
            child: Text(
              'No reminders. Set one on a part from its Part Status.',
            ),
          )
        else
          for (final p in reminders)
            _part(
              p,
              when: _when(p['remind_at']),
              trailing: Wrap(
                spacing: 4,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  if (p['due'] == true)
                    const StatusPill('Due', tone: Tone.caution),
                  if (widget.canEdit) ...[
                    TextButton(
                      key: ValueKey('project-board-remind-move-${p['id']}'),
                      onPressed: () => _reschedule(p),
                      child: const Text('Reschedule'),
                    ),
                    IconButton(
                      key: ValueKey('project-board-remind-clear-${p['id']}'),
                      tooltip: 'Clear',
                      icon: const Icon(Icons.close, size: 18),
                      onPressed: () => _remind(p, null),
                    ),
                  ],
                ],
              ),
            ),
      ],
    );
  }
}

/// A reminder's day and time; pops the ISO time, or null.
class _ReminderPanel extends StatefulWidget {
  const _ReminderPanel({
    required this.item,
    required this.formats,
    this.initial,
  });

  final String item;
  final String? initial;
  final DisplayFormats formats;

  @override
  State<_ReminderPanel> createState() => _ReminderPanelState();
}

class _ReminderPanelState extends State<_ReminderPanel> {
  late final _at = TextEditingController(
    text: () {
      final at = DateTime.tryParse(widget.initial ?? '')?.toLocal();
      return at == null
          ? ''
          : at.toIso8601String().substring(0, 16).replaceFirst('T', ' ');
    }(),
  );

  @override
  void dispose() {
    _at.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => SidePanel(
    title: 'Remind me',
    subtitle: widget.item,
    actions: [
      TextButton(
        onPressed: () => Navigator.of(context).pop(),
        child: const Text('Cancel'),
      ),
      FilledButton(
        key: const Key('project-board-remind-save'),
        onPressed: () {
          final at = DateTime.tryParse(_at.text.trim().replaceFirst(' ', 'T'));
          Navigator.of(context).pop(at?.toUtc().toIso8601String());
        },
        child: const Text('Save'),
      ),
    ],
    child: CalendarDayField(
      controller: _at,
      label: 'When',
      formats: widget.formats,
      withTime: true,
    ),
  );
}

/// Project Management › Inbox (Jose, 2026-11-17: "Inbox separated like a
/// Mini Leads inside Project Management that only shows these messages per
/// client"): one thread per board job, the client's answers included, and a
/// reply from the job's branch line.
///
/// Laid out as Leads › conversation (Jose, 2026-11-18: "This needs to be
/// improved"): the list and the thread scroll on their own, the thread opens
/// on its newest text with the composer pinned under it, a header names the
/// client and the job, and each bubble says who sent it and when.
class _ProjectInbox extends StatefulWidget {
  const _ProjectInbox({
    required this.api,
    required this.session,
    required this.canReply,
  });

  final ApiClient api;
  final Session session;
  final bool canReply;

  @override
  State<_ProjectInbox> createState() => _ProjectInboxState();
}

/// All first, the one it opens on (Shoval, 2026-11-18); Waiting is a client
/// who spoke last with nobody answering yet.
const _inboxFilters = [
  ('all', 'All', Icons.inbox_outlined),
  ('waiting', 'Waiting', Icons.mark_chat_unread_outlined),
  ('replied', 'Replied', Icons.reply),
];

class _ProjectInboxState extends State<_ProjectInbox> {
  List<Map<String, dynamic>>? _threads;
  List<Map<String, dynamic>> _messages = const [];
  Map<String, dynamic>? _job;
  String? _open;
  String? _error;
  String _q = '';
  late String _filter = switch (widget
      .session
      .me
      ?.preferences['project_board.inbox_filter']) {
    final String saved when _inboxFilters.any((f) => f.$1 == saved) => saved,
    _ => 'all',
  };
  bool _sending = false;
  final _draft = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
  }

  // Only the newest search's answer lands, after typing pauses (audit 2026-11-27).
  int _loadSeq = 0;
  Timer? _searchPause;
  String? _listError;

  @override
  void dispose() {
    _searchPause?.cancel();
    _draft.dispose();
    super.dispose();
  }

  List<Map<String, dynamic>> _maps(Object? raw) => [
    for (final m in raw is List ? raw : const [])
      if (m is Map) Map<String, dynamic>.from(m),
  ];

  Future<void> _load() async {
    final seq = ++_loadSeq;
    final r = await widget.api.get(
      '/project-board/inbox',
      _q.isEmpty ? null : {'q': _q},
    );
    if (!mounted || seq != _loadSeq) return;
    setState(() {
      // A failure says so, never an empty inbox.
      if (r.ok) _threads = _maps(r.data);
      _threads ??= const [];
      _listError = r.ok ? null : r.reason;
    });
  }

  bool _shows(Map<String, dynamic> t, String filter) => switch (filter) {
    'waiting' => t['waiting'] == true,
    // We answered something the client said, not only our own texts.
    'replied' => t['client_spoke'] == true && t['waiting'] != true,
    _ => true,
  };

  Future<void> _openThread(String jobId) async {
    setState(() {
      _open = jobId;
      _messages = const [];
      _job = null;
      _error = null;
    });
    final r = await widget.api.get('/project-board/inbox/$jobId');
    if (!mounted || _open != jobId) return;
    setState(() {
      _messages = r.ok ? _maps(r.data) : const [];
      final job = r.ok ? r.body['job'] : null;
      _job = job is Map ? Map<String, dynamic>.from(job) : null;
      if (!r.ok) _error = r.reason;
    });
  }

  Future<void> _reply() async {
    final body = _draft.text.trim();
    final job = _open;
    if (body.isEmpty || job == null || _sending) return;
    setState(() {
      _sending = true;
      _error = null;
    });
    final r = await widget.api.post('/project-board/inbox/$job', {
      'body': body,
    });
    if (!mounted) return;
    setState(() {
      _sending = false;
      if (r.ok && r.data is Map) {
        // Only into its own thread, if another was opened meanwhile.
        if (_open == job) {
          _messages = [..._messages, Map<String, dynamic>.from(r.data as Map)];
        }
        _draft.clear();
      } else {
        _error = r.reason;
      }
    });
    if (r.ok) _load();
  }

  String _time(Object? iso) =>
      messageWhen(iso as String?, clock: widget.session.me?.display.formatTime);

  Widget _list(ThemeData theme) {
    final all = _threads ?? const [];
    final threads = [
      for (final t in all)
        if (_shows(t, _filter)) t,
    ];
    final muted = theme.textTheme.bodySmall?.copyWith(
      color: theme.colorScheme.onSurfaceVariant,
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12),
          child: ListSearch(
            key: const Key('project-inbox-search'),
            hint: 'Client, job number or words',
            width: double.infinity,
            onChanged: (v) {
              _q = v.trim();
              _searchPause?.cancel();
              _searchPause = Timer(const Duration(milliseconds: 300), _load);
            },
          ),
        ),
        if (_listError != null)
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 8, 12, 0),
            child: Row(
              children: [
                Expanded(child: ErrorNote(_listError!)),
                TextButton(
                  key: const Key('project-inbox-retry'),
                  onPressed: _load,
                  child: const Text('Retry'),
                ),
              ],
            ),
          ),
        const SizedBox(height: 8),
        // Compact chips that wrap inside the list's width, never clipped
        // (Jose, 2026-11-24: "this is also overflowing").
        Padding(
          key: const Key('project-inbox-filters'),
          padding: const EdgeInsets.symmetric(horizontal: 12),
          child: Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              for (final (key, label, icon) in _inboxFilters) ...[
                FilterChip(
                  key: ValueKey('project-inbox-filter-$key'),
                  avatar: Icon(
                    icon,
                    size: 16,
                    color: theme.colorScheme.primary,
                  ),
                  label: Text(
                    '$label · ${all.where((t) => _shows(t, key)).length}',
                  ),
                  showCheckmark: false,
                  visualDensity: VisualDensity.compact,
                  selected: _filter == key,
                  onSelected: (_) => _pickFilter(key),
                ),
              ],
            ],
          ),
        ),
        const SizedBox(height: 6),
        const Divider(height: 1),
        Expanded(
          child: threads.isEmpty
              ? Padding(
                  padding: const EdgeInsets.all(16),
                  child: Text(
                    _filter == 'waiting'
                        ? 'Nobody is waiting for an answer.'
                        : 'No texts with the clients on the board here. '
                              'Their answers to the scheduling texts show up '
                              'here.',
                    style: muted,
                  ),
                )
              : ListView.separated(
                  key: const Key('project-inbox-list'),
                  itemCount: threads.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (context, i) => _row(theme, threads[i], muted),
                ),
        ),
      ],
    );
  }

  /// The filter, kept for this person (Shoval, 2026-11-18: opens on All).
  void _pickFilter(String key) {
    setState(() => _filter = key);
    widget.session.setPreference('project_board.inbox_filter', key);
  }

  /// A row as a lead's in Leads: the dot, the client's avatar, the name with
  /// the time at the right, the last text, then what it is waiting on and the
  /// job (Shoval, 2026-11-18: "resemble leads more").
  Widget _row(ThemeData theme, Map<String, dynamic> t, TextStyle? muted) {
    final selected = _open == t['job_id'];
    final waiting = t['waiting'] == true;
    final replied = t['client_spoke'] == true && !waiting;
    final number = '${t['job_number'] ?? ''}';
    final ours = t['last_direction'] == 'outbound';
    final name = '${t['customer'] ?? 'Client'}';
    return InkWell(
      key: ValueKey('project-inbox-thread-${t['job_id']}'),
      onTap: () => _openThread('${t['job_id']}'),
      child: Container(
        color: selected ? theme.colorScheme.primaryContainer : null,
        padding: const EdgeInsets.fromLTRB(12, 6, 10, 6),
        child: Row(
          children: [
            SizedBox(
              width: 8,
              height: 8,
              child: waiting
                  ? DecoratedBox(
                      key: ValueKey('project-inbox-waiting-${t['job_id']}'),
                      decoration: BoxDecoration(
                        color: theme.colorScheme.primary,
                        shape: BoxShape.circle,
                      ),
                    )
                  : null,
            ),
            const SizedBox(width: 10),
            LeadAvatar(name: name),
            const SizedBox(width: 8),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          name,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: theme.textTheme.titleSmall?.copyWith(
                            fontWeight: waiting ? FontWeight.w700 : null,
                          ),
                        ),
                      ),
                      const SizedBox(width: 6),
                      SizedBox(
                        width: 62,
                        child: Text(
                          // As Leads: 62 px fits the age only.
                          leadWhen(t['last_at'] as String?),
                          textAlign: TextAlign.end,
                          maxLines: 1,
                          style: theme.textTheme.labelSmall?.copyWith(
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                        ),
                      ),
                    ],
                  ),
                  Text(
                    '${ours ? 'Us: ' : ''}${t['last_body'] ?? ''}',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: muted?.copyWith(
                      color: waiting ? theme.colorScheme.onSurface : null,
                      fontWeight: waiting ? FontWeight.w700 : null,
                    ),
                  ),
                  const SizedBox(height: 3),
                  Row(
                    children: [
                      // The client replied STOP (Jose, 2026-11-24).
                      if (t['opted_out'] == true) ...[
                        StatusPill(
                          'Opted out',
                          key: ValueKey('project-inbox-optout-${t['job_id']}'),
                          tone: Tone.bad,
                          dense: true,
                        ),
                        const SizedBox(width: 6),
                      ] else if (waiting || replied) ...[
                        StatusPill(
                          waiting ? 'Awaiting reply' : 'Replied',
                          key: ValueKey('project-inbox-state-${t['job_id']}'),
                          tone: waiting ? Tone.caution : Tone.ok,
                          dense: true,
                        ),
                        const SizedBox(width: 6),
                      ],
                      if (number.isNotEmpty)
                        Flexible(
                          child: Text(
                            number,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.labelSmall?.copyWith(
                              color: theme.colorScheme.onSurfaceVariant,
                            ),
                          ),
                        ),
                    ],
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// The client, the job and where it stands, with Open job and Call.
  Widget _header(ThemeData theme, {VoidCallback? back}) {
    final job = _job;
    final listed = (_threads ?? const []).firstWhere(
      (t) => t['job_id'] == _open,
      orElse: () => const {},
    );
    final name = '${job?['customer'] ?? listed['customer'] ?? 'Client'}';
    final number = '${job?['number'] ?? listed['job_number'] ?? ''}';
    final phone = '${job?['phone'] ?? listed['phone'] ?? ''}';
    final stage = _tabs
        .where((t) => t.$1 == job?['stage'])
        .map((t) => t.$2)
        .firstOrNull;
    final canCall =
        phone.isNotEmpty &&
        (widget.session.me?.can('phone.phone.view') ?? false);
    final muted = theme.textTheme.bodySmall?.copyWith(
      color: theme.colorScheme.onSurfaceVariant,
    );
    return Padding(
      key: const Key('project-inbox-header'),
      padding: const EdgeInsets.fromLTRB(8, 4, 8, 8),
      child: Row(
        children: [
          if (back != null)
            IconButton(
              key: const Key('project-inbox-back'),
              tooltip: 'All clients',
              onPressed: back,
              icon: const Icon(Icons.arrow_back),
            ),
          LeadAvatar(name: name, radius: 16),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  name,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.titleMedium,
                ),
                Wrap(
                  crossAxisAlignment: WrapCrossAlignment.center,
                  spacing: 6,
                  children: [
                    if (number.isNotEmpty) Text(number, style: muted),
                    if (phone.isNotEmpty) ...[
                      Text(formatPhoneNumber(phone), style: muted),
                      InkWell(
                        key: const Key('project-inbox-copy-phone'),
                        onTap: () {
                          Clipboard.setData(ClipboardData(text: phone));
                          ScaffoldMessenger.maybeOf(context)?.showSnackBar(
                            const SnackBar(content: Text('Phone copied')),
                          );
                        },
                        child: Tooltip(
                          message: 'Copy the phone',
                          child: Icon(
                            Icons.copy,
                            size: 14,
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                        ),
                      ),
                    ],
                    if (stage != null)
                      StatusPill(stage, key: const Key('project-inbox-stage')),
                  ],
                ),
              ],
            ),
          ),
          if (canCall)
            IconButton(
              key: const Key('project-inbox-call'),
              tooltip: 'Call',
              onPressed: () => showSidePanel<void>(
                context,
                builder: (_) => SidePanel(
                  title: 'Call',
                  subtitle: phone,
                  scrollable: false,
                  child: CallTab(
                    api: widget.api,
                    session: widget.session,
                    initialNumber: phone,
                  ),
                ),
              ),
              icon: const Icon(Icons.call_outlined),
            ),
          OutlinedButton(
            key: const Key('project-inbox-open-job'),
            onPressed: _open == null
                ? null
                : () => showSidePanel<bool>(
                    context,
                    builder: (_) => JobDetailPanel(
                      api: widget.api,
                      session: widget.session,
                      id: _open!,
                    ),
                  ),
            child: const Text('Open job'),
          ),
        ],
      ),
    );
  }

  Widget _thread(ThemeData theme, {VoidCallback? back}) {
    // Newest at the bottom with day labels between, as Leads draws it.
    final items = <Object>[];
    String? day;
    for (final m in _messages) {
      final d = threadDay(m['at'] as String?);
      if (d != null && d != day) items.add(d);
      day = d ?? day;
      items.add(m);
    }
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _header(theme, back: back),
        const Divider(height: 1),
        Expanded(
          child: ListView.builder(
            key: const Key('project-inbox-messages'),
            reverse: true,
            padding: const EdgeInsets.all(14),
            itemCount: items.length,
            itemBuilder: (context, i) {
              final item = items[items.length - 1 - i];
              return item is String
                  ? _day(theme, item)
                  : _bubble(theme, item as Map<String, dynamic>);
            },
          ),
        ),
        if (widget.canReply) _composer(theme),
      ],
    );
  }

  Widget _day(ThemeData theme, String day) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 10),
    child: Row(
      children: [
        const Expanded(child: Divider()),
        Container(
          margin: const EdgeInsets.symmetric(horizontal: 10),
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 3),
          decoration: BoxDecoration(
            color: theme.colorScheme.surfaceContainerHighest,
            borderRadius: BorderRadius.circular(12),
          ),
          child: Text(day, style: theme.textTheme.labelSmall),
        ),
        const Expanded(child: Divider()),
      ],
    ),
  );

  /// Leads' colours: the client's on the surface with an outline, on the
  /// left; ours in primary; a rule's in the ok tone, named.
  Widget _bubble(ThemeData theme, Map<String, dynamic> m) {
    final mine = m['direction'] != 'inbound';
    final automatic = mine && m['automatic'] == true;
    final scheme = theme.colorScheme;
    final rule = ToneColours.of(context, Tone.ok);
    final fill = !mine
        ? scheme.surface
        : automatic
        ? rule.fill
        : scheme.primary;
    final ink = !mine
        ? scheme.onSurface
        : automatic
        ? rule.ink
        : scheme.onPrimary;
    final quiet = mine ? ink.withValues(alpha: 0.8) : scheme.onSurfaceVariant;
    final who = !mine
        ? '${_job?['customer'] ?? 'Client'}'
        : automatic
        ? (m['automation_name'] is String
              ? 'Automatic · ${m['automation_name']}'
              : 'Automatic')
        : (m['sent_by'] as String?) ?? 'EzBizi';
    return Align(
      key: ValueKey('project-inbox-message-${m['id']}'),
      alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 480),
        child: Container(
          margin: const EdgeInsets.only(bottom: 8),
          padding: const EdgeInsets.fromLTRB(11, 8, 11, 6),
          decoration: BoxDecoration(
            color: fill,
            border: mine ? null : Border.all(color: scheme.outlineVariant),
            borderRadius: BorderRadius.circular(12),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              SelectableText(
                '${m['body'] ?? ''}',
                style: theme.textTheme.bodyMedium?.copyWith(color: ink),
              ),
              const SizedBox(height: 4),
              Text(
                '$who · ${_time(m['at'])}',
                key: ValueKey('project-inbox-sender-${m['id']}'),
                style: theme.textTheme.labelSmall?.copyWith(color: quiet),
              ),
            ],
          ),
        ),
      ),
    );
  }

  /// Pinned under the thread; Enter adds a line, the button sends. Closed
  /// when the client replied STOP (Jose, 2026-11-24), until a START.
  Widget _composer(ThemeData theme) => switch (_job?['opted_out']) {
    final String stop => Container(
      key: const Key('project-inbox-closed'),
      decoration: BoxDecoration(
        border: Border(top: BorderSide(color: EzBiziTheme.edge(context))),
      ),
      padding: const EdgeInsets.all(12),
      child: Row(
        children: [
          Icon(Icons.block, size: 18, color: theme.colorScheme.error),
          const SizedBox(width: 8),
          Expanded(child: Text(stop, style: theme.textTheme.bodyMedium)),
        ],
      ),
    ),
    _ => _openComposer(theme),
  };

  Widget _openComposer(ThemeData theme) => Container(
    decoration: BoxDecoration(
      border: Border(top: BorderSide(color: EzBiziTheme.edge(context))),
    ),
    padding: const EdgeInsets.fromLTRB(12, 8, 8, 8),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (_error != null) ...[ErrorNote(_error!), const SizedBox(height: 6)],
        Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            Expanded(
              child: TextField(
                key: const Key('project-inbox-box'),
                controller: _draft,
                minLines: 1,
                maxLines: 5,
                enabled: !_sending,
                decoration: const InputDecoration(
                  hintText: 'Text the client from the branch line…',
                ),
              ),
            ),
            const SizedBox(width: 8),
            // Sending keeps the keyboard up (Bar 01a238ec).
            TextFieldTapRegion(
              child: IconButton.filled(
                key: const Key('project-inbox-send'),
                tooltip: _sending ? 'Sending…' : 'Send',
                onPressed: _sending ? null : _reply,
                icon: const Icon(Icons.send),
              ),
            ),
          ],
        ),
      ],
    ),
  );

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    if (_threads == null) {
      return const Padding(
        padding: EdgeInsets.all(32),
        child: Center(child: CircularProgressIndicator()),
      );
    }
    return LayoutBuilder(
      key: const Key('project-inbox'),
      builder: (context, box) {
        if (box.maxWidth < 860) {
          return _open == null
              ? _list(theme)
              : _thread(theme, back: () => setState(() => _open = null));
        }
        return Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            SizedBox(width: 360, child: _list(theme)),
            const SizedBox(width: 12),
            const VerticalDivider(width: 1),
            Expanded(
              child: _open == null
                  ? const Center(
                      child: Text('Choose a client to read the texts.'),
                    )
                  : _thread(theme),
            ),
          ],
        );
      },
    );
  }
}

/// Typed money to cents: "1,300", "$1,300.50" and " 12 " read; empty is
/// null; anything else is [badMoney], never a silent null that clears the
/// saved amount (audit 2026-11-27).
const badMoney = -1;
int? moneyMinor(String text) {
  final t = text.trim().replaceAll(RegExp(r'[\$,\s]'), '');
  if (t.isEmpty) return null;
  final d = double.tryParse(t);
  return d == null || d < 0 ? badMoney : (d * 100).round();
}
