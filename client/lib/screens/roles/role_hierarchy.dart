import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/theme.dart';
import '../../widgets/search_picker.dart';
import '../../widgets/user_avatar.dart';

/// Roles › Hierarchy (Jose, 2026-12-04, design C + list B): which role each
/// role answers to, the titles under each role, and who holds them. Every
/// active member reads it; roles.edit arranges it. Display only: it grants
/// and routes nothing.
class RoleHierarchy extends StatefulWidget {
  const RoleHierarchy({
    super.key,
    required this.api,
    required this.mayEdit,
    required this.onBack,
    this.meId,
    this.backLabel = 'Roles',
  });

  final ApiClient api;
  final bool mayEdit;
  final VoidCallback onBack;

  /// The viewer, so their own card says "You".
  final String? meId;
  final String backLabel;

  @override
  State<RoleHierarchy> createState() => _RoleHierarchyState();
}

// ponytail: "department" = the branch under the single-child trunk at the
// top; colour by branch index. A real department field if Jose names them.
const _palette = EzBiziTheme.hierarchyPalette;

/// Title nodes share the role graph under this prefix.
const _t = 't:';

class _RoleHierarchyState extends State<RoleHierarchy> {
  List<Map<String, dynamic>> _roles = const [];
  List<Map<String, dynamic>> _titles = const [];
  List<Map<String, dynamic>> _people = const [];
  Map<String, String?> _saved = {};
  Map<String, String?> _parent = {};
  final Set<String> _expanded = {};
  bool _loading = true;
  bool _chart = true;
  bool _editing = false;
  bool _saving = false;
  String? _error;

  final Map<String, GlobalKey> _cardKeys = {};
  final GlobalKey _stackKey = GlobalKey();

  @override
  void initState() {
    super.initState();
    _load();
  }

  List<Map<String, dynamic>> _list(Object? v) =>
      ((v as List?) ?? const []).whereType<Map<String, dynamic>>().toList();

  void _take(Map<String, dynamic> body) {
    _roles = _list(body['data']);
    _titles = _list(body['titles']);
    _people = _list(body['people']);
    _saved = {
      for (final r in _roles)
        r['id'] as String: r['reports_to_title'] != null
            ? '$_t${r['reports_to_title']}'
            : r['reports_to'] as String?,
      for (final t in _titles) '$_t${t['id']}': t['role_id'] as String,
    };
    _parent = Map.of(_saved);
  }

