import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/role_label.dart';
import '../../core/deep_links.dart';
import '../../core/session.dart';
import '../../widgets/error_note.dart';
import '../../widgets/list_search.dart';
import '../../widgets/search_picker.dart';
import '../../widgets/user_avatar.dart';

/// HR › People › Org chart (design 219 option A, Jose 2026-12-01): who
/// reports to whom as a top-down tree, the way BambooHR draws it. It reads
/// the same `hr/ownership` data Company › Ownership did, and replaces it.
///
/// Photo cards carry a branch-coloured stripe and "N direct · M in team";
/// that line collapses or expands the team. Zoom, and Fit to see everyone.
/// Search highlights the people it matches and fades the rest. A card opens
/// the person's Vitals at the side. "Who owns what" is a panel of its own.
/// A phone drills down a level at a time.
class OrgChartTab extends StatefulWidget {
  const OrgChartTab({super.key, required this.api, required this.session});

  final ApiClient api;
  final Session session;

  /// The chart itself, for a tour step.
  static const chartKey = ValueKey('tour-hr-org-chart');

  @override
  State<OrgChartTab> createState() => _OrgChartTabState();
}

typedef _P = Map<String, dynamic>;

const _fit = 0.75;

class _OrgChartTabState extends State<OrgChartTab> {
  List<_P> _people = const [];
  List<_P> _owners = const [];
  List<String> _steps = const [];
  String? _error;
  bool _loading = true;
  bool _busy = false;
  String _query = '';
  String _place = '';
  String? _selected;
  bool _owning = false;
  final Set<String> _collapsed = {};
  final _zoom = TransformationController(
    Matrix4.diagonal3Values(_fit, _fit, 1),
  );
  String? _drill;

