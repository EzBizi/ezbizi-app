import 'package:flutter/material.dart';

import '../../core/staff_session.dart';
import '../../widgets/async_body.dart';
import '../../widgets/list_search.dart';

/// Development › Chat reports: chat messages people reported, every
/// organization's, unreviewed first (App Review guideline 1.2, 2026-11-28).
/// Read one, deal with it, mark it reviewed.
class ChatReportsScreen extends StatefulWidget {
  const ChatReportsScreen({super.key, required this.staff});

  final StaffSession staff;

  @override
  State<ChatReportsScreen> createState() => _ChatReportsScreenState();
}

class _ChatReportsScreenState extends State<ChatReportsScreen> {
  bool _loading = true;
  String? _error;
  List<Map<String, dynamic>> _rows = [];
  String _query = '';

  /// Every report whose visible text holds the search (200 rows, read here).
  List<Map<String, dynamic>> get _shown {
    final q = _query.trim().toLowerCase();
    if (q.isEmpty) return _rows;
    return _rows
        .where(
          (r) => [
            r['organization'],
            r['sender'],
            r['reporter'],
            r['reason'],
            r['body'],
            r['note'],
          ].whereType<Object>().join(' ').toLowerCase().contains(q),
        )
        .toList();
  }

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = _rows.isEmpty;
      _error = null;
    });
    final response = await widget.staff.api.get('/staff/chat-reports');
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (!response.ok) {
        _error = response.message;
        return;
      }
      final data = response.body['data'];
      _rows = data is List
          ? data.whereType<Map<String, dynamic>>().toList()
          : [];
    });
  }

  Future<void> _review(String id) async {
    final response = await widget.staff.api.post(
      '/staff/chat-reports/$id/review',
      {},
    );
    if (!mounted) return;
    if (!response.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(response.message)));
    }
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final rows = _shown;
    return AsyncBody(
      loading: _loading,
      error: _error,
      onRetry: _load,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 0),
            child: SizedBox(
              width: 240,
              child: ListSearch(
                key: const Key('chat-reports-search'),
                hint: 'Find a report',
                onChanged: (v) => setState(() => _query = v),
              ),
            ),
          ),
          Expanded(child: _list(theme, rows)),
        ],
      ),
    );
  }

  Widget _list(ThemeData theme, List<Map<String, dynamic>> rows) {
    return rows.isEmpty
        ? Center(
            child: Text(
              _rows.isEmpty
                  ? 'No chat messages have been reported.'
                  : 'No report matches.',
            ),
          )
        : ListView.separated(
            padding: const EdgeInsets.all(16),
            itemCount: rows.length,
            separatorBuilder: (_, _) => const SizedBox(height: 8),
            itemBuilder: (context, i) {
              final r = rows[i];
              final reviewed = r['reviewed_at'] != null;
              final note = '${r['note'] ?? ''}'.trim();
              return Card(
                child: ListTile(
                  title: Text(
                    '${r['organization'] ?? '—'} · ${r['sender'] ?? 'Former colleague'} '
                    '(${r['reason']})',
                  ),
                  subtitle: Text(
                    [
                      '"${r['body'] ?? ''}"',
                      if (note.isNotEmpty) 'Note: $note',
                      'Reported by ${r['reporter'] ?? 'a former colleague'} · '
                          '${'${r['created_at'] ?? ''}'.split('T').first}',
                    ].join('\n'),
                  ),
                  isThreeLine: true,
                  trailing: reviewed
                      ? Text(
                          'Reviewed',
                          style: theme.textTheme.labelMedium?.copyWith(
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                        )
                      : OutlinedButton(
                          onPressed: () => _review('${r['id']}'),
                          child: const Text('Mark reviewed'),
                        ),
                ),
              );
            },
          );
  }
}
