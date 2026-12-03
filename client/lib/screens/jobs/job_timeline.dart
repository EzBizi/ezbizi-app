import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/timestamps.dart';
import '../../widgets/error_note.dart';
import '../../widgets/list_search.dart';
import '../../widgets/search_picker.dart';

/// Workiz's job Timeline (Eve, 2026-12-03): everything that happened on the
/// job, newest first: notes, texts and calls with the client, status
/// changes, payments. A kind filter and a search, as Workiz's "All (n)".
class JobTimeline extends StatefulWidget {
  const JobTimeline({
    super.key,
    required this.api,
    required this.jobId,
    this.onAddNote,
    this.onMessageClient,
  });

  final ApiClient api;
  final String jobId;
  final VoidCallback? onAddNote;
  final VoidCallback? onMessageClient;

  @override
  State<JobTimeline> createState() => _JobTimelineState();
}

class _JobTimelineState extends State<JobTimeline> {
  List<Map<String, dynamic>>? _rows;
  String? _error;
  String _kind = 'all';
  String _q = '';

  static const _kinds = {
    'all': 'All',
    'note': 'Notes',
    'text': 'Texts',
    'call': 'Calls',
    'change': 'Changes',
    'payment': 'Payments',
  };

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/jobs/${widget.jobId}/timeline');
    if (!mounted) return;
    setState(() {
      _error = r.ok ? null : r.reason;
      _rows = [
        for (final e in (r.ok && r.data is List ? r.data as List : const []))
          if (e is Map) Map<String, dynamic>.from(e),
      ];
    });
  }

  IconData _icon(Map<String, dynamic> e) => switch (e['kind']) {
    'note' => Icons.sticky_note_2_outlined,
    'text' => Icons.sms_outlined,
    'call' =>
      e['direction'] == 'inbound' ? Icons.call_received : Icons.call_made,
    'payment' => Icons.payments_outlined,
    _ => Icons.history,
  };

  String _when(Object? iso) {
    final at = DateTime.tryParse('${iso ?? ''}');
    return at == null ? '' : formatAgo(at.toLocal());
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final rows = _rows;
    final shown = [
      for (final e in rows ?? const <Map<String, dynamic>>[])
        if ((_kind == 'all' || e['kind'] == _kind) &&
            (_q.isEmpty ||
                '${e['text']} ${e['who']}'.toLowerCase().contains(
                  _q.toLowerCase(),
                )))
          e,
    ];
    return Column(
      key: const Key('job-timeline'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            SizedBox(
              width: 170,
              child: SearchPickerField<String>(
                key: const Key('job-timeline-kind'),
                value: _kind,
                label: 'Show',
                isDense: true,
                options: [
                  for (final MapEntry(:key, :value) in _kinds.entries)
                    SearchOption(
                      value: key,
                      label: key == 'all'
                          ? '$value (${rows?.length ?? 0})'
                          : value,
                    ),
                ],
                onChanged: (v) => setState(() => _kind = v ?? 'all'),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: ListSearch(
                key: const Key('job-timeline-search'),
                hint: 'Search the timeline',
                width: double.infinity,
                onChanged: (v) => setState(() => _q = v.trim()),
              ),
            ),
          ],
        ),
        if (widget.onAddNote != null || widget.onMessageClient != null)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 6),
            child: Wrap(
              spacing: 4,
              children: [
                if (widget.onAddNote != null)
                  TextButton(
                    key: const Key('job-timeline-add-note'),
                    onPressed: widget.onAddNote,
                    child: const Text('Add note'),
                  ),
                if (widget.onMessageClient != null)
                  TextButton(
                    key: const Key('job-timeline-message'),
                    onPressed: widget.onMessageClient,
                    child: const Text('Message client'),
                  ),
              ],
            ),
          ),
        if (_error != null) ErrorNote(_error!),
        if (rows == null)
          const Padding(
            padding: EdgeInsets.all(24),
            child: Center(child: CircularProgressIndicator()),
          )
        else if (shown.isEmpty)
          Padding(
            padding: const EdgeInsets.all(16),
            child: Text(
              rows.isEmpty
                  ? 'Nothing has happened on this job yet.'
                  : 'No match.',
              style: theme.textTheme.bodySmall,
            ),
          )
        else
          for (final (i, e) in shown.indexed)
            ListTile(
              key: ValueKey('job-timeline-$i'),
              contentPadding: EdgeInsets.zero,
              dense: true,
              leading: Icon(_icon(e), size: 20),
              title: Text.rich(
                TextSpan(
                  children: [
                    TextSpan(
                      text:
                          '${e['who'] ?? (e['kind'] == 'text' || e['kind'] == 'call' ? 'Us' : 'EzBizi')}',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                    TextSpan(
                      text: '  ${_when(e['at'])}',
                      style: theme.textTheme.bodySmall,
                    ),
                  ],
                ),
              ),
              subtitle: Text(
                [
                  '${e['text'] ?? ''}',
                  if (e['seconds'] is int && (e['seconds'] as int) > 0)
                    '${(e['seconds'] as int) ~/ 60}:${((e['seconds'] as int) % 60).toString().padLeft(2, '0')}',
                ].join(' · '),
                maxLines: 4,
                overflow: TextOverflow.ellipsis,
              ),
            ),
      ],
    );
  }
}
