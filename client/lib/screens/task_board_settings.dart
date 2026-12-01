/// A board's own settings (TaskBoardToDo rows 62/69, Monday's gap review):
/// conditional colours, item height, frozen columns and Kanban's column,
/// one shared set per board, saved as `settings` on PATCH task-boards/{id}.
library;

import 'package:flutter/material.dart';

import '../core/api_client.dart';
import '../core/theme.dart';
import '../widgets/colour_field.dart';
import '../widgets/search_picker.dart';
import '../widgets/side_panel.dart';
import 'task_board_columns.dart';

typedef BoardJson = Map<String, dynamic>;

Map<String, dynamic> boardSettings(BoardJson? board) =>
    (board?['settings'] as Map?)?.cast<String, dynamic>() ?? const {};

/// The row height Monday's "Item height" picks.
double rowHeightFor(BoardJson? board) =>
    switch (boardSettings(board)['row_height']) {
      'compact' => 32,
      'tall' => 52,
      _ => 38,
    };

/// How many columns after the name stay put when the table slides.
int frozenColumns(BoardJson? board) =>
    ((boardSettings(board)['frozen'] as num?) ?? 0).toInt().clamp(0, 5);

/// A task's value in [column] as words: a status or option by its label,
/// a date as YYYY-MM-DD, the rest as written.
String _valueText(BoardJson board, BoardJson task, String column) {
  if (column == 'status') {
    final key = '${task['status'] ?? ''}';
    for (final s in (board['statuses'] as List? ?? const [])) {
      if (s is Map &&
          (s['key'] == key ||
              (task['status_id'] != null && s['id'] == task['status_id']))) {
        return '${s['label'] ?? key}';
      }
    }
    return key;
  }
  if (column == 'due') return '${task['due_on'] ?? ''}';
  final v = (task['values'] as Map?)?[column];
  if (v == null) return '';
  final col = boardColumns(board).where((c) => c.id == column).firstOrNull;
  if (col != null && col.options.isNotEmpty) {
    final ids = v is List ? v.map((e) => '$e') : ['$v'];
    return ids
        .map(
          (id) => col.options.where((o) => o.id == id).firstOrNull?.label ?? id,
        )
        .join(', ');
  }
  return v is Map ? '${v['from'] ?? ''}' : '$v';
}

/// The first colour rule [task] meets, or null (Monday's conditional
/// colouring: "if Status is Stuck, colour the item red").
Color? ruleColour(BoardJson? board, BoardJson task, {DateTime? today}) {
  if (board == null) return null;
  for (final r in (boardSettings(board)['colour_rules'] as List? ?? const [])) {
    if (r is! Map) continue;
    final text = _valueText(board, task, '${r['column']}').trim();
    final want = '${r['value'] ?? ''}'.trim().toLowerCase();
    final has = text.toLowerCase();
    final hit = switch (r['op']) {
      'is' => has == want,
      'is_not' => has != want,
      'contains' => want.isNotEmpty && has.contains(want),
      'empty' => text.isEmpty,
      'not_empty' => text.isNotEmpty,
      'before_today' => () {
        final d = DateTime.tryParse(text);
        final now = today ?? DateTime.now();
        return d != null && d.isBefore(DateTime(now.year, now.month, now.day));
      }(),
      _ => false,
    };
    if (hit) return _hex('${r['colour']}');
  }
  return null;
}

Color? _hex(String s) => ColourField.parse(s);

String _toHex(Color c) =>
    '#${(c.toARGB32() & 0xFFFFFF).toRadixString(16).padLeft(6, '0').toUpperCase()}';

const _ops = {
  'is': 'is',
  'is_not': 'is not',
  'contains': 'contains',
  'empty': 'is empty',
  'not_empty': 'is not empty',
  'before_today': 'is before today',
};

/// Board settings… : item height, frozen columns, Kanban's column and the
/// colour rules. Saves once, on Save; pops true when it did.
class BoardSettingsPanel extends StatefulWidget {
  const BoardSettingsPanel({super.key, required this.api, required this.board});

