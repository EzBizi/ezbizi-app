import 'package:flutter/material.dart';

import '../core/api_client.dart';
import '../core/phone_numbers.dart';
import '../widgets/placeholder_text.dart';

/// A ready-made customer message: an ordinary org-wide rule made from a
/// template (Eve's request; Jose picked layout B, 2026-12-03).
class CustomerMessagePreset {
  const CustomerMessagePreset({
    required this.key,
    required this.title,
    required this.trigger,
    required this.email,
    required this.body,
    required this.timings,
    this.subject = '',
    this.fields = const [],
  });

  final String key, title, trigger, body, subject;
  final bool email;

  /// Label → (conditions, delay_minutes). The first is the default.
  final List<(String, List<Map<String, dynamic>>, int?)> timings;
  final List<String> fields;
}

const _jobFields = [
  'first_name',
  'company_name',
  'job_date',
  'arrival_window',
  'office_phone',
];

final customerMessagePresets = <CustomerMessagePreset>[
  const CustomerMessagePreset(
    key: 'booking_confirmation',
    title: 'Booking confirmation',
    trigger: 'job.scheduled',
    email: false,
    body:
        "Hi {{first_name}}, you're booked with {{company_name}} on {{job_date}}, {{arrival_window}}. Reply here with any questions.",
    timings: [('When a job is scheduled', [], null)],
    fields: _jobFields,
  ),
  const CustomerMessagePreset(
    key: 'appointment_reminder',
    title: 'Appointment reminder',
    trigger: 'job.starting_soon',
    email: false,
    body:
        'Reminder: {{company_name}} is coming {{job_date}}, {{arrival_window}}. Questions? Call {{office_phone}}.',
    timings: [
      (
        '1 day before the job starts',
        [
          {'field': 'hours_before', 'op': 'eq', 'value': 24},
        ],
        null,
      ),
      (
        '2 hours before the job starts',
        [
          {'field': 'hours_before', 'op': 'eq', 'value': 2},
        ],
        null,
      ),
    ],
    fields: _jobFields,
  ),
  const CustomerMessagePreset(
    key: 'on_the_way',
    title: 'Technician on the way',
    trigger: 'job.status_changed',
    email: false,
    body:
        "Hi {{first_name}}, this is {{tech_assigned}} from {{company_name}}. I'm on my way to you now.",
    timings: [
      (
        'When the job moves to On the way',
        [
          {'field': 'status', 'op': 'contains', 'value': 'on the way'},
        ],
        null,
      ),
    ],
    fields: [..._jobFields, 'tech_assigned'],
  ),
  // Eve 12-03 (01a23ca6): sent when the tech presses Running late.
  const CustomerMessagePreset(
    key: 'running_late',
    title: 'Technician running late',
    trigger: 'job.running_late',
    email: false,
    body:
        'Hi {{first_name}}, {{tech_assigned}} from {{company_name}} is running about {{late_value}} minutes late. Sorry for the wait!',
    timings: [('When the tech presses Running late', [], null)],
    fields: [..._jobFields, 'tech_assigned', 'late_value'],
  ),
  const CustomerMessagePreset(
    key: 'job_completed',
    title: 'Job completed, thank you',
    trigger: 'job.completed',
    email: false,
    body:
        'Thanks for choosing {{company_name}}, {{first_name}}! We appreciate your business.',
    timings: [('When a job is completed', [], null)],
    fields: _jobFields,
  ),
  const CustomerMessagePreset(
    key: 'review_request',
    title: 'Review request',
    trigger: 'job.completed',
    email: false,
    body:
        'How did we do, {{first_name}}? A quick review helps a lot: {{review_link}}',
    timings: [
      ('2 hours after the job is completed', [], 120),
      ('1 day after the job is completed', [], 1440),
    ],
    fields: [..._jobFields, 'review_link'],
  ),
  const CustomerMessagePreset(
    key: 'invoice_reminder',
    title: 'Invoice reminder',
    trigger: 'invoice.overdue',
    email: true,
    subject: 'Invoice {{number}} from {{company_name}} is past due',
    body:
        'Hi {{first_name}},\n\nInvoice {{number}} for {{amount}} is past due. Please reply to this email or call us to pay.\n\nThank you,\n{{company_name}}',
    timings: [('When an invoice is overdue', [], null)],
    fields: ['first_name', 'company_name', 'number', 'amount'],
  ),
];

/// The list of ready-made messages, each with its switch, and the chosen
/// one's editor beside it (below the list on a phone).
class CustomerMessagesScreen extends StatefulWidget {
  const CustomerMessagesScreen({super.key, required this.api});

