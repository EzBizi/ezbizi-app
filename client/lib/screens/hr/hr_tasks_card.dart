import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/deep_links.dart';
import '../../core/hr.dart';
import '../../core/timestamps.dart';
import '../../widgets/error_note.dart';
import '../../widgets/list_search.dart';
import '../../widgets/search_picker.dart';
import '../../widgets/side_panel.dart';
import '../../widgets/tag.dart';

/// Onboarding and offboarding tasks (BambooHR review #1, Jose 2026-11-30).
///
/// [HrTasksCard] is one person's steps on their record; [HrMyTasksCard] is the
/// steps given to the signed-in person; [HrTaskListsEditor] keeps the lists
/// that "Start" copies onto somebody (HR › Onboarding › Task lists, design
/// 217).

const _kinds = {'onboarding': 'Onboarding', 'offboarding': 'Offboarding'};

List<Map<String, dynamic>> _list(Object? data) => [
  for (final r in (data as List? ?? const []))
    Map<String, dynamic>.from(r as Map),
];

/// "Dec 3, 2026" in the reader's own format; the wire sends `2026-12-03`.
String? _day(Object? iso, DisplayFormats formats) {
  final at = iso is String ? DateTime.tryParse(iso) : null;
  return at == null ? null : formats.formatDate(at);
}

bool _matches(Map<String, dynamic> t, String q) {
  if (q.isEmpty) return true;
  final hay = [
    t['name'],
    t['person'],
    (t['assignee'] as Map?)?['name'],
  ].whereType<String>().join(' ').toLowerCase();
  return hay.contains(q.toLowerCase());
}

Widget _taskRow(
  BuildContext context,
  Map<String, dynamic> t, {
  required DisplayFormats formats,
  required bool busy,
  required ValueChanged<bool>? onTick,
  Widget? trailing,
  bool showAssignee = true,
  VoidCallback? onPerson,
}) {
  final theme = Theme.of(context);
  final done = t['done'] == true;
  final who = (t['assignee'] as Map?)?['name'] as String?;
  final due = _day(t['due_on'], formats);
  final person = t['person'] as String?;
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
    subtitle: Text.rich(
      TextSpan(
        children: [
          if (person != null) ...[
            onPerson == null
                ? TextSpan(text: person)
                : WidgetSpan(
                    alignment: PlaceholderAlignment.baseline,
                    baseline: TextBaseline.alphabetic,
                    child: InkWell(
                      key: ValueKey('hr-task-person-${t['id']}'),
                      onTap: onPerson,
                      child: Text(
                        person,
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: theme.colorScheme.primary,
                          decoration: TextDecoration.underline,
                        ),
                      ),
                    ),
                  ),
            const TextSpan(text: ' · '),
          ],
          TextSpan(
            text: [
              if (showAssignee) who == null ? 'Nobody assigned' : 'For $who',
              if (due != null) 'due $due',
            ].join(' · '),
          ),
        ],
      ),
    ),
    trailing: Wrap(
      spacing: 4,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        if (t['overdue'] == true) const Tag('Overdue', bad: true),
        ?trailing,
      ],
    ),
  );
}

/// Remove, in two taps: the first arms it, the second removes.
Widget _removeButton({
  required Key key,
  required bool armed,
  required bool busy,
  required String what,
  required VoidCallback onArm,
  required VoidCallback onRemove,
  required BuildContext context,
}) => armed
    ? TextButton(
        key: key,
        onPressed: busy ? null : onRemove,
        style: TextButton.styleFrom(
          foregroundColor: Theme.of(context).colorScheme.error,
        ),
        child: const Text('Remove?'),
      )
    : IconButton(
        key: key,
        tooltip: 'Remove $what',
        icon: const Icon(Icons.close, size: 18),
        onPressed: busy ? null : onArm,
      );

/// One person's onboarding and offboarding steps, in their record's
/// Onboarding section. A column, not a list: the record already scrolls.
class HrTasksCard extends StatefulWidget {
  const HrTasksCard({
    super.key,
    required this.api,
    required this.personId,
    required this.refused,
    required this.formats,
  });

  final ApiClient api;
  final String personId;

  /// Why the reader cannot change this person's tasks; null when they can.
  final String? refused;
  final DisplayFormats formats;

  @override
  State<HrTasksCard> createState() => _HrTasksCardState();
}