  Future<void> _load() async {
    final r = await widget.api.get('/roles/hierarchy');
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (!r.ok) {
        _error = r.reason;
        return;
      }
      _take(r.body);
    });
  }

  Map<String, String?> get _changes => {
    for (final e in _parent.entries)
      if (!e.key.startsWith(_t) && _saved[e.key] != e.value) e.key: e.value,
  };

  Future<void> _send(Future<ApiResponse> Function() call) async {
    if (_saving) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    final r = await call();
    if (!mounted) return;
    setState(() {
      _saving = false;
      if (!r.ok) {
        _error = r.reason;
        return;
      }
      _take(r.body);
      _editing = false;
    });
  }

  Future<void> _save() async {
    final changes = _changes;
    if (changes.isEmpty) return;
    await _send(
      () => widget.api.put('/roles/hierarchy', {
        'links': {
          for (final e in changes.entries)
            if (e.value == null || !e.value!.startsWith(_t)) e.key: e.value,
        },
        'title_links': {
          for (final e in changes.entries)
            if (e.value != null && e.value!.startsWith(_t))
              e.key: e.value!.substring(_t.length),
        },
      }),
    );
  }

  bool _isTitle(String id) => id.startsWith(_t);

  String _name(String id) {
    if (_isTitle(id)) {
      final tid = id.substring(_t.length);
      return _titles.firstWhere((t) => t['id'] == tid, orElse: () => {})['name']
              as String? ??
          '';
    }
    return _roles.firstWhere((r) => r['id'] == id, orElse: () => {})['name']
            as String? ??
        '';
  }

  String? _titleName(String? titleId) => titleId == null
      ? null
      : _titles.firstWhere((t) => t['id'] == titleId, orElse: () => {})['name']
            as String?;

  /// A role card lists everyone in the role; a title card, its holders.
  List<Map<String, dynamic>> _peopleOf(String id) => _isTitle(id)
      ? [
          for (final p in _people)
            if (p['title_id'] == id.substring(_t.length)) p,
        ]
      : [
          for (final p in _people)
            if (p['role_id'] == id) p,
        ];

  String _personLabel(Map<String, dynamic> p, {required bool onTitle}) {
    final title = onTitle ? null : _titleName(p['title_id'] as String?);
    return title == null ? p['name'] as String : '${p['name']} · $title';
  }

  /// True when [id] sits somewhere under [ancestor] (or is it).
  bool _under(String id, String ancestor) {
    final seen = <String>{};
    for (String? at = id; at != null && seen.add(at); at = _parent[at]) {
      if (at == ancestor) return true;
    }
    return false;
  }

  List<String> _children(String? id) {
    final kids = [
      for (final e in _parent.entries)
        if (e.value == id) e.key,
    ];
    // Titles first under their role, then roles; each by name.
    kids.sort(
      (a, b) => _isTitle(a) != _isTitle(b)
          ? (_isTitle(a) ? -1 : 1)
          : _name(a).compareTo(_name(b)),
    );
    return kids;
  }

  /// The top chain while each node has one child (Administrator → CEO →
  /// COO → GM); its colour is the neutral one.
  Set<String> get _trunk {
    final trunk = <String>{};
    var level = _children(null);
    while (level.length == 1 && trunk.add(level.first)) {
      level = _children(level.first);
    }
    return trunk;
  }

  Color _colour(String id, Set<String> trunk) {
    if (trunk.contains(id) || _parent[id] == null) return _palette.first;
    var at = id;
    final seen = <String>{};
    while (_parent[at] != null &&
        !trunk.contains(_parent[at]) &&
        _parent[_parent[at]] != null &&
        seen.add(at)) {
      at = _parent[at]!;
    }
    final siblings = _children(_parent[at]);
    final i = siblings.indexOf(at);
    return _palette[1 + (i < 0 ? 0 : i) % (_palette.length - 1)];
  }

  /// Rows of ranks, each row ordered so a node sits under its parent.
  List<List<String>> get _ranks {
    final rows = <List<String>>[];
    void walk(String? id, int depth) {
      for (final kid in _children(id)) {
        while (rows.length <= depth) {
          rows.add([]);
        }
        rows[depth].add(kid);
        walk(kid, depth + 1);
      }
    }

    walk(null, 0);
    return rows;
  }

  void _drop(String dragged, String? onto) {
    if (onto != null && _under(onto, dragged)) return;
    setState(() => _parent[dragged] = onto);
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());
    final theme = Theme.of(context);
    final dirty = _changes.isNotEmpty;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(24, 16, 24, 8),
          child: Wrap(
            spacing: 8,
            runSpacing: 8,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              TextButton.icon(
                key: const ValueKey('hierarchy-back'),
                onPressed: widget.onBack,
                icon: const Icon(Icons.arrow_back),
                label: Text(widget.backLabel),
              ),
              Text('Hierarchy', style: theme.textTheme.titleLarge),
              SegmentedButton<bool>(
                key: const ValueKey('hierarchy-mode'),
                segments: const [
                  ButtonSegment(value: true, label: Text('Chart')),
                  ButtonSegment(value: false, label: Text('List')),
                ],
                selected: {_chart},
                onSelectionChanged: (v) => setState(() => _chart = v.first),
              ),
              if (widget.mayEdit && _chart)
                OutlinedButton(
                  key: const ValueKey('hierarchy-edit'),
                  onPressed: () => setState(() => _editing = !_editing),
                  child: Text(_editing ? 'Done editing' : 'Edit chart'),
                ),
              if (widget.mayEdit && (dirty || !_chart))
                FilledButton(
                  key: const ValueKey('hierarchy-save'),
                  onPressed: dirty && !_saving ? _save : null,
                  child: Text(_saving ? 'Saving…' : 'Save'),
                ),
            ],
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 24),
          child: Text(
            _chart
                ? (_editing
                      ? 'Drag a role onto the role or title it reports to. '
                            'Drop it on the top bar to make it a top role.'
                      : 'Each row is one rank, so cards on the same row are '
                            'peers. Dashed cards are titles within a role.')
                : widget.mayEdit
                ? 'Pick who each role reports to, and add titles under a '
                      'role. The chart redraws itself from this list.'
                : 'Who each role reports to, and who holds it.',
            style: theme.textTheme.bodySmall,
          ),
        ),
        if (_error != null)
          Padding(
            padding: const EdgeInsets.fromLTRB(24, 8, 24, 0),
            child: Text(
              _error!,
              key: const ValueKey('hierarchy-error'),
              style: TextStyle(color: theme.colorScheme.error),
            ),
          ),
        const SizedBox(height: 12),
        Expanded(child: _chart ? _chartView(theme) : _listView(theme)),
      ],
    );
  }

  Widget _peopleList(String id, ThemeData theme, {int show = 5}) {
    final people = _peopleOf(id);
    if (people.isEmpty) return const SizedBox.shrink();
    final open = _expanded.contains(id);
    final shown = open ? people : people.take(show).toList();
    final small = theme.textTheme.bodySmall;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (final p in shown)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Row(
              children: [
                UserAvatar(
                  api: widget.api,
                  userId: p['id'] as String,
                  name: p['name'] as String,
                  radius: 9,
                  hasAvatar: p['has_avatar'] == true,
                  version: p['avatar_version'] as String? ?? '',
                ),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    _personLabel(p, onTitle: _isTitle(id)),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: p['id'] == widget.meId
                        ? small?.copyWith(fontWeight: FontWeight.w700)
                        : small,
                  ),
                ),
                if (p['id'] == widget.meId)
                  Text(
                    'You',
                    style: small?.copyWith(
                      color: theme.colorScheme.primary,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
              ],
            ),
          ),
        if (people.length > show)
          InkWell(
            key: ValueKey('hierarchy-more:$id'),
            onTap: () =>
                setState(() => open ? _expanded.remove(id) : _expanded.add(id)),
            child: Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(
                open ? 'Show fewer' : '+${people.length - show} more',
                style: small?.copyWith(color: theme.colorScheme.primary),
              ),
            ),
          ),
      ],
    );
  }

  Widget _card(String id, ThemeData theme, Set<String> trunk) {
    final key = _cardKeys.putIfAbsent(id, GlobalKey.new);
    final colour = _colour(id, trunk);
    final title = _isTitle(id);
    final mine = _peopleOf(id).any((p) => p['id'] == widget.meId);
    final edge = mine ? theme.colorScheme.primary : theme.dividerColor;
    Widget box({Key? key, bool people = true}) {
      final content = Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            _name(id),
            key: people ? ValueKey('hierarchy-card:$id') : null,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: title
                ? theme.textTheme.bodyMedium?.copyWith(
                    fontStyle: FontStyle.italic,
                  )
                : theme.textTheme.bodyMedium,
          ),
          if (people) _peopleList(id, theme),
        ],
      );
      final padded = Padding(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 8),
        child: content,
      );
      return Container(
        key: key,
        width: 200,
        decoration: BoxDecoration(
          color: title
              ? theme.colorScheme.surfaceContainerLowest
              : theme.colorScheme.surface,
          border: title ? null : Border.all(color: edge),
          borderRadius: BorderRadius.circular(8),
          boxShadow: [BoxShadow(color: colour, offset: const Offset(-3, 0))],
        ),
        child: title
            ? CustomPaint(painter: _Dashed(edge, 1), child: padded)
            : padded,
      );
    }

    final card = box(key: key);
    if (!_editing) return card;

    final target = DragTarget<String>(
      onWillAcceptWithDetails: (d) => d.data != id && !_under(id, d.data),
      onAcceptWithDetails: (d) => _drop(d.data, id),
      builder: (context, hovering, _) => hovering.isEmpty
          ? card
          : DecoratedBox(
              decoration: BoxDecoration(
                border: Border.all(color: theme.colorScheme.primary, width: 2),
                borderRadius: BorderRadius.circular(10),
              ),
              child: card,
            ),
    );
    // A title stays under its role; only roles move.
    if (title) return target;
    return Draggable<String>(
      data: id,
      feedback: Material(color: Colors.transparent, child: box(people: false)),
      // The card itself, so the rows keep their size while it is dragged.
      childWhenDragging: Opacity(opacity: 0.3, child: card),
      child: target,
    );
  }

  Widget _chartView(ThemeData theme) {
    final ranks = _ranks;
    final trunk = _trunk;
    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (_editing)
            DragTarget<String>(
              onAcceptWithDetails: (d) => _drop(d.data, null),
              builder: (context, hovering, _) => Container(
                key: const ValueKey('hierarchy-top'),
                height: 36,
                alignment: Alignment.center,
                margin: const EdgeInsets.only(bottom: 12),
                decoration: BoxDecoration(
                  border: Border.all(
                    color: hovering.isEmpty
                        ? theme.dividerColor
                        : theme.colorScheme.primary,
                  ),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: const Text('Top level (reports to nobody)'),
              ),
            ),
          // Lines are painted after the cards are laid out, so they read the
          // cards' places at paint time.
          CustomPaint(
            key: _stackKey,
            painter: _Lines(
              links: {
                for (final e in _parent.entries)
                  if (e.value != null) e.key: e.value!,
              },
              keys: _cardKeys,
              origin: _stackKey,
              colour: theme.dividerColor,
            ),
            child: Column(
              children: [
                for (final row in ranks)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 36),
                    child: Wrap(
                      alignment: WrapAlignment.center,
                      crossAxisAlignment: WrapCrossAlignment.start,
                      spacing: 12,
                      runSpacing: 12,
                      children: [for (final id in row) _card(id, theme, trunk)],
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Future<void> _addTitle(String roleId, String name) async {
    if (name.trim().isEmpty) return;
    await _send(
      () => widget.api.post('/roles/$roleId/titles', {'name': name.trim()}),
    );
  }

  Widget _listRow(
    String id,
    ThemeData theme, {
    required Widget reportsTo,
    required String count,
  }) {
    final title = _isTitle(id);
    return Padding(
      key: ValueKey('hierarchy-row:$id'),
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Expanded(
            child: Padding(
              padding: EdgeInsets.only(left: title ? 24 : 0, top: 8),
              child: Row(
                children: [
                  if (title)
                    const Icon(Icons.subdirectory_arrow_right, size: 16),
                  Flexible(
                    child: Text(
                      _name(id),
                      style: title
                          ? const TextStyle(fontStyle: FontStyle.italic)
                          : null,
                    ),
                  ),
                  if (title && widget.mayEdit)
                    IconButton(
                      key: ValueKey('hierarchy-title-delete:$id'),
                      tooltip: 'Remove title',
                      visualDensity: VisualDensity.compact,
                      icon: const Icon(Icons.close, size: 16),
                      onPressed: _saving
                          ? null
                          : () => _send(
                              () => widget.api.delete(
                                '/role-titles/${id.substring(_t.length)}',
                              ),
                            ),
                    ),
                ],
              ),
            ),
          ),
          Expanded(child: reportsTo),
          Expanded(child: _peopleList(id, theme, show: 3)),
          SizedBox(
            width: 90,
            child: Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text(count, textAlign: TextAlign.right),
            ),
          ),
        ],
      ),
    );
  }

  Widget _listView(ThemeData theme) {
    final label = theme.textTheme.labelLarge;
    String optionLabel(String id) =>
        _isTitle(id) ? '${_name(id)} · ${_name(_parent[id] ?? '')}' : _name(id);
    return ListView(
      padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
      children: [
        Row(
          children: [
            Expanded(child: Text('Role', style: label)),
            Expanded(child: Text('Reports to', style: label)),
            Expanded(child: Text('People', style: label)),
            SizedBox(
              width: 90,
              child: Text('Reports', textAlign: TextAlign.right, style: label),
            ),
          ],
        ),
        const Divider(),
        for (final r in _roles) ...[
          _listRow(
            r['id'] as String,
            theme,
            count:
                '${_children(r['id'] as String).where((k) => !_isTitle(k)).length}',
            reportsTo: SearchPickerField<String>(
              key: ValueKey('hierarchy-parent:${r['id']}:${_parent[r['id']]}'),
              value: _parent[r['id']],
              isDense: true,
              hint: '—',
              allowClear: true,
              border: const OutlineInputBorder(),
              options: [
                for (final id in _parent.keys)
                  // Never itself or one of its own reports or titles.
                  if (!_under(id, r['id'] as String))
                    SearchOption(value: id, label: optionLabel(id)),
              ]..sort((a, b) => a.label.compareTo(b.label)),
              onChanged: widget.mayEdit
                  ? (v) => setState(() => _parent[r['id'] as String] = v)
                  : null,
            ),
          ),
          for (final t in _children(r['id'] as String).where(_isTitle))
            _listRow(
              t,
              theme,
              count: '${_children(t).length}',
              reportsTo: Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(
                  'Title within ${r['name']}',
                  style: theme.textTheme.bodySmall,
                ),
              ),
            ),
          if (widget.mayEdit)
            Padding(
              padding: const EdgeInsets.only(left: 24, bottom: 8),
              child: SizedBox(
                width: 240,
                child: TextField(
                  key: ValueKey('hierarchy-add-title:${r['id']}'),
                  enabled: !_saving,
                  decoration: const InputDecoration(
                    isDense: true,
                    hintText: 'Add a title…',
                    prefixIcon: Icon(Icons.add, size: 16),
                  ),
                  onSubmitted: (v) => _addTitle(r['id'] as String, v),
                ),
              ),
            ),
        ],
      ],
    );
  }
}