  final ApiClient api;

  @override
  State<CustomerMessagesScreen> createState() => _CustomerMessagesScreenState();
}

class _CustomerMessagesScreenState extends State<CustomerMessagesScreen> {
  Map<String, Map<String, dynamic>> _rules = {};
  List<(String, String)> _lines = [];
  String? _error;
  bool _loading = true;
  int _selected = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final rules = await widget.api.get('/automations');
    final lines = await widget.api.get('/phone/numbers');
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (!rules.ok) {
        _error = rules.message;
        return;
      }
      _rules = {
        for (final r in (rules.data as List).whereType<Map<String, dynamic>>())
          if (r['preset'] != null) r['preset'] as String: r,
      };
      _lines = [
        if (lines.ok)
          for (final row
              in (lines.data as List? ?? const [])
                  .whereType<Map<String, dynamic>>())
            if (row['sms_outbound_allowed'] == true)
              (
                '${row['id']}',
                [
                  (row['label'] ?? '').toString(),
                  formatPhoneNumber('${row['e164'] ?? ''}'),
                ].where((p) => p.isNotEmpty).join(' · '),
              ),
      ];
    });
  }

  Future<void> _toggle(CustomerMessagePreset p, bool on) async {
    final rule = _rules[p.key];
    if (rule == null) {
      // Nothing to switch yet: the message is made by saving it once.
      setState(() => _selected = customerMessagePresets.indexOf(p));
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Check the message and press Save to switch it on.'),
        ),
      );
      return;
    }
    final r = await widget.api.patch('/automations/${rule['id']}', {
      'is_active': on,
    });
    if (!mounted) return;
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.message)));
      return;
    }
    setState(() => rule['is_active'] = on);
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_error != null) return Center(child: Text(_error!));

    final wide = MediaQuery.sizeOf(context).width > 800;
    final preset = customerMessagePresets[_selected];
    final editor = CustomerMessageEditor(
      key: ValueKey(preset.key),
      api: widget.api,
      preset: preset,
      rule: _rules[preset.key],
      lines: _lines,
      onSaved: _load,
    );
    final list = [
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Ready-made texts and emails your customers get on job events. Switch one on, edit the wording, done.',
              style: t.bodyMedium,
            ),
          ],
        ),
      ),
      for (final (i, p) in customerMessagePresets.indexed)
        ListTile(
          key: ValueKey('customer-message-${p.key}'),
          selected: i == _selected,
          title: Text(p.title),
          subtitle: Text(
            '${p.timings.first.$1} · ${p.email ? 'Email' : 'Text'}',
          ),
          onTap: () => setState(() => _selected = i),
          trailing: Switch(
            key: ValueKey('customer-message-switch-${p.key}'),
            value: _rules[p.key]?['is_active'] == true,
            onChanged: (on) => _toggle(p, on),
          ),
        ),
    ];

    if (!wide) {
      return ListView(
        children: [
          ...list,
          const Divider(),
          Padding(padding: const EdgeInsets.all(16), child: editor),
        ],
      );
    }
    return Row(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SizedBox(width: 460, child: ListView(children: list)),
        const VerticalDivider(width: 1),
        Expanded(
          child: ListView(
            padding: const EdgeInsets.all(24),
            children: [editor],
          ),
        ),
      ],
    );
  }
}

class CustomerMessageEditor extends StatefulWidget {
  const CustomerMessageEditor({
    super.key,
    required this.api,
    required this.preset,
    required this.rule,
    required this.lines,
    required this.onSaved,
  });

  final ApiClient api;
  final CustomerMessagePreset preset;
  final Map<String, dynamic>? rule;
  final List<(String, String)> lines;
  final Future<void> Function() onSaved;

  @override
  State<CustomerMessageEditor> createState() => _CustomerMessageEditorState();
}

class _CustomerMessageEditorState extends State<CustomerMessageEditor> {
  late final _body = PlaceholderTextController(text: widget.preset.body);
  late final _subject = PlaceholderTextController(text: widget.preset.subject);
  late int _timing = 0;
  String? _line;
  bool _saving = false;

  CustomerMessagePreset get p => widget.preset;

  @override
  void initState() {
    super.initState();
    _line = widget.lines.isEmpty ? null : widget.lines.first.$1;
    if (widget.rule != null) _loadRule();
  }