  bool get _canEdit => widget.session.me?.can('hr.edit') ?? false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _zoom.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/hr/ownership');
    if (!mounted) return;
    setState(() {
      _loading = false;
      _busy = false;
      if (!r.ok || r.data is! Map) {
        _error = r.message;
        return;
      }
      _error = null;
      final d = r.data as Map;
      _people = [
        for (final p in (d['people'] as List? ?? const []))
          Map<String, dynamic>.from(p as Map),
      ];
      _owners = [
        for (final o in (d['owners'] as List? ?? const []))
          Map<String, dynamic>.from(o as Map),
      ];
      _steps = [for (final k in (d['steps'] as List? ?? const [])) '$k'];
    });
  }

  List<_P> _reportsOf(String? id) => [
    for (final p in _people)
      if (p['reports_to_user_id'] == id) p,
  ];

  /// "Company · Branch" for their first place, or the company alone.
  String _place_(_P p) {
    for (final a in (p['assigned'] as List? ?? const [])) {
      if (a is! Map) continue;
      final company = a['company'] as String?;
      final branch = a['branch'] as String?;
      if (branch != null) {
        return company == null ? branch : '$company · $branch';
      }
      if (company != null) return company;
    }
    return '';
  }

  String _branch(_P p) =>
      [
        for (final a in (p['assigned'] as List? ?? const []))
          if (a is Map && a['branch'] != null) '${a['branch']}',
      ].firstOrNull ??
      '';

  String _role(_P p) => roleLabel(p['role']) ?? 'No role';

  bool _hit(_P p) =>
      _query.isNotEmpty &&
      '${p['name']} ${_role(p)}'.toLowerCase().contains(_query.toLowerCase());

  int _teamSize(String id) {
    var n = 0;
    for (final r in _reportsOf(id)) {
      n += 1 + _teamSize('${r['id']}');
    }
    return n;
  }

  /// A colour per branch, from the theme, in the order branches appear.
  Color _branchColour(BuildContext context, String branch) {
    final s = Theme.of(context).colorScheme;
    final palette = [s.primary, s.tertiary, s.secondary, s.error];
    final branches = {
      for (final p in _people)
        if (_branch(p).isNotEmpty) _branch(p),
    }.toList()..sort();
    final i = branches.indexOf(branch);
    return i < 0 ? s.outline : palette[i % palette.length];
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_error != null) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: ErrorNote(_error!),
        ),
      );
    }
    if (_people.isEmpty) {
      return const Center(
        child: Padding(
          padding: EdgeInsets.all(24),
          child: Text(
            'Nobody here yet. People appear as they join, under the person '
            'they report to.',
            textAlign: TextAlign.center,
          ),
        ),
      );
    }
    if (MediaQuery.sizeOf(context).width < 600) return _phone(context);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _toolbar(context),
        const Divider(height: 1),
        Expanded(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Expanded(child: _tree(context)),
              if (_selected != null || _owning)
                SizedBox(
                  width: 340,
                  child: Material(
                    elevation: 2,
                    color: Theme.of(context).colorScheme.surfaceContainerLow,
                    child: _owning ? _ownersPanel(context) : _vitals(context),
                  ),
                ),
            ],
          ),
        ),
      ],
    );
  }

  Widget _toolbar(BuildContext context) {
    final places = {
      for (final p in _people)
        if (_place_(p).isNotEmpty) _place_(p),
    }.toList()..sort();
    return Padding(
      padding: const EdgeInsets.fromLTRB(20, 14, 20, 14),
      child: Wrap(
        spacing: 12,
        runSpacing: 10,
        crossAxisAlignment: WrapCrossAlignment.center,
        children: [
          SizedBox(
            width: 320,
            child: ListSearch(
              key: const ValueKey('org-search'),
              hint: 'Jump to a person or role',
              onChanged: (v) => setState(() => _query = v.trim()),
            ),
          ),
          if (places.length > 1)
            SizedBox(
              width: 320,
              child: SearchPickerField<String>(
                key: const ValueKey('org-place'),
                value: _place,
                label: 'Company · Branch',
                isDense: true,
                border: const OutlineInputBorder(),
                options: [
                  const SearchOption(
                    value: '',
                    label: 'Every company and branch',
                  ),
                  for (final p in places) SearchOption(value: p, label: p),
                ],
                onChanged: (v) => setState(() => _place = v ?? ''),
              ),
            ),
          IconButton.outlined(
            tooltip: 'Zoom out',
            onPressed: () => _scale(0.85),
            icon: const Icon(Icons.zoom_out),
          ),
          OutlinedButton.icon(
            key: const ValueKey('org-fit'),
            style: OutlinedButton.styleFrom(minimumSize: const Size(0, 44)),
            onPressed: () => setState(
              () => _zoom.value = Matrix4.diagonal3Values(_fit, _fit, 1),
            ),
            icon: const Icon(Icons.fit_screen_outlined),
            label: const Text('Fit'),
          ),
          IconButton.outlined(
            tooltip: 'Zoom in',
            onPressed: () => _scale(1.15),
            icon: const Icon(Icons.zoom_in),
          ),
          FilledButton.tonalIcon(
            key: const ValueKey('tour-hr-org-owners'),
            style: FilledButton.styleFrom(minimumSize: const Size(0, 44)),
            onPressed: () => setState(() => _owning = !_owning),
            icon: const Icon(Icons.route_outlined),
            label: const Text('Who owns what'),
          ),
        ],
      ),
    );
  }

  void _scale(double by) => setState(
    () => _zoom.value = _zoom.value.clone()..scaleByDouble(by, by, 1, 1),
  );

  Widget _tree(BuildContext context) {
    final roots = _reportsOf(null);
    return InteractiveViewer(
      key: OrgChartTab.chartKey,
      transformationController: _zoom,
      constrained: false,
      minScale: 0.3,
      maxScale: 2,
      boundaryMargin: const EdgeInsets.all(400),
      child: Padding(
        padding: const EdgeInsets.all(32),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            for (final r in roots)
              Padding(
                padding: const EdgeInsets.only(right: 32),
                child: _branchOf(context, r),
              ),
          ],
        ),
      ),
    );
  }

  /// The person, a stem, then their reports side by side, each hung from a
  /// shared bar.
  Widget _branchOf(BuildContext context, _P p) {
    final id = '${p['id']}';
    final kids = _collapsed.contains(id) ? const <_P>[] : _reportsOf(id);
    final line = Theme.of(context).colorScheme.outline;
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        _card(context, p),
        if (kids.isNotEmpty) ...[
          Container(width: 2, height: 22, color: line),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              for (final (i, k) in kids.indexed)
                CustomPaint(
                  painter: _Hang(
                    first: i == 0,
                    last: i == kids.length - 1,
                    colour: line,
                  ),
                  child: Padding(
                    padding: const EdgeInsets.fromLTRB(12, 22, 12, 0),
                    child: _branchOf(context, k),
                  ),
                ),
            ],
          ),
        ],
      ],
    );
  }

  Widget _card(BuildContext context, _P p, {double width = 236}) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final id = '${p['id']}';
    final reports = _reportsOf(id).length;
    final hit = _hit(p);
    final selected = _selected == id;
    final faded =
        (_place.isNotEmpty && _place_(p) != _place) ||
        (_query.isNotEmpty && !hit);
    final branch = _branch(p);
    return Opacity(
      opacity: faded ? 0.35 : 1,
      child: SizedBox(
        width: width,
        child: Card(
          key: ValueKey('org-$id'),
          margin: EdgeInsets.zero,
          elevation: selected || hit ? 4 : 1,
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(14),
            side: BorderSide(
              color: hit || selected ? scheme.primary : scheme.outlineVariant,
              width: hit || selected ? 2.5 : 1,
            ),
          ),
          clipBehavior: Clip.antiAlias,
          child: InkWell(
            onTap: () => setState(() {
              _selected = id;
              _owning = false;
            }),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Container(height: 5, color: _branchColour(context, branch)),
                Padding(
                  padding: const EdgeInsets.fromLTRB(12, 12, 8, 10),
                  child: Row(
                    children: [
                      UserAvatar(
                        api: widget.api,
                        userId: id,
                        name: '${p['name']}',
                        radius: 24,
                        hasAvatar: p['has_avatar'] == true,
                        version: '${p['avatar_version'] ?? ''}',
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${p['name']}',
                              style: theme.textTheme.titleSmall?.copyWith(
                                fontWeight: FontWeight.w800,
                              ),
                              overflow: TextOverflow.ellipsis,
                            ),
                            Text(
                              _role(p),
                              style: theme.textTheme.bodySmall,
                              overflow: TextOverflow.ellipsis,
                            ),
                            if (branch.isNotEmpty)
                              Text(
                                branch,
                                style: theme.textTheme.labelSmall?.copyWith(
                                  color: _branchColour(context, branch),
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
                if (reports > 0)
                  InkWell(
                    key: ValueKey('org-toggle-$id'),
                    onTap: () => setState(
                      () => _collapsed.contains(id)
                          ? _collapsed.remove(id)
                          : _collapsed.add(id),
                    ),
                    child: Container(
                      width: double.infinity,
                      padding: const EdgeInsets.symmetric(vertical: 6),
                      color: scheme.surfaceContainerHighest,
                      child: Row(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          Icon(
                            _collapsed.contains(id)
                                ? Icons.expand_more
                                : Icons.expand_less,
                            size: 18,
                          ),
                          const SizedBox(width: 4),
                          Flexible(
                            child: Text(
                              '$reports direct · ${_teamSize(id)} in team',
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.labelMedium,
                            ),
                          ),
                        ],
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

  Future<void> _setBoss(_P p, String? bossId) async {
    setState(() => _busy = true);
    final r = await widget.api.patch('/hr/people/${p['id']}', {
      'reports_to_user_id': bossId,
    });
    if (!mounted) return;
    if (!r.ok) {
      setState(() {
        _busy = false;
        _error = r.message;
      });
      return;
    }
    await _load();
  }

  /// Everyone under [id], so a person cannot be put under their own team.
  Set<String> _under(String id) => {
    for (final r in _reportsOf(id)) ...{'${r['id']}', ..._under('${r['id']}')},
  };

  Widget _vitals(BuildContext context) {
    final theme = Theme.of(context);
    final p = _people.where((x) => x['id'] == _selected).firstOrNull;
    if (p == null) return const SizedBox.shrink();
    final id = '${p['id']}';
    final team = _reportsOf(id);
    final blocked = {id, ..._under(id)};
    return ListView(
      key: const ValueKey('org-vitals'),
      padding: const EdgeInsets.all(20),
      children: [
        Row(
          children: [
            Text(
              'Vitals',
              style: theme.textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w800,
              ),
            ),
            const Spacer(),
            IconButton(
              tooltip: 'Close',
              onPressed: () => setState(() => _selected = null),
              icon: const Icon(Icons.close),
            ),
          ],
        ),
        Center(
          child: UserAvatar(
            api: widget.api,
            userId: id,
            name: '${p['name']}',
            radius: 40,
            hasAvatar: p['has_avatar'] == true,
            version: '${p['avatar_version'] ?? ''}',
          ),
        ),
        const SizedBox(height: 10),
        Center(
          child: Text(
            '${p['name']}',
            style: theme.textTheme.titleLarge?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
        ),
        Center(child: Text(_role(p))),
        if (_place_(p).isNotEmpty) Center(child: Text(_place_(p))),
        const SizedBox(height: 16),
        Text('Reports to', style: theme.textTheme.labelSmall),
        const SizedBox(height: 4),
        if (_canEdit)
          SearchPickerField<String>(
            key: const ValueKey('org-boss'),
            value: '${p['reports_to_user_id'] ?? ''}',
            label: 'Reports to',
            border: const OutlineInputBorder(),
            options: [
              const SearchOption(value: '', label: 'Nobody (top of the chart)'),
              for (final o in _people)
                if (!blocked.contains('${o['id']}'))
                  SearchOption(value: '${o['id']}', label: '${o['name']}'),
            ],
            onChanged: _busy
                ? null
                : (v) => _setBoss(p, (v ?? '').isEmpty ? null : v),
          )
        else
          Text(
            '${_people.where((o) => o['id'] == p['reports_to_user_id']).firstOrNull?['name'] ?? 'Nobody'}',
          ),
        const SizedBox(height: 12),
        Text(
          team.isEmpty
              ? 'No direct reports'
              : '${team.length} direct · ${_teamSize(id)} in team',
          style: theme.textTheme.bodyMedium,
        ),
        const SizedBox(height: 16),
        FilledButton.icon(
          key: const ValueKey('org-open-record'),
          style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
          onPressed: () =>
              DeepLinks.open(DeepLink(module: 'hr', type: 'person', id: id)),
          icon: const Icon(Icons.badge_outlined),
          label: const Text('Open their record'),
        ),
      ],
    );
  }

  static String _step(String key) => switch (key) {
    'lead' => 'New leads',
    'booking' => 'Booking',
    'job' => 'Jobs',
    'payment' => 'Payment',
    'review' => 'Reviews',
    _ => key,
  };

  Future<void> _setOwner(_P o, String? userId) async {
    setState(() => _busy = true);
    final r = await widget.api.put('/hr/ownership', {
      'kind': o['kind'],
      'key': o['key'],
      'user_id': userId,
    });
    if (!mounted) return;
    if (!r.ok) {
      setState(() {
        _busy = false;
        _error = r.message;
      });
      return;
    }
    await _load();
  }

  Widget _ownersPanel(BuildContext context) {
    final theme = Theme.of(context);
    return ListView(
      key: const ValueKey('org-owners'),
      padding: const EdgeInsets.all(20),
      children: [
        Row(
          children: [
            Text(
              'Who owns what',
              style: theme.textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w800,
              ),
            ),
            const Spacer(),
            IconButton(
              tooltip: 'Close',
              onPressed: () => setState(() => _owning = false),
              icon: const Icon(Icons.close),
            ),
          ],
        ),
        Text(
          'The one person answerable for each step of the work and each area.',
          style: theme.textTheme.bodySmall,
        ),
        const SizedBox(height: 12),
        // Every step of the work, owned or not, then the areas.
        for (final o in [
          for (final step in _steps)
            _owners.firstWhere(
              (x) =>
                  x['kind'] == 'process' &&
                  x['key'] == step &&
                  x['scope_type'] == null,
              orElse: () => {'kind': 'process', 'key': step},
            ),
          for (final x in _owners)
            if (x['kind'] == 'area') x,
        ])
          Card(
            margin: const EdgeInsets.only(bottom: 8),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(12, 10, 12, 12),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      Icon(
                        o['kind'] == 'process'
                            ? Icons.route_outlined
                            : Icons.category_outlined,
                        color: theme.colorScheme.primary,
                      ),
                      const SizedBox(width: 8),
                      Text(
                        _step('${o['key']}'),
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  if (_canEdit)
                    SearchPickerField<String>(
                      value: '${(o['user'] as Map?)?['id'] ?? ''}',
                      label: 'Owner',
                      isDense: true,
                      border: const OutlineInputBorder(),
                      options: [
                        const SearchOption(value: '', label: 'Nobody yet'),
                        for (final p in _people)
                          SearchOption(
                            value: '${p['id']}',
                            label: '${p['name']}',
                          ),
                      ],
                      onChanged: _busy
                          ? null
                          : (v) => _setOwner(o, (v ?? '').isEmpty ? null : v),
                    )
                  else
                    Text('${(o['user'] as Map?)?['name'] ?? 'Nobody yet'}'),
                ],
              ),
            ),
          ),
      ],
    );
  }

  /// A phone: one level at a time, with a breadcrumb back up.
  Widget _phone(BuildContext context) {
    final theme = Theme.of(context);
    final here = _people.where((p) => p['id'] == _drill).firstOrNull;
    final list = here == null ? _reportsOf(null) : _reportsOf(_drill);
    final trail = <_P>[];
    var at = here;
    while (at != null) {
      trail.insert(0, at);
      final boss = at['reports_to_user_id'];
      at = _people.where((p) => p['id'] == boss).firstOrNull;
    }
    final matches = _query.isEmpty
        ? const <_P>[]
        : [
            for (final p in _people)
              if (_hit(p)) p,
          ];
    return ListView(
      key: OrgChartTab.chartKey,
      padding: const EdgeInsets.all(14),
      children: [
        ListSearch(
          hint: 'Jump to a person or role',
          onChanged: (v) => setState(() => _query = v.trim()),
        ),
        const SizedBox(height: 10),
        if (_query.isNotEmpty) ...[
          for (final p in matches)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: InkWell(
                onTap: () => setState(() {
                  _drill = p['reports_to_user_id'] as String?;
                  _query = '';
                }),
                child: _card(context, p, width: double.infinity),
              ),
            ),
          if (matches.isEmpty) const Text('Nobody matches.'),
        ] else ...[
          Wrap(
            spacing: 4,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              ActionChip(
                label: const Text('Top'),
                onPressed: () => setState(() => _drill = null),
              ),
              for (final t in trail) ...[
                const Icon(Icons.chevron_right, size: 18),
                ActionChip(
                  label: Text('${t['name']}'.split(' ').first),
                  onPressed: () => setState(() => _drill = '${t['id']}'),
                ),
              ],
            ],
          ),
          if (here != null) ...[
            const SizedBox(height: 8),
            _card(context, here, width: double.infinity),
            Padding(
              padding: const EdgeInsets.fromLTRB(4, 14, 4, 6),
              child: Text(
                'Reports to ${'${here['name']}'.split(' ').first} · ${list.length}',
                style: theme.textTheme.titleSmall?.copyWith(
                  fontWeight: FontWeight.w800,
                ),
              ),
            ),
          ],
          for (final p in list)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: Stack(
                children: [
                  _card(context, p, width: double.infinity),
                  if (_reportsOf('${p['id']}').isNotEmpty)
                    Positioned(
                      right: 8,
                      top: 18,
                      child: IconButton.filledTonal(
                        key: ValueKey('org-drill-${p['id']}'),
                        tooltip: 'Open their team',
                        onPressed: () => setState(() => _drill = '${p['id']}'),
                        icon: const Icon(Icons.chevron_right),
                      ),
                    ),
                ],
              ),
            ),
        ],
      ],
    );
  }
}

/// The connector a child hangs from: half of the shared bar on each side
/// (none past the first and last), and a stem down to the card.
class _Hang extends CustomPainter {
  _Hang({required this.first, required this.last, required this.colour});

  final bool first;
  final bool last;
  final Color colour;

  @override
  void paint(Canvas canvas, Size size) {
    final paint = Paint()
      ..color = colour
      ..strokeWidth = 2;
    final mid = size.width / 2;
    if (!first) canvas.drawLine(const Offset(0, 1), Offset(mid, 1), paint);
    if (!last) canvas.drawLine(Offset(mid, 1), Offset(size.width, 1), paint);
    canvas.drawLine(Offset(mid, 0), Offset(mid, 22), paint);
  }

  @override
  bool shouldRepaint(_Hang old) =>
      old.first != first || old.last != last || old.colour != colour;
}