class _HrTasksCardState extends State<HrTasksCard> {
  List<Map<String, dynamic>>? _tasks;
  String? _error;
  bool _busy = false;
  String? _armed;
  String _query = '';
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
      _armed = null;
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
          : const Padding(
              padding: EdgeInsets.all(16),
              child: Center(child: CircularProgressIndicator()),
            );
    }
    final canEdit = widget.refused == null;
    final theme = Theme.of(context);
    return Column(
      key: const ValueKey('hr-person-tasks'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Expanded(child: Text('Steps', style: theme.textTheme.titleMedium)),
            if (canEdit)
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final k in _kinds.entries)
                    OutlinedButton.icon(
                      key: ValueKey('hr-tasks-start-${k.key}'),
                      icon: const Icon(Icons.playlist_add_check, size: 18),
                      label: Text('Start ${k.value.toLowerCase()}'),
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
          ],
        ),
        if (_error != null) ...[const SizedBox(height: 8), ErrorNote(_error!)],
        if (tasks.isNotEmpty) ...[
          const SizedBox(height: 8),
          ListSearch(
            key: const ValueKey('hr-person-tasks-search'),
            hint: 'Search steps',
            onChanged: (v) => setState(() => _query = v.trim()),
          ),
        ],
        for (final k in _kinds.entries) ...[
          const SizedBox(height: 12),
          Text(k.value, style: theme.textTheme.titleSmall),
          if (!tasks.any((t) => t['kind'] == k.key))
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Text(
                'No ${k.value.toLowerCase()} steps.',
                style: theme.textTheme.bodySmall,
              ),
            ),
          for (final t in tasks.where(
            (t) => t['kind'] == k.key && _matches(t, _query),
          ))
            _taskRow(
              context,
              t,
              formats: widget.formats,
              busy: _busy,
              onTick: (v) => _run(
                () => widget.api.patch('/hr/tasks/${t['id']}', {'done': v}),
              ),
              trailing: canEdit
                  ? _removeButton(
                      context: context,
                      key: ValueKey('hr-task-remove-${t['id']}'),
                      armed: _armed == t['id'],
                      busy: _busy,
                      what: 'this step',
                      onArm: () => setState(() => _armed = t['id'] as String?),
                      onRemove: () =>
                          _run(() => widget.api.delete('/hr/tasks/${t['id']}')),
                    )
                  : null,
            ),
        ],
        if (canEdit) ...[
          const SizedBox(height: 16),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              SegmentedButton<String>(
                key: const ValueKey('hr-task-new-kind'),
                showSelectedIcon: false,
                segments: [
                  for (final k in _kinds.entries)
                    ButtonSegment(value: k.key, label: Text(k.value)),
                ],
                selected: {_newKind},
                onSelectionChanged: (v) => setState(() => _newKind = v.first),
              ),
              ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 360),
                child: TextField(
                  key: const ValueKey('hr-task-new'),
                  controller: _newTask,
                  decoration: InputDecoration(
                    labelText: 'Add a step',
                    border: const OutlineInputBorder(),
                    isDense: true,
                    suffixIcon: IconButton(
                      tooltip: 'Add',
                      icon: const Icon(Icons.add),
                      onPressed: _busy ? null : _add,
                    ),
                  ),
                  onSubmitted: (_) => _add(),
                ),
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

/// The steps given to whoever is signed in, open ones only: the HR
/// Dashboard's "Waiting on me" (design 217). Approvals join it when they ship.
class HrMyTasksCard extends StatefulWidget {
  const HrMyTasksCard({super.key, required this.api, required this.formats});

  final ApiClient api;
  final DisplayFormats formats;

  @override
  State<HrMyTasksCard> createState() => _HrMyTasksCardState();
}

class _HrMyTasksCardState extends State<HrMyTasksCard> {
  List<Map<String, dynamic>>? _tasks;

  /// Change requests waiting on my approval (spec #6/#7). A reader who
  /// approves nothing gets none (or a refusal, treated as none).
  List<Map<String, dynamic>> _approvals = const [];
  String? _error;
  bool _busy = false;
  String _query = '';