  Future<void> _loadRule() async {
    final r = await widget.api.get('/automations/${widget.rule!['id']}');
    if (!mounted || !r.ok) return;
    final data = r.data as Map<String, dynamic>;
    final action = ((data['actions'] as List?) ?? const [])
        .whereType<Map<String, dynamic>>()
        .firstOrNull;
    final cond = '${data['conditions']}';
    setState(() {
      _body.text = '${action?['body'] ?? p.body}';
      _subject.text = '${action?['subject'] ?? p.subject}';
      _line = (action?['number_id'] as String?) ?? _line;
      final i = p.timings.indexWhere(
        (tm) =>
            tm.$3 == data['delay_minutes'] &&
            (tm.$2.isEmpty || cond.contains('${tm.$2.first['value']}')),
      );
      _timing = i < 0 ? 0 : i;
    });
  }

  Future<void> _save() async {
    if (!p.email && _line == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'No phone line can send texts yet. Set one up in Phone first.',
          ),
        ),
      );
      return;
    }
    final timing = p.timings[_timing];
    final body = <String, dynamic>{
      'conditions': {'all': timing.$2},
      'delay_minutes': timing.$3,
      'actions': [
        p.email
            ? {
                'type': 'email.send',
                'to_field': 'customer:',
                'subject': _subject.text,
                'body': _body.text,
              }
            : {
                'type': 'sms.send',
                'number_id': _line,
                'to': 'customer:',
                'body': _body.text,
              },
      ],
      'confirm_no_conditions': true,
    };
    setState(() => _saving = true);
    final rule = widget.rule;
    final r = rule == null
        ? await widget.api.post('/automations', {
            ...body,
            'name': 'Customer message: ${p.title}',
            'preset': p.key,
            'trigger_key': p.trigger,
            'scope_type': null,
            'scope_id': null,
            'is_active': true,
          })
        : await widget.api.patch('/automations/${rule['id']}', {
            ...body,
            'is_active': rule['is_active'] == true,
          });
    if (!mounted) return;
    setState(() => _saving = false);
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(r.ok ? 'Saved.' : r.message)));
    if (r.ok) await widget.onSaved();
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Expanded(child: Text(p.title, style: t.titleLarge)),
            TextButton(
              key: ValueKey('customer-message-reset-${p.key}'),
              onPressed: () => setState(() {
                _body.text = p.body;
                _subject.text = p.subject;
              }),
              child: const Text('Reset to default'),
            ),
          ],
        ),
        const SizedBox(height: 16),
        DropdownMenu<int>(
          enableFilter: true,
          requestFocusOnTap: true,
          key: const ValueKey('customer-message-timing'),
          label: const Text('Send'),
          initialSelection: _timing,
          width: 420,
          enabled: p.timings.length > 1,
          onSelected: (i) => setState(() => _timing = i ?? 0),
          dropdownMenuEntries: [
            for (final (i, tm) in p.timings.indexed)
              DropdownMenuEntry(value: i, label: tm.$1),
          ],
        ),
        const SizedBox(height: 16),
        if (p.email) ...[
          TextField(
            controller: _subject,
            decoration: const InputDecoration(
              labelText: 'Subject',
              border: OutlineInputBorder(),
            ),
          ),
        ] else
          DropdownMenu<String>(
            enableFilter: true,
            requestFocusOnTap: true,
            key: ValueKey('customer-message-line-$_line'),
            label: const Text('Send from'),
            initialSelection: _line,
            width: 420,
            onSelected: (v) => setState(() => _line = v),
            dropdownMenuEntries: [
              for (final (id, label) in widget.lines)
                DropdownMenuEntry(value: id, label: label),
            ],
          ),
        const SizedBox(height: 16),
        TextField(
          key: const ValueKey('customer-message-body'),
          controller: _body,
          maxLines: p.email ? 8 : 4,
          onChanged: (_) => setState(() {}),
          decoration: const InputDecoration(
            labelText: 'Message',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        Wrap(
          spacing: 6,
          runSpacing: 6,
          children: [
            for (final f in p.fields)
              ActionChip(
                label: Text('{{$f}}'),
                onPressed: () =>
                    setState(() => insertPlaceholder(_body, '{{$f}}')),
              ),
          ],
        ),
        const SizedBox(height: 16),
        Text(
          'Goes to the customer on the ${p.email ? 'email' : 'phone number'} on file.',
          style: t.bodySmall,
        ),
        const SizedBox(height: 24),
        FilledButton(
          key: const ValueKey('customer-message-save'),
          onPressed: _saving ? null : _save,
          child: Text(widget.rule == null ? 'Save and switch on' : 'Save'),
        ),
      ],
    );
  }
}
