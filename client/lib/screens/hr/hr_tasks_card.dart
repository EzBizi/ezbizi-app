import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../widgets/error_note.dart';
import '../../widgets/search_picker.dart';
import '../../widgets/tag.dart';

/// Onboarding and offboarding tasks (BambooHR review #1, Jose 2026-11-30).
///
/// [HrTasksCard] is one person's steps on their record; [HrMyTasksCard] is the
/// steps given to the signed-in person; [HrTaskListsEditor] keeps the lists
/// that "Start" copies onto somebody.

const _kinds = {'onboarding': 'Onboarding', 'offboarding': 'Offboarding'};

List<Map<String, dynamic>> _list(Object? data) => [
  for (final r in (data as List? ?? const []))
    Map<String, dynamic>.from(r as Map),
];

Widget _taskRow(
  BuildContext context,
  Map<String, dynamic> t, {
  required bool busy,
  required ValueChanged<bool>? onTick,
  VoidCallback? onDelete,
  String? person,
}) {
  final theme = Theme.of(context);
  final done = t['done'] == true;
  final who = (t['assignee'] as Map?)?['name'] as String?;
  final due = t['due_on'] as String?;
  return ListTile(
    key: ValueKey('hr-task-${t['id']}'),
    dense: true,
    contentPadding: EdgeInsets.zero,
    leading: Checkbox(
      value: done,
      onChanged: busy || onTick == null ? null : (v) => onTick(v ?? false),
    ),
    title: Text(
      t['name'] as String? ?? '',
      style: done
          ? TextStyle(
              decoration: TextDecoration.lineThrough,
              color: theme.disabledColor,
            )
          : null,
    ),
    subtitle: Text(
      [
        ?person,
        who == null ? 'Nobody assigned' : 'For $who',
        if (due != null) 'due $due',
      ].join(' · '),
    ),
    trailing: Wrap(
      spacing: 4,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        if (t['overdue'] == true) const Tag('Overdue', bad: true),
        if (onDelete != null)
          IconButton(
            tooltip: 'Remove this task',
            icon: const Icon(Icons.close, size: 18),
            onPressed: busy ? null : onDelete,
          ),
      ],
    ),
  );
}

/// One person's onboarding and offboarding steps.
class HrTasksCard extends StatefulWidget {
  const HrTasksCard({
    super.key,
    required this.api,
    required this.personId,
    required this.refused,
  });

  final ApiClient api;
  final String personId;

  /// Why the reader cannot change this person's tasks; null when they can.
  final String? refused;

  @override
  State<HrTasksCard> createState() => _HrTasksCardState();
}

class _HrTasksCardState extends State<HrTasksCard> {
  List<Map<String, dynamic>>? _tasks;
  String? _error;
  bool _busy = false;
  final _newTask = TextEditingController();
  String _newKind = 'onboarding';

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _newTask.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/hr/people/${widget.personId}/tasks');
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (r.ok) {
        _tasks = _list(r.data);
        _error = null;
      } else {
        _error = r.message;
      }
    });
  }

  Future<void> _run(Future<ApiResponse> Function() call) async {
    setState(() => _busy = true);
    final r = await call();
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

  @override
  Widget build(BuildContext context) {
    final tasks = _tasks;
    if (tasks == null) {
      return _error != null
          ? ErrorNote(_error!)
          : const Center(child: CircularProgressIndicator());
    }
    final canEdit = widget.refused == null;
    final theme = Theme.of(context);
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (_error != null) ...[ErrorNote(_error!), const SizedBox(height: 8)],
        if (canEdit)
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final k in _kinds.entries)
                OutlinedButton.icon(
                  key: ValueKey('hr-tasks-start-${k.key}'),
                  icon: const Icon(Icons.playlist_add_check),
                  label: Text('Start ${k.value.toLowerCase()} list'),
                  onPressed: _busy
                      ? null
                      : () => _run(
                          () => widget.api.post(
                            '/hr/people/${widget.personId}/tasks/start',
                            {'kind': k.key},
                          ),
                        ),
                ),
            ],
          ),
        for (final k in _kinds.entries) ...[
          const SizedBox(height: 16),
          Text(k.value, style: theme.textTheme.titleSmall),
          if (!tasks.any((t) => t['kind'] == k.key))
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Text(
                'No ${k.value.toLowerCase()} tasks.',
                style: theme.textTheme.bodySmall,
              ),
            ),
          for (final t in tasks.where((t) => t['kind'] == k.key))
            _taskRow(
              context,
              t,
              busy: _busy,
              onTick: (v) => _run(
                () => widget.api.patch('/hr/tasks/${t['id']}', {'done': v}),
              ),
              onDelete: canEdit
                  ? () => _run(() => widget.api.delete('/hr/tasks/${t['id']}'))
                  : null,
            ),
        ],
        if (canEdit) ...[
          const SizedBox(height: 16),
          Row(
            children: [
              SizedBox(
                width: 200,
                child: SearchPickerField<String>(
                  value: _newKind,
                  isDense: true,
                  options: [
                    for (final k in _kinds.entries)
                      SearchOption(value: k.key, label: k.value),
                  ],
                  onChanged: (v) => setState(() => _newKind = v ?? _newKind),
                ),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: TextField(
                  key: const ValueKey('hr-task-new'),
                  controller: _newTask,
                  decoration: const InputDecoration(
                    labelText: 'Add a task',
                    border: OutlineInputBorder(),
                    isDense: true,
                  ),
                  onSubmitted: (_) => _add(),
                ),
              ),
              IconButton(
                tooltip: 'Add',
                icon: const Icon(Icons.add),
                onPressed: _busy ? null : _add,
              ),
            ],
          ),
        ],
      ],
    );
  }

  void _add() {
    final name = _newTask.text.trim();
    if (name.isEmpty) return;
    _newTask.clear();
    _run(
      () => widget.api.post('/hr/people/${widget.personId}/tasks', {
        'kind': _newKind,
        'name': name,
      }),
    );
  }
}

