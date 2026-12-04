import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/theme.dart';
import '../../widgets/search_picker.dart';

/// Settings › Roles › Hierarchy (Jose, 2026-12-04, design C + list B): which
/// role each role answers to. Display only: it grants and routes nothing.
class RoleHierarchy extends StatefulWidget {
  const RoleHierarchy({
    super.key,
    required this.api,
    required this.mayEdit,
    required this.onBack,
  });

  final ApiClient api;
  final bool mayEdit;
  final VoidCallback onBack;

  @override
  State<RoleHierarchy> createState() => _RoleHierarchyState();
}

// ponytail: "department" = the branch under a top role; colour by branch
// index. A real department field if Jose wants to name them.
const _palette = EzBiziTheme.hierarchyPalette;

class _RoleHierarchyState extends State<RoleHierarchy> {
  List<Map<String, dynamic>> _roles = const [];
  Map<String, String?> _saved = {};
  Map<String, String?> _parent = {};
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

  void _take(Object? data) {
    _roles = ((data as List?) ?? const [])
        .whereType<Map<String, dynamic>>()
        .toList();
    _saved = {
      for (final r in _roles) r['id'] as String: r['reports_to'] as String?,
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
      _take(r.body['data']);
    });
  }

  Map<String, String?> get _changes => {
    for (final e in _parent.entries)
      if (_saved[e.key] != e.value) e.key: e.value,
  };

  Future<void> _save() async {
    if (_saving || _changes.isEmpty) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    final r = await widget.api.put('/roles/hierarchy', {'links': _changes});
    if (!mounted) return;
    setState(() {
      _saving = false;
      if (!r.ok) {
        _error = r.reason;
        return;
      }
      _take(r.body['data']);
      _editing = false;
    });
  }

  String _name(String id) =>
      _roles.firstWhere((r) => r['id'] == id, orElse: () => {})['name']
          as String? ??
      '';

  /// True when [id] sits somewhere under [ancestor] (or is it).
  bool _under(String id, String ancestor) {
    final seen = <String>{};
    for (String? at = id; at != null && seen.add(at); at = _parent[at]) {
      if (at == ancestor) return true;
    }
    return false;
  }

  int _depth(String id) {
    var d = 0;
    final seen = <String>{id};
    for (var at = _parent[id]; at != null && seen.add(at); at = _parent[at]) {
      d++;
    }
    return d;
  }

  List<String> _children(String? id) {
    final kids = [
      for (final r in _roles)
        if (_parent[r['id']] == id) r['id'] as String,
    ];
    kids.sort((a, b) => _name(a).compareTo(_name(b)));
    return kids;
  }

  /// The branch under a top role this role belongs to; null for the top rows.
  String? _branch(String id) {
    if (_depth(id) < 1) return null;
    var at = id;
    while (_depth(at) > 1) {
      at = _parent[at]!;
    }
    return at;
  }

  Color _colour(String id) {
    final branch = _branch(id);
    if (branch == null) return _palette.first;
    final branches = [for (final top in _children(null)) ..._children(top)];
    final i = branches.indexOf(branch);
    return _palette[1 + (i < 0 ? 0 : i) % (_palette.length - 1)];
  }

  /// Rows of ranks, each row ordered so a role sits under its manager.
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
                label: const Text('Roles'),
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
                      ? 'Drag a role onto the role it reports to. Drop it on '
                            'the top bar to make it a top role.'
                      : 'Each row is one rank, so roles on the same row are '
                            'peers. Lines show who each role reports to.')
                : 'Pick who each role reports to. The chart redraws itself '
                      'from this list.',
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

  Widget _card(String id, ThemeData theme) {
    final key = _cardKeys.putIfAbsent(id, GlobalKey.new);
    final colour = _colour(id);
    Widget box({Key? key}) => Container(
      key: key,
      width: 168,
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 8),
      decoration: BoxDecoration(
        color: theme.colorScheme.surface,
        border: Border.all(color: theme.dividerColor),
        borderRadius: BorderRadius.circular(8),
        boxShadow: [BoxShadow(color: colour, offset: const Offset(-3, 0))],
      ),
      child: Text(
        _name(id),
        key: ValueKey('hierarchy-card:$id'),
        maxLines: 2,
        overflow: TextOverflow.ellipsis,
        style: theme.textTheme.bodyMedium,
      ),
    );
    final card = box(key: key);
    if (!_editing) return card;

    return DragTarget<String>(
      onWillAcceptWithDetails: (d) => d.data != id && !_under(id, d.data),
      onAcceptWithDetails: (d) => _drop(d.data, id),
      builder: (context, hovering, _) => Draggable<String>(
        data: id,
        feedback: Material(color: Colors.transparent, child: box()),
        childWhenDragging: Opacity(opacity: 0.3, child: box()),
        child: hovering.isEmpty
            ? card
            : DecoratedBox(
                decoration: BoxDecoration(
                  border: Border.all(
                    color: theme.colorScheme.primary,
                    width: 2,
                  ),
                  borderRadius: BorderRadius.circular(10),
                ),
                child: card,
              ),
      ),
    );
  }

  Widget _chartView(ThemeData theme) {
    final ranks = _ranks;
    // Lines are painted after the cards are laid out, so they read the
    // cards' places at paint time.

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
                      spacing: 12,
                      runSpacing: 12,
                      children: [for (final id in row) _card(id, theme)],
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _listView(ThemeData theme) {
    return ListView(
      padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
      children: [
        Row(
          children: [
            Expanded(child: Text('Role', style: theme.textTheme.labelLarge)),
            Expanded(
              child: Text('Reports to', style: theme.textTheme.labelLarge),
            ),
            SizedBox(
              width: 110,
              child: Text(
                'Direct reports',
                textAlign: TextAlign.right,
                style: theme.textTheme.labelLarge,
              ),
            ),
          ],
        ),
        const Divider(),
        for (final r in _roles)
          Padding(
            key: ValueKey('hierarchy-row:${r['id']}'),
            padding: const EdgeInsets.symmetric(vertical: 4),
            child: Row(
              children: [
                Expanded(child: Text(r['name'] as String)),
                Expanded(
                  child: SearchPickerField<String>(
                    key: ValueKey(
                      'hierarchy-parent:${r['id']}:${_parent[r['id']]}',
                    ),
                    value: _parent[r['id']],
                    isDense: true,
                    hint: '—',
                    allowClear: true,
                    border: const OutlineInputBorder(),
                    options: [
                      for (final o in _roles)
                        // Never itself or one of its own reports.
                        if (!_under(o['id'] as String, r['id'] as String))
                          SearchOption(
                            value: o['id'] as String,
                            label: o['name'] as String,
                          ),
                    ],
                    onChanged: widget.mayEdit
                        ? (v) => setState(() => _parent[r['id'] as String] = v)
                        : null,
                  ),
                ),
                SizedBox(
                  width: 110,
                  child: Text(
                    '${_children(r['id'] as String).length}',
                    textAlign: TextAlign.right,
                  ),
                ),
              ],
            ),
          ),
      ],
    );
  }
}

/// One elbow line from each role's card up to its manager's.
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