  final ApiClient api;
  final BoardJson board;

  @override
  State<BoardSettingsPanel> createState() => _BoardSettingsPanelState();
}

class _BoardSettingsPanelState extends State<BoardSettingsPanel> {
  late final Map<String, dynamic> _s = {
    'row_height': 'default',
    'frozen': 0,
    'kanban': <String, dynamic>{'by': null, 'hide_empty': false},
    'colour_rules': <Map<String, dynamic>>[],
    ...boardSettings(widget.board).map((k, v) => MapEntry(k, v)),
  };
  late final List<Map<String, dynamic>> _rules = [
    for (final r in (_s['colour_rules'] as List? ?? const []))
      if (r is Map) Map<String, dynamic>.from(r),
  ];
  bool _saving = false;
  String? _error;

  List<(String, String)> get _columns => [
    ('status', 'Status'),
    ('due', 'Due'),
    for (final c in boardColumns(widget.board)) (c.id, c.name),
  ];

  List<(String?, String)> get _kanbanColumns => [
    (null, 'Status'),
    for (final c in boardColumns(widget.board))
      if (c.options.isNotEmpty && c.type != 'tags') (c.id, c.name),
  ];

  Future<void> _save() async {
    setState(() {
      _saving = true;
      _error = null;
    });
    final kanban = Map<String, dynamic>.from(_s['kanban'] as Map? ?? const {});
    final res = await widget.api.patch('/task-boards/${widget.board['id']}', {
      'settings': {
        'row_height': _s['row_height'],
        'frozen': _s['frozen'],
        'kanban': {
          'by': kanban['by'],
          'hide_empty': kanban['hide_empty'] == true,
        },
        'colour_rules': [
          for (final r in _rules)
            {
              'column': r['column'],
              'op': r['op'],
              'value': r['value'],
              'colour': r['colour'],
            },
        ],
      },
    });
    if (!mounted) return;
    if (res.ok) {
      Navigator.of(context).pop(true);
    } else {
      setState(() {
        _saving = false;
        _error = res.reason;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final kanban = Map<String, dynamic>.from(_s['kanban'] as Map? ?? const {});
    return SidePanel(
      title: 'Board settings',
      actions: [
        FilledButton(
          key: const Key('board-settings-save'),
          onPressed: _saving ? null : _save,
          child: Text(_saving ? 'Saving…' : 'Save'),
        ),
      ],
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text('Item height', style: theme.textTheme.titleSmall),
          const SizedBox(height: 6),
          SegmentedButton<String>(
            key: const Key('board-settings-height'),
            segments: const [
              ButtonSegment(value: 'compact', label: Text('Compact')),
              ButtonSegment(value: 'default', label: Text('Default')),
              ButtonSegment(value: 'tall', label: Text('Tall')),
            ],
            selected: {'${_s['row_height'] ?? 'default'}'},
            onSelectionChanged: (v) =>
                setState(() => _s['row_height'] = v.first),
          ),
          const SizedBox(height: 16),
          Text('Frozen columns', style: theme.textTheme.titleSmall),
          Text(
            'Columns after the name that stay put when the table slides sideways.',
            style: theme.textTheme.bodySmall,
          ),
          const SizedBox(height: 6),
          SearchPickerField<int>(
            key: const Key('board-settings-frozen'),
            isDense: true,
            value: ((_s['frozen'] as num?) ?? 0).toInt(),
            options: [
              for (var i = 0; i <= 3; i++)
                SearchOption(value: i, label: i == 0 ? 'None' : '$i'),
            ],
            onChanged: (v) => setState(() => _s['frozen'] = v ?? 0),
          ),
          const SizedBox(height: 16),
          Text('Kanban', style: theme.textTheme.titleSmall),
          const SizedBox(height: 6),
          SearchPickerField<String>(
            key: const Key('board-settings-kanban-by'),
            isDense: true,
            // '' is Status: the picker's values are not nullable.
            value: _kanbanColumns.any((c) => c.$1 == kanban['by'])
                ? (kanban['by'] as String?) ?? ''
                : '',
            options: [
              for (final c in _kanbanColumns)
                SearchOption(value: c.$1 ?? '', label: 'Columns by ${c.$2}'),
            ],
            onChanged: (v) => setState(
              () => _s['kanban'] = {
                ...kanban,
                'by': (v == null || v.isEmpty) ? null : v,
              },
            ),
          ),
          CheckboxListTile(
            key: const Key('board-settings-kanban-hide-empty'),
            contentPadding: EdgeInsets.zero,
            value: kanban['hide_empty'] == true,
            title: const Text('Hide empty columns'),
            onChanged: (v) => setState(
              () => _s['kanban'] = {...kanban, 'hide_empty': v == true},
            ),
          ),
          const SizedBox(height: 16),
          Text('Conditional colouring', style: theme.textTheme.titleSmall),
          Text(
            'An item that meets a rule is tinted its colour; the first rule it meets wins.',
            style: theme.textTheme.bodySmall,
          ),
          const SizedBox(height: 6),
          for (final (i, r) in _rules.indexed) _rule(i, r),
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton.icon(
              key: const Key('board-settings-add-rule'),
              onPressed: () => setState(
                () => _rules.add({
                  'column': 'status',
                  'op': 'is',
                  'value': '',
                  'colour': _toHex(EzBiziTheme.boardPalette.first),
                }),
              ),
              icon: const Icon(Icons.add, size: 18),
              label: const Text('Add rule'),
            ),
          ),
          if (_error != null)
            Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
        ],
      ),
    );
  }