/// The steps given to whoever is signed in, open ones only.
class HrMyTasksCard extends StatefulWidget {
  const HrMyTasksCard({super.key, required this.api});

  final ApiClient api;

  @override
  State<HrMyTasksCard> createState() => _HrMyTasksCardState();
}

class _HrMyTasksCardState extends State<HrMyTasksCard> {
  List<Map<String, dynamic>>? _tasks;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/hr/tasks/mine');
    if (!mounted) return;
    setState(() {
      _busy = false;
      _tasks = r.ok ? _list(r.data) : const [];
    });
  }

  @override
  Widget build(BuildContext context) {
    final tasks = _tasks;
    // Nothing given to me: no card at all, rather than an empty box.
    if (tasks == null || tasks.isEmpty) return const SizedBox.shrink();
    return Card(
      key: const ValueKey('hr-my-tasks'),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('My tasks', style: Theme.of(context).textTheme.titleMedium),
            for (final t in tasks)
              _taskRow(
                context,
                t,
                busy: _busy,
                person: t['person'] as String?,
                onTick: (v) async {
                  setState(() => _busy = true);
                  await widget.api.patch('/hr/tasks/${t['id']}', {'done': v});
                  await _load();
                },
              ),
          ],
        ),
      ),
    );
  }
}

/// The company's onboarding and offboarding lists.
class HrTaskListsEditor extends StatefulWidget {
  const HrTaskListsEditor({
    super.key,
    required this.api,
    required this.canEdit,
  });

  final ApiClient api;
  final bool canEdit;

  @override
  State<HrTaskListsEditor> createState() => _HrTaskListsEditorState();
}

class _HrTaskListsEditorState extends State<HrTaskListsEditor> {
  static const _assignees = {
    'person': 'The person themselves',
    'manager': 'Who they report to',
    'role': 'Someone with a role',
  };

  List<Map<String, dynamic>>? _templates;
  List<Map<String, dynamic>> _roles = const [];
  String? _error;
  bool _busy = false;