  /// The approval whose Deny is open, and its reason.
  String? _denying;
  final _reason = TextEditingController();

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final results = await Future.wait([
      widget.api.get('/hr/tasks/mine'),
      widget.api.get('/hr/approvals/mine'),
    ]);
    if (!mounted) return;
    final r = results[0];
    final a = results[1];
    setState(() {
      _busy = false;
      _denying = null;
      _tasks = r.ok ? _list(r.data) : const [];
      _approvals = a.ok ? _list(a.data) : const [];
      _error = r.ok ? null : r.message;
    });
  }

  Future<void> _decide(Map<String, dynamic> c, bool approve) async {
    setState(() => _busy = true);
    final r = approve
        ? await widget.api.post('/hr/approvals/${c['id']}/approve', const {})
        : await widget.api.post('/hr/approvals/${c['id']}/deny', {
            'reason': _reason.text.trim(),
          });
    if (!mounted) return;
    if (!r.ok) {
      setState(() {
        _busy = false;
        _error = r.message;
      });
      return;
    }
    _reason.clear();
    await _load();
  }

  /// "Old → new", one line, from the request's current and value.
  static String _change(Map<String, dynamic> c) {
    String flat(Object? v) => v is Map
        ? [
            for (final e in v.values)
              if (e != null && '$e'.trim().isNotEmpty) '$e',
          ].join(', ')
        : '${v ?? ''}';
    final now = flat(c['current']);
    final next = flat(c['value']);
    return now.isEmpty ? next : '$now → $next';
  }

  Widget _approvalRow(BuildContext context, Map<String, dynamic> c) {
    final theme = Theme.of(context);
    final id = '${c['id']}';
    final denying = _denying == id;
    return Container(
      key: ValueKey('hr-approval-$id'),
      margin: const EdgeInsets.only(top: 8),
      padding: const EdgeInsets.fromLTRB(12, 10, 8, 10),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: theme.colorScheme.outlineVariant),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              const Tag('Change'),
              const SizedBox(width: 8),
              Expanded(
                child: Text.rich(
                  TextSpan(
                    children: [
                      TextSpan(
                        text: '${c['person'] ?? ''}',
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                      TextSpan(text: ' · ${c['summary'] ?? ''}'),
                    ],
                  ),
                ),
              ),
              IconButton.filledTonal(
                key: ValueKey('hr-approve-$id'),
                tooltip: 'Approve',
                onPressed: _busy ? null : () => _decide(c, true),
                icon: const Icon(Icons.check),
              ),
              const SizedBox(width: 4),
              IconButton.outlined(
                key: ValueKey('hr-deny-$id'),
                tooltip: 'Deny',
                onPressed: _busy
                    ? null
                    : () => setState(() => _denying = denying ? null : id),
                icon: const Icon(Icons.close),
              ),
            ],
          ),
          if (_change(c).isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Text(_change(c), style: theme.textTheme.bodySmall),
            ),
          if ((c['note'] as String?)?.isNotEmpty ?? false)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(
                '"${c['note']}"',
                style: theme.textTheme.bodySmall?.copyWith(
                  fontStyle: FontStyle.italic,
                ),
              ),
            ),
          if (denying) ...[
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    key: ValueKey('hr-deny-reason-$id'),
                    controller: _reason,
                    decoration: const InputDecoration(
                      labelText: 'Why not? (they will see this)',
                      border: OutlineInputBorder(),
                      isDense: true,
                    ),
                  ),
                ),
                const SizedBox(width: 8),
                FilledButton(
                  key: ValueKey('hr-deny-send-$id'),
                  style: FilledButton.styleFrom(
                    backgroundColor: theme.colorScheme.error,
                  ),
                  onPressed: _busy ? null : () => _decide(c, false),
                  child: const Text('Deny'),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final tasks = _tasks;
    // Nothing waiting and nothing wrong: no card at all.
    if (tasks == null ||
        (tasks.isEmpty && _approvals.isEmpty && _error == null)) {
      return const SizedBox.shrink();
    }
    final shown = [
      for (final t in tasks)
        if (_matches(t, _query)) t,
    ];
    final approvals = [
      for (final c in _approvals)
        if (_query.isEmpty ||
            '${c['person']} ${c['summary']}'.toLowerCase().contains(
              _query.toLowerCase(),
            ))
          c,
    ];
    final count = tasks.length + _approvals.length;
    return Card(
      key: const ValueKey('hr-my-tasks'),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              'Waiting on me · $count',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            if (_error != null) ...[
              const SizedBox(height: 8),
              ErrorNote(_error!),
            ],
            if (count > 1) ...[
              const SizedBox(height: 8),
              ListSearch(
                key: const ValueKey('hr-my-tasks-search'),
                hint: 'Search what is waiting',
                onChanged: (v) => setState(() => _query = v.trim()),
              ),
            ],
            // Approvals first: somebody else is waiting on them.
            for (final c in approvals) _approvalRow(context, c),
            for (final t in shown)
              _taskRow(
                context,
                t,
                formats: widget.formats,
                busy: _busy,
                // They are all mine: "For <me>" on every row says nothing.
                showAssignee: false,
                onPerson: t['person_id'] is String
                    ? () => DeepLinks.open(
                        DeepLink(
                          module: 'hr',
                          type: 'person',
                          id: t['person_id'] as String,
                        ),
                      )
                    : null,
                trailing: Tag(_kinds[t['kind']] ?? ''),
                onTick: (v) async {
                  setState(() => _busy = true);
                  final r = await widget.api.patch('/hr/tasks/${t['id']}', {
                    'done': v,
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
                },
              ),
          ],
        ),
      ),
    );
  }
}