/// The dashed outline of a title card.
class _Dashed extends CustomPainter {
  _Dashed(this.colour, this.width);

  final Color colour;
  final double width;

  @override
  void paint(Canvas canvas, Size size) {
    final paint = Paint()
      ..color = colour
      ..strokeWidth = width
      ..style = PaintingStyle.stroke;
    final path = Path()
      ..addRRect(
        RRect.fromRectAndRadius(Offset.zero & size, const Radius.circular(8)),
      );
    for (final metric in path.computeMetrics()) {
      for (var d = 0.0; d < metric.length; d += 9) {
        canvas.drawPath(metric.extractPath(d, d + 5), paint);
      }
    }
  }

  @override
  bool shouldRepaint(_Dashed old) => old.colour != colour || old.width != width;
}

/// One elbow line from each card up to its parent's.
class _Lines extends CustomPainter {
  _Lines({
    required this.links,
    required this.keys,
    required this.origin,
    required this.colour,
  });

  final Map<String, String> links;
  final Map<String, GlobalKey> keys;
  final GlobalKey origin;
  final Color colour;

  Rect? _rect(String id) {
    final ctx = keys[id]?.currentContext;
    final baseCtx = origin.currentContext;
    if (ctx == null || baseCtx == null || !ctx.mounted || !baseCtx.mounted) {
      return null;
    }
    // A card being dragged has left the tree; its key goes stale for a frame.
    final RenderBox? box, base;
    try {
      box = ctx.findRenderObject() as RenderBox?;
      base = baseCtx.findRenderObject() as RenderBox?;
    } on FlutterError {
      return null;
    }
    if (box == null || base == null || !box.attached || !base.attached) {
      return null;
    }
    return box.localToGlobal(Offset.zero, ancestor: base) & box.size;
  }

  @override
  void paint(Canvas canvas, Size size) {
    final paint = Paint()
      ..color = colour
      ..strokeWidth = 1.5
      ..style = PaintingStyle.stroke;
    for (final e in links.entries) {
      final child = _rect(e.key);
      final parent = _rect(e.value);
      if (child == null || parent == null) continue;
      final from = parent.bottomCenter;
      final to = child.topCenter;
      final midY = (from.dy + to.dy) / 2;
      canvas.drawPath(
        Path()
          ..moveTo(from.dx, from.dy)
          ..lineTo(from.dx, midY)
          ..lineTo(to.dx, midY)
          ..lineTo(to.dx, to.dy),
        paint,
      );
    }
  }

  @override
  bool shouldRepaint(_Lines old) => true;
}
