import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/phone_numbers.dart';
import '../../widgets/placeholder_text.dart';
import '../customer_messages_screen.dart';

/// Field › Text templates (Eve 12-03, EzAI 01a23ca6, layout A): the job text
/// the tech gets from Send Job, and the customer's On the way and Running
/// late texts. Those two are the Customer messages rules themselves, not
/// copies: editing either place edits the one record.
class FieldTextTemplatesTab extends StatefulWidget {
  const FieldTextTemplatesTab({
    super.key,
    required this.api,
    required this.organizationId,
  });

  final ApiClient api;
  final String organizationId;

  @override
  State<FieldTextTemplatesTab> createState() => _FieldTextTemplatesTabState();
}

/// The chips under the job text: Workiz's list, then Eve's custom fields.
const jobTextFields = [
  ('Job Id', 'job_id'),
  ('Full Name', 'full_name'),
  ('First Name', 'first_name'),
  ('Last Name', 'last_name'),
  ('Company', 'company'),
  ('Phone', 'phone_number'),
  ('Client Email', 'client_email'),
  ('Job Type', 'job_type'),
  ('Job Date', 'job_date'),
  ('Appointment Time', 'appointment_time'),
  ('Job End Time', 'job_end_time'),
  ('Full Address', 'full_address'),
  ('Address', 'address'),
  ('City', 'city'),
  ('State', 'state'),
  ('Zip', 'zip'),
  ('Tech Assigned', 'tech_assigned'),
  ('Description', 'description'),
  ('Referral Company Name', 'referral_company_name'),
  ('System Type', 'system_type'),
  ('Real Wood Y/N', 'real_wood_y/n'),
  ('Inspection Report', 'inspection_report'),
  ('Pricing', 'pricing'),
  ('Time Frames', 'time_frames'),
];

const _key = 'field.job_text_template';

class _FieldTextTemplatesTabState extends State<FieldTextTemplatesTab> {
  final _job = PlaceholderTextController();
  Map<String, Map<String, dynamic>> _rules = {};
  List<(String, String)> _lines = [];
  bool _loading = true;
  bool _saving = false;

  Map<String, String> get _scope => {
    'scope_type': 'organization',
    'scope_id': widget.organizationId,
  };

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _job.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final [settings, rules, lines] = await Future.wait([
      widget.api.get('/settings', _scope),
      widget.api.get('/automations'),
      widget.api.get('/phone/numbers'),
    ]);
    if (!mounted) return;
    setState(() {
      _loading = false;
      for (final s in (settings.data as List? ?? const []).whereType<Map>()) {
        if (s['key'] == _key) _job.text = '${s['value'] ?? ''}';
      }
      _rules = {
        for (final r in (rules.data as List? ?? const [])
            .whereType<Map<String, dynamic>>())
          if (r['preset'] != null) r['preset'] as String: r,
      };
      _lines = [
        for (final row in (lines.data as List? ?? const [])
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

  Future<void> _saveJob() async {
    setState(() => _saving = true);
    final r = await widget.api.patch('/settings/$_key', {
      'value': _job.text,
    }, _scope);
    if (!mounted) return;
    setState(() => _saving = false);
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(r.ok ? 'Saved.' : r.message)));
  }

  Future<void> _resetJob() async {
    final r = await widget.api.delete('/settings/$_key', _scope);
    if (!mounted) return;
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.message)));
      return;
    }
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());
    final t = Theme.of(context).textTheme;
    Widget card(Widget child) => Card(
      margin: const EdgeInsets.only(bottom: 16),
      child: Padding(padding: const EdgeInsets.all(16), child: child),
    );

    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        card(
          Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text('Job text message', style: t.titleLarge),
                  ),
                  TextButton(
                    key: const ValueKey('job-text-reset'),
                    onPressed: _resetJob,
                    child: const Text('Reset to default'),
                  ),
                ],
              ),
              Text(
                'To the technician when you press Send Job on a job.',
                style: t.bodySmall,
              ),
              const SizedBox(height: 12),
              TextField(
                key: const ValueKey('job-text-body'),
                controller: _job,
                maxLines: 12,
                minLines: 6,
                decoration: const InputDecoration(
                  border: OutlineInputBorder(),
                ),
              ),
              const SizedBox(height: 8),
              Wrap(
                spacing: 6,
                runSpacing: 6,
                children: [
                  for (final (label, f) in jobTextFields)
                    ActionChip(
                      label: Text(label),
                      onPressed: () =>
                          setState(() => insertPlaceholder(_job, '{{$f}}')),
                    ),
                ],
              ),
              const SizedBox(height: 6),
              Text(
                'Tap a field to put it in. Any custom job field works by its name, e.g. {{system_type}}. A line whose fields are empty is left out.',
                style: t.bodySmall,
              ),
              const SizedBox(height: 16),
              FilledButton(
                key: const ValueKey('job-text-save'),
                onPressed: _saving ? null : _saveJob,
                child: const Text('Save'),
              ),
            ],
          ),
        ),
        for (final key in const ['on_the_way', 'running_late'])
          card(
            CustomerMessageEditor(
              key: ValueKey('text-template-$key-${_rules[key]?['id']}'),
              api: widget.api,
              preset: customerMessagePresets.firstWhere((p) => p.key == key),
              rule: _rules[key],
              lines: _lines,
              onSaved: _load,
            ),
          ),
      ],
    );
  }
}