/// The company's onboarding and offboarding lists: HR › Onboarding › Task
/// lists. The list, and in its place (contained, not a dialog) the form for
/// one step.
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
  List<Map<String, dynamic>>? _templates;
  AssignmentOptions _options = AssignmentOptions.none;
  List<Map<String, dynamic>> _people = const [];
  String? _error;
  String _query = '';

  /// The step open in the form: an empty map for a new one.
  Map<String, dynamic>? _editing;

  @override
  void initState() {
    super.initState();
    _load();
    widget.api.get('/hr/people/scope-options').then((r) {
      if (!mounted || !r.ok || r.data is! Map) return;
      setState(
        () => _options = AssignmentOptions.fromJson(
          Map<String, dynamic>.from(r.data as Map),
        ),
      );
    });
    widget.api.get('/hr/people', {'status': 'active', 'per_page': '200'}).then((
      r,
    ) {
      if (!mounted || !r.ok) return;
      setState(() => _people = _list(r.data));
    });
  }

  Future<void> _load() async {
    final r = await widget.api.get('/hr/task-templates');
    if (!mounted) return;
    setState(() {
      if (r.ok) {
        _templates = _list(r.data);
        _error = null;
      } else {
        _error = r.message;
      }
    });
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
        : 'due ${days.abs()} day${days.abs() == 1 ? '' : 's'} '
              '${days < 0 ? 'before' : 'after'} $anchor';
    String? roleName(Object? id) =>
        _options.roles.where((r) => r.id == id).firstOrNull?.name;
    final who = switch (t['assignee_type']) {
      'person' => 'the person',
      'manager' => 'their manager',
      'role' => roleName(t['assignee_role_id']) ?? 'a role',
      _ =>
        _people
                    .where((p) => p['id'] == t['assignee_user_id'])
                    .firstOrNull?['name']
                as String? ??
            'a named person',
    };
    final only = [
      if (t['company_id'] != null)
        _options.scopes
            .where((s) => s.id == t['company_id'])
            .firstOrNull
            ?.label,
      if (t['filter_franchise_id'] != null)
        _options.scopes
            .where((s) => s.id == t['filter_franchise_id'])
            .firstOrNull
            ?.label,
      if (t['filter_role_id'] != null) roleName(t['filter_role_id']),
      if (t['filter_hours_type'] == 'full_time') 'Full time',
      if (t['filter_hours_type'] == 'part_time') 'Part time',
    ].whereType<String>();
    return [
      'For $who',
      due,
      if (only.isNotEmpty) 'Only ${only.join(', ')}',
    ].join(' · ');
  }

  @override
  Widget build(BuildContext context) {
    final editing = _editing;
    if (editing != null) {
      return _TemplateForm(
        api: widget.api,
        template: editing,
        options: _options,
        people: _people,
        onDone: (changed) {
          setState(() => _editing = null);
          if (changed) _load();
        },
      );
    }
    final templates = _templates;
    if (templates == null) {
      return _error != null
          ? ErrorNote(_error!)
          : const Center(child: CircularProgressIndicator());
    }
    final theme = Theme.of(context);
    return Column(
      key: const ValueKey('tour-hr-task-lists'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Expanded(
              child: Text(
                'Copied onto a new hire when they accept their invitation, '
                'or onto anyone with Start on their record.',
                style: theme.textTheme.bodySmall,
              ),
            ),
            if (widget.canEdit)
              FilledButton.icon(
                key: const ValueKey('tour-hr-task-lists-add'),
                onPressed: () => setState(() => _editing = {}),
                icon: const Icon(Icons.add, size: 18),
                label: const Text('Add a step'),
              ),
          ],
        ),
        const SizedBox(height: 12),
        ListSearch(
          key: const ValueKey('hr-task-lists-search'),
          hint: 'Search steps',
          onChanged: (v) => setState(() => _query = v.trim()),
        ),
        if (_error != null) ...[const SizedBox(height: 8), ErrorNote(_error!)],
        for (final k in _kinds.entries) ...[
          const SizedBox(height: 16),
          Text(k.value, style: theme.textTheme.titleSmall),
          if (!templates.any((t) => t['kind'] == k.key))
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Text(
                'No ${k.value.toLowerCase()} steps yet.',
                style: theme.textTheme.bodySmall,
              ),
            ),
          for (final t in templates.where(
            (t) => t['kind'] == k.key && _matches(t, _query),
          ))
            ListTile(
              key: ValueKey('hr-template-${t['id']}'),
              dense: true,
              contentPadding: EdgeInsets.zero,
              title: Text(t['name'] as String? ?? ''),
              subtitle: Text(_describe(t)),
              trailing: t['is_active'] == false
                  ? const Tag('Off', warn: true)
                  : null,
              onTap: widget.canEdit ? () => setState(() => _editing = t) : null,
            ),
        ],
      ],
    );
  }
}

