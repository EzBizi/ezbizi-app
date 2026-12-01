import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/timestamps.dart';
import '../../widgets/error_note.dart';
import '../../widgets/list_search.dart';
import '../../widgets/side_panel.dart';
import '../../widgets/tag.dart';

/// My Info › Request a change (BambooHR review #7, design 218): what
/// somebody cannot edit on their own record goes to their manager (or HR)
/// for approval. Drawn in place of the section, with a back arrow, not as a
/// dialog. Their requests and where each one stands are listed below the form.
class RequestChangePane extends StatefulWidget {
  const RequestChangePane({
    super.key,
    required this.api,
    required this.formats,
    required this.onDone,
  });

  final ApiClient api;
  final DisplayFormats formats;

  /// Back to the record; true when a request was sent.
  final ValueChanged<bool> onDone;

  @override
  State<RequestChangePane> createState() => _RequestChangePaneState();
}

const _kinds = {
  'address': ('Address', Icons.home_outlined),
  'legal_name': ('Legal name', Icons.badge_outlined),
  'emergency_contact': ('Emergency contact', Icons.contact_phone_outlined),
  'bank_account': ('Bank account', Icons.account_balance_outlined),
  'other': ('Something else', Icons.edit_note_outlined),
};

/// The boxes each kind asks for: (value key, label, required).
const _fields = {
  'address': [
    ('address_line1', 'Street', true),
    ('address_line2', 'Apartment, suite (optional)', false),
    ('city', 'City', false),
    ('state', 'State', false),
    ('postal_code', 'ZIP code', false),
  ],
  'legal_name': [
    ('first_name', 'First name', true),
    ('middle_name', 'Middle name (optional)', false),
    ('last_name', 'Last name', true),
  ],
  'emergency_contact': [
    ('name', 'Name', true),
    ('relationship', 'Relationship (optional)', false),
    ('phone', 'Phone (optional)', false),
  ],
  'bank_account': [
    ('bank', 'Bank (optional)', false),
    ('routing', 'Routing number', true),
    ('account', 'Account number', true),
  ],
  'other': [('text', 'What should change?', true)],
};

class _RequestChangePaneState extends State<RequestChangePane> {
  String _kind = 'address';
  final Map<String, TextEditingController> _boxes = {};
  final _note = TextEditingController();
  bool _sending = false;
  String? _error;
  String? _sent;
  List<Map<String, dynamic>>? _mine;
  String _query = '';