  String _kind = 'onboarding';
  String _assignee = 'manager';
  String? _roleId;
  final _name = TextEditingController();
  final _days = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
    widget.api.get('/hr/people/scope-options').then((r) {
      if (!mounted || !r.ok) return;
      setState(() => _roles = _list((r.data as Map?)?['roles']));
    });
  }

  @override
  void dispose() {
    _name.dispose();
    _days.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/hr/task-templates');
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (r.ok) {
        _templates = _list(r.data);
      } else {
        _error = r.message;
      }
    });
  }

  Future<void> _run(Future<ApiResponse> Function() call) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    final r = await call();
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

  String _describe(Map<String, dynamic> t) {
    final days = (t['due_offset_days'] as num?)?.toInt();
    final anchor = t['kind'] == 'offboarding'
        ? 'the last day'
        : 'the start date';
    final due = days == null
        ? 'no due date'
        : days == 0
        ? 'due on $anchor'
        : 'due ${days.abs()} days ${days < 0 ? 'before' : 'after'} $anchor';
    final role = _roles.firstWhere(
      (r) => r['id'] == t['assignee_role_id'],
      orElse: () => const {},
    )['name'];
    final who = switch (t['assignee_type']) {
      'person' => 'the person',
      'manager' => 'their manager',
      'role' => role ?? 'a role',
      _ => 'a named person',
    };
    return 'For $who · $due';
  }

  @override
  Widget build(BuildContext context) {
    final templates = _templates;
    if (templates == null) {
      return _error != null
          ? ErrorNote(_error!)
          : const Center(child: CircularProgressIndicator());
    }
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text('Task lists', style: theme.textTheme.titleMedium),
        Text(
          'Copied onto a new hire when they accept their invitation, or onto anyone with "Start list" on their record.',
          style: theme.textTheme.bodySmall,
        ),
        if (_error != null) ...[const SizedBox(height: 8), ErrorNote(_error!)],
        for (final k in _kinds.entries) ...[
          const SizedBox(height: 12),
          Text(k.value, style: theme.textTheme.titleSmall),
          for (final t in templates.where((t) => t['kind'] == k.key))
            ListTile(
              key: ValueKey('hr-template-${t['id']}'),
              dense: true,
              contentPadding: EdgeInsets.zero,
              title: Text(t['name'] as String? ?? ''),
              subtitle: Text(_describe(t)),
              trailing: widget.canEdit
                  ? IconButton(
                      tooltip: 'Remove from the list',
                      icon: const Icon(Icons.close, size: 18),
                      onPressed: _busy
                          ? null
                          : () => _run(
                              () => widget.api.delete(
                                '/hr/task-templates/${t['id']}',
                              ),
                            ),
                    )
                  : null,
            ),
        ],
        if (widget.canEdit) ...[
          const SizedBox(height: 12),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              SizedBox(
                width: 200,
                child: SearchPickerField<String>(
                  value: _kind,
                  isDense: true,
                  options: [
                    for (final k in _kinds.entries)
                      SearchOption(value: k.key, label: k.value),
                  ],
                  onChanged: (v) => setState(() => _kind = v ?? _kind),
                ),
              ),
              SizedBox(
                width: 240,
                child: TextField(
                  key: const ValueKey('hr-template-name'),
                  controller: _name,
                  decoration: const InputDecoration(
                    labelText: 'Task',
                    border: OutlineInputBorder(),
                    isDense: true,
                  ),
                ),
              ),
              SizedBox(
                width: 200,
                child: SearchPickerField<String>(
                  value: _assignee,
                  isDense: true,
                  options: [
                    for (final a in _assignees.entries)
                      SearchOption(value: a.key, label: a.value),
                  ],
                  onChanged: (v) => setState(() => _assignee = v ?? _assignee),
                ),
              ),
              if (_assignee == 'role')
                SizedBox(
                  width: 200,
                  child: SearchPickerField<String>(
                    value: _roleId,
                    isDense: true,
                    label: 'Role',
                    options: [
                      for (final r in _roles)
                        SearchOption(
                          value: r['id'] as String,
                          label: r['name'] as String? ?? '',
                        ),
                    ],
                    onChanged: (v) => setState(() => _roleId = v),
                  ),
                ),
              SizedBox(
                width: 140,
                child: TextField(
                  key: const ValueKey('hr-template-days'),
                  controller: _days,
                  keyboardType: const TextInputType.numberWithOptions(
                    signed: true,
                  ),
                  decoration: const InputDecoration(
                    labelText: 'Due (± days)',
                    border: OutlineInputBorder(),
                    isDense: true,
                  ),
                ),
              ),
              FilledButton(
                key: const ValueKey('hr-template-add'),
                onPressed: _busy ? null : _add,
                child: const Text('Add'),
              ),
            ],
          ),
        ],
      ],
    );
  }

  void _add() {
    final name = _name.text.trim();
    if (name.isEmpty) return;
    final days = int.tryParse(_days.text.trim());
    _run(() async {
      final r = await widget.api.post('/hr/task-templates', {
        'kind': _kind,
        'name': name,
        'assignee_type': _assignee,
        if (_assignee == 'role') 'assignee_role_id': _roleId,
        'due_offset_days': days,
      });
      if (r.ok) {
        _name.clear();
        _days.clear();
      }
      return r;
    });
  }
}