/// One step of a list: what, who, when, and who it is for.
class _TemplateForm extends StatefulWidget {
  const _TemplateForm({
    required this.api,
    required this.template,
    required this.options,
    required this.people,
    required this.onDone,
  });

  final ApiClient api;
  final Map<String, dynamic> template;
  final AssignmentOptions options;
  final List<Map<String, dynamic>> people;
  final ValueChanged<bool> onDone;

  @override
  State<_TemplateForm> createState() => _TemplateFormState();
}

class _TemplateFormState extends State<_TemplateForm> {
  late final Map<String, dynamic> t = widget.template;
  late String _kind = t['kind'] as String? ?? 'onboarding';
  late final _name = TextEditingController(text: t['name'] as String? ?? '');
  late final _details = TextEditingController(
    text: t['description'] as String? ?? '',
  );
  late String _assignee = t['assignee_type'] as String? ?? 'manager';
  late String? _roleId = t['assignee_role_id'] as String?;
  late String? _userId = t['assignee_user_id'] as String?;
  late final int? _offset = (t['due_offset_days'] as num?)?.toInt();
  late final _days = TextEditingController(
    text: _offset == null ? '' : '${_offset.abs()}',
  );
  late bool _before = (_offset ?? 0) < 0;
  late String _place =
      (t['filter_franchise_id'] ?? t['company_id']) as String? ?? '';
  late String _onlyRole = t['filter_role_id'] as String? ?? '';
  late String _hours = t['filter_hours_type'] as String? ?? '';
  bool _busy = false;
  bool _armed = false;
  String? _error;

  bool get _isNew => t['id'] == null;

  @override
  void dispose() {
    _name.dispose();
    _details.dispose();
    _days.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    final name = _name.text.trim();
    if (name.isEmpty) {
      setState(() => _error = 'Name the step.');
      return;
    }
    final days = int.tryParse(_days.text.trim());
    final place = widget.options.scopes
        .where((s) => s.id == _place)
        .firstOrNull;
    final body = {
      'kind': _kind,
      'name': name,
      'description': _details.text.trim().isEmpty ? null : _details.text.trim(),
      'assignee_type': _assignee,
      'assignee_role_id': _assignee == 'role' ? _roleId : null,
      'assignee_user_id': _assignee == 'user' ? _userId : null,
      'due_offset_days': days == null ? null : (_before ? -days : days),
      'company_id': place?.type == 'company' ? place!.id : null,
      'filter_franchise_id': place?.type == 'franchise' ? place!.id : null,
      'filter_role_id': _onlyRole.isEmpty ? null : _onlyRole,
      'filter_hours_type': _hours.isEmpty ? null : _hours,
    };
    setState(() {
      _busy = true;
      _error = null;
    });
    final r = _isNew
        ? await widget.api.post('/hr/task-templates', body)
        : await widget.api.patch('/hr/task-templates/${t['id']}', body);
    if (!mounted) return;
    if (!r.ok) {
      setState(() {
        _busy = false;
        _error = r.message;
      });
      return;
    }
    widget.onDone(true);
  }