  Widget _rule(int i, Map<String, dynamic> r) {
    final needsValue = !{
      'empty',
      'not_empty',
      'before_today',
    }.contains(r['op']);
    return Card(
      key: ValueKey('board-settings-rule-$i'),
      margin: const EdgeInsets.only(bottom: 8),
      child: Padding(
        padding: const EdgeInsets.all(8),
        child: Wrap(
          spacing: 8,
          runSpacing: 6,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            SizedBox(
              width: 160,
              child: SearchPickerField<String>(
                isDense: true,
                value: _columns.any((c) => c.$1 == r['column'])
                    ? '${r['column']}'
                    : 'status',
                options: [
                  for (final c in _columns)
                    SearchOption(value: c.$1, label: c.$2),
                ],
                onChanged: (v) => setState(() => r['column'] = v ?? 'status'),
              ),
            ),
            SizedBox(
              width: 150,
              child: SearchPickerField<String>(
                isDense: true,
                value: '${r['op']}',
                options: [
                  for (final e in _ops.entries)
                    SearchOption(value: e.key, label: e.value),
                ],
                onChanged: (v) => setState(() => r['op'] = v ?? 'is'),
              ),
            ),
            if (needsValue)
              SizedBox(
                width: 140,
                child: TextFormField(
                  key: ValueKey('board-settings-rule-value-$i'),
                  initialValue: '${r['value'] ?? ''}',
                  decoration: const InputDecoration(
                    isDense: true,
                    hintText: 'Value',
                  ),
                  onChanged: (v) => r['value'] = v,
                ),
              ),
            for (final c in EzBiziTheme.boardPalette.take(8))
              InkWell(
                onTap: () => setState(() => r['colour'] = _toHex(c)),
                child: Container(
                  width: 20,
                  height: 20,
                  decoration: BoxDecoration(
                    color: c,
                    shape: BoxShape.circle,
                    border: r['colour'] == _toHex(c)
                        ? Border.all(
                            width: 2,
                            color: Theme.of(context).colorScheme.onSurface,
                          )
                        : null,
                  ),
                ),
              ),
            IconButton(
              tooltip: 'Remove rule',
              icon: const Icon(Icons.delete_outline, size: 18),
              onPressed: () => setState(() => _rules.removeAt(i)),
            ),
          ],
        ),
      ),
    );
  }
}