  TextEditingController _box(String key) =>
      _boxes.putIfAbsent('$_kind.$key', TextEditingController.new);

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    for (final c in _boxes.values) {
      c.dispose();
    }
    _note.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/me/hr-changes');
    if (!mounted) return;
    setState(
      () => _mine = [
        for (final row in (r.ok ? r.data as List? : null) ?? const [])
          if (row is Map) Map<String, dynamic>.from(row),
      ],
    );
  }

  Future<void> _send() async {
    final fields = _fields[_kind]!;
    for (final (key, label, required) in fields) {
      if (required && _box(key).text.trim().isEmpty) {
        setState(() => _error = 'Fill in $label.');
        return;
      }
    }
    setState(() {
      _sending = true;
      _error = null;
    });
    final r = await widget.api.post('/me/hr-changes', {
      'kind': _kind,
      'value': {
        for (final (key, _, _) in fields)
          if (_box(key).text.trim().isNotEmpty) key: _box(key).text.trim(),
      },
      if (_note.text.trim().isNotEmpty) 'note': _note.text.trim(),
    });
    if (!mounted) return;
    if (!r.ok) {
      setState(() {
        _sending = false;
        _error = r.message;
      });
      return;
    }
    final approver = ((r.data as Map?)?['approver'] as Map?)?['name'];
    for (final (key, _, _) in fields) {
      _box(key).clear();
    }
    _note.clear();
    setState(() {
      _sending = false;
      _sent = approver == null ? 'Sent to HR.' : 'Sent to $approver.';
    });
    await _load();
  }

  String? _when(Object? iso) {
    final at = iso is String ? DateTime.tryParse(iso) : null;
    return at == null ? null : widget.formats.formatDate(at.toLocal());
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final mine = _mine;
    final shown = [
      for (final row in mine ?? const <Map<String, dynamic>>[])
        if (_query.isEmpty ||
            '${row['summary']} ${_kinds[row['kind']]?.$1 ?? ''}'
                .toLowerCase()
                .contains(_query.toLowerCase()))
          row,
    ];
    return Column(
      key: const ValueKey('hr-request-change'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        paneHeader(
          context,
          'Request a change',
          showBack: true,
          onBack: _sending ? null : () => widget.onDone(_sent != null),
          backTooltip: 'Back to your record',
        ),
        Text(
          'Your manager or HR checks it, and your record changes when they '
          'approve it.',
          style: theme.textTheme.bodySmall,
        ),
        const SizedBox(height: 16),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            for (final MapEntry(key: k, value: (label, icon)) in _kinds.entries)
              ChoiceChip(
                key: ValueKey('hr-change-kind-$k'),
                avatar: Icon(icon, size: 18),
                showCheckmark: false,
                label: Text(label),
                selected: _kind == k,
                onSelected: (_) => setState(() {
                  _kind = k;
                  _error = null;
                  _sent = null;
                }),
              ),
          ],
        ),
        const SizedBox(height: 16),
        for (final (key, label, _) in _fields[_kind]!) ...[
          TextField(
            key: ValueKey('hr-change-$key'),
            controller: _box(key),
            minLines: key == 'text' ? 3 : 1,
            maxLines: key == 'text' ? 6 : 1,
            obscureText: key == 'account',
            decoration: InputDecoration(
              labelText: label,
              border: const OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 10),
        ],
        TextField(
          controller: _note,
          decoration: const InputDecoration(
            labelText: 'Note for whoever approves it (optional)',
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 12),
        if (_error != null) ...[ErrorNote(_error!), const SizedBox(height: 8)],
        Wrap(
          spacing: 12,
          runSpacing: 8,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            FilledButton.icon(
              key: const ValueKey('hr-change-send'),
              style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
              onPressed: _sending ? null : _send,
              icon: const Icon(Icons.send_outlined),
              label: const Text('Send for approval'),
            ),
            if (_sent != null)
              Text(
                _sent!,
                key: const ValueKey('hr-change-sent'),
                style: theme.textTheme.bodyMedium?.copyWith(
                  fontWeight: FontWeight.w700,
                ),
              ),
          ],
        ),
        const SizedBox(height: 28),
        Text(
          'Your requests',
          style: theme.textTheme.titleMedium?.copyWith(
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: 8),
        if (mine == null)
          const Padding(
            padding: EdgeInsets.all(12),
            child: Center(child: CircularProgressIndicator()),
          )
        else if (mine.isEmpty)
          Text('None yet.', style: theme.textTheme.bodySmall)
        else ...[
          if (mine.length > 3) ...[
            ListSearch(
              hint: 'Search your requests',
              onChanged: (v) => setState(() => _query = v.trim()),
            ),
            const SizedBox(height: 8),
          ],
          for (final row in shown)
            Card(
              key: ValueKey('hr-change-row-${row['id']}'),
              margin: const EdgeInsets.only(bottom: 8),
              child: ListTile(
                leading: Icon(_kinds[row['kind']]?.$2 ?? Icons.edit_note),
                title: Text('${row['summary'] ?? _kinds[row['kind']]?.$1}'),
                subtitle: Text(
                  [
                    if (row['status'] == 'pending')
                      (row['approver'] as Map?)?['name'] == null
                          ? 'With HR'
                          : 'With ${(row['approver'] as Map)['name']}',
                    if (row['status'] == 'denied' && row['deny_reason'] != null)
                      '${row['deny_reason']}',
                    ?_when(row['decided_at'] ?? row['submitted_at']),
                  ].join(' · '),
                ),
                trailing: Tag(
                  switch (row['status']) {
                    'approved' => 'Approved',
                    'denied' => 'Not approved',
                    _ => 'Waiting',
                  },
                  good: row['status'] == 'approved',
                  bad: row['status'] == 'denied',
                  warn: row['status'] == 'pending',
                ),
              ),
            ),
        ],
      ],
    );
  }
}