  Future<void> _remove() async {
    setState(() => _busy = true);
    final r = await widget.api.delete('/hr/task-templates/${t['id']}');
    if (!mounted) return;
    if (!r.ok) {
      setState(() {
        _busy = false;
        _error = r.message;
      });
      return;
    }
    widget.onDone(true);
  }

  Widget _label(BuildContext context, String text) => Padding(
    padding: const EdgeInsets.only(top: 16, bottom: 6),
    child: Text(text, style: Theme.of(context).textTheme.labelLarge),
  );

  @override
  Widget build(BuildContext context) {
    final anchor = _kind == 'offboarding' ? 'the last day' : 'the start date';
    return Column(
      key: const ValueKey('hr-template-form'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        paneHeader(
          context,
          _isNew ? 'New step' : 'Edit step',
          showBack: true,
          onBack: _busy ? null : () => widget.onDone(false),
          backTooltip: 'Back to the task lists',
        ),
        if (_error != null) ErrorNote(_error!),
        _label(context, 'List'),
        SegmentedButton<String>(
          showSelectedIcon: false,
          segments: [
            for (final k in _kinds.entries)
              ButtonSegment(value: k.key, label: Text(k.value)),
          ],
          selected: {_kind},
          onSelectionChanged: (v) => setState(() => _kind = v.first),
        ),
        _label(context, 'Step'),
        TextField(
          key: const ValueKey('hr-template-name'),
          controller: _name,
          decoration: const InputDecoration(
            hintText: 'Order a uniform',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        TextField(
          controller: _details,
          minLines: 2,
          maxLines: 5,
          decoration: const InputDecoration(
            labelText: 'Details (optional)',
            border: OutlineInputBorder(),
          ),
        ),
        _label(context, 'Who does it'),
        SegmentedButton<String>(
          key: const ValueKey('hr-template-assignee'),
          showSelectedIcon: false,
          segments: const [
            ButtonSegment(value: 'person', label: Text('The person')),
            ButtonSegment(value: 'manager', label: Text('Their manager')),
            ButtonSegment(value: 'role', label: Text('A role')),
            ButtonSegment(value: 'user', label: Text('Someone')),
          ],
          selected: {_assignee},
          onSelectionChanged: (v) => setState(() => _assignee = v.first),
        ),
        if (_assignee == 'role') ...[
          const SizedBox(height: 8),
          SearchPickerField<String>(
            value: _roleId,
            label: 'Role',
            border: const OutlineInputBorder(),
            options: [
              for (final r in widget.options.roles)
                SearchOption(value: r.id, label: r.name),
            ],
            onChanged: (v) => setState(() => _roleId = v),
          ),
        ],
        if (_assignee == 'user') ...[
          const SizedBox(height: 8),
          SearchPickerField<String>(
            value: _userId,
            label: 'Person',
            border: const OutlineInputBorder(),
            options: [
              for (final p in widget.people)
                SearchOption(
                  value: p['id'] as String,
                  label: p['name'] as String? ?? '',
                ),
            ],
            onChanged: (v) => setState(() => _userId = v),
          ),
        ],
        _label(context, 'Due'),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            SizedBox(
              width: 90,
              child: TextField(
                key: const ValueKey('hr-template-days'),
                controller: _days,
                keyboardType: TextInputType.number,
                decoration: const InputDecoration(
                  labelText: 'Days',
                  border: OutlineInputBorder(),
                  isDense: true,
                ),
              ),
            ),
            SegmentedButton<bool>(
              showSelectedIcon: false,
              segments: const [
                ButtonSegment(value: true, label: Text('before')),
                ButtonSegment(value: false, label: Text('after')),
              ],
              selected: {_before},
              onSelectionChanged: (v) => setState(() => _before = v.first),
            ),
            Text(anchor),
          ],
        ),
        Padding(
          padding: const EdgeInsets.only(top: 4),
          child: Text(
            'Leave Days empty for no due date; 0 is due on $anchor.',
            style: Theme.of(context).textTheme.bodySmall,
          ),
        ),
        _label(context, 'Only for'),
        SearchPickerField<String>(
          key: const ValueKey('hr-template-place'),
          value: _place,
          label: 'Company · Branch',
          border: const OutlineInputBorder(),
          options: [
            const SearchOption(value: '', label: 'Every company and branch'),
            for (final s in widget.options.scopes)
              if (s.type != 'organization')
                SearchOption(value: s.id, label: s.label),
          ],
          onChanged: (v) => setState(() => _place = v ?? ''),
        ),
        const SizedBox(height: 8),
        SearchPickerField<String>(
          value: _onlyRole,
          label: 'Role',
          border: const OutlineInputBorder(),
          options: [
            const SearchOption(value: '', label: 'Every role'),
            for (final r in widget.options.roles)
              SearchOption(value: r.id, label: r.name),
          ],
          onChanged: (v) => setState(() => _onlyRole = v ?? ''),
        ),
        const SizedBox(height: 8),
        SegmentedButton<String>(
          showSelectedIcon: false,
          segments: const [
            ButtonSegment(value: '', label: Text('Any hours')),
            ButtonSegment(value: 'full_time', label: Text('Full time')),
            ButtonSegment(value: 'part_time', label: Text('Part time')),
          ],
          selected: {_hours},
          onSelectionChanged: (v) => setState(() => _hours = v.first),
        ),
        const SizedBox(height: 20),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            if (!_isNew)
              _armed
                  ? FilledButton(
                      key: const ValueKey('hr-template-remove'),
                      style: FilledButton.styleFrom(
                        backgroundColor: Theme.of(context).colorScheme.error,
                      ),
                      onPressed: _busy ? null : _remove,
                      child: const Text('Remove from the list?'),
                    )
                  : OutlinedButton(
                      key: const ValueKey('hr-template-remove'),
                      onPressed: _busy
                          ? null
                          : () => setState(() => _armed = true),
                      child: const Text('Remove'),
                    ),
            TextButton(
              onPressed: _busy ? null : () => widget.onDone(false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              key: const ValueKey('hr-template-save'),
              onPressed: _busy ? null : _save,
              child: Text(_isNew ? 'Add' : 'Save'),
            ),
          ],
        ),
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Text(
            'Steps already handed out stay as they are.',
            style: Theme.of(context).textTheme.bodySmall,
          ),
        ),
      ],
    );
  }
}

/// The open steps of one person's lists, for their record's Overview: the
/// first five, each opening the Onboarding section where they are ticked.
class HrOpenSteps extends StatefulWidget {
  const HrOpenSteps({
    super.key,
    required this.api,
    required this.personId,
    required this.formats,
    required this.onOpen,
    required this.nothingElse,
  });

  final ApiClient api;
  final String personId;
  final DisplayFormats formats;
  final VoidCallback onOpen;

  /// Nothing else is listed above: say so when there are no steps either.
  final bool nothingElse;

  @override
  State<HrOpenSteps> createState() => _HrOpenStepsState();
}

class _HrOpenStepsState extends State<HrOpenSteps> {
  List<Map<String, dynamic>>? _open;

  @override
  void initState() {
    super.initState();
    widget.api.get('/hr/people/${widget.personId}/tasks').then((r) {
      if (!mounted) return;
      setState(
        () => _open = [
          for (final t in r.ok ? _list(r.data) : const <Map<String, dynamic>>[])
            if (t['done'] != true) t,
        ],
      );
    });
  }

  @override
  Widget build(BuildContext context) {
    final open = _open;
    if (open == null) return const SizedBox.shrink();
    final theme = Theme.of(context);
    if (open.isEmpty) {
      return widget.nothingElse
          ? Padding(
              padding: const EdgeInsets.symmetric(vertical: 6),
              child: Text('Nothing waiting.', style: theme.textTheme.bodySmall),
            )
          : const SizedBox.shrink();
    }
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final t in open.take(5))
          InkWell(
            key: ValueKey('hr-open-step-${t['id']}'),
            onTap: widget.onOpen,
            child: Padding(
              padding: const EdgeInsets.symmetric(vertical: 6),
              child: Row(
                children: [
                  const Icon(Icons.check_box_outline_blank, size: 18),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      [
                        t['name'] as String? ?? '',
                        if ((t['assignee'] as Map?)?['name']
                            case final String who)
                          'For $who',
                      ].join(' · '),
                    ),
                  ),
                  if (t['overdue'] == true)
                    const Tag('Overdue', bad: true)
                  else if (_day(t['due_on'], widget.formats) case final due?)
                    Text(due, style: theme.textTheme.bodySmall),
                ],
              ),
            ),
          ),
        if (open.length > 5)
          TextButton(
            onPressed: widget.onOpen,
            child: Text('All ${open.length} steps'),
          ),
      ],
    );
  }
}
