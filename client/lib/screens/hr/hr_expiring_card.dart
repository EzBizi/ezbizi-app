import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/deep_links.dart';
import '../../core/timestamps.dart';
import '../../widgets/error_note.dart';
import '../../widgets/list_search.dart';
import '../../widgets/tag.dart';

/// HR dashboard › Expiring soon (BambooHR review #3): licences and
/// certifications that run out in the next 30, 60 or 90 days, and those
/// already lapsed, from `GET /hr/expiring`. A row opens the person's record.
class HrExpiringCard extends StatefulWidget {
  const HrExpiringCard({super.key, required this.api, required this.formats});

  final ApiClient api;
  final DisplayFormats formats;

  @override
  State<HrExpiringCard> createState() => _HrExpiringCardState();
}

class _HrExpiringCardState extends State<HrExpiringCard> {
  int _days = 30;
  List<Map<String, dynamic>>? _rows;
  String? _error;
  String _query = '';
  int _request = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final request = ++_request;
    final r = await widget.api.get('/hr/expiring', {'days': '$_days'});
    if (!mounted || request != _request) return;
    setState(() {
      _rows = [
        for (final row in (r.ok ? r.data as List? : null) ?? const [])
          if (row is Map) Map<String, dynamic>.from(row),
      ];
      _error = r.ok ? null : r.message;
    });
  }

  String _date(Object? iso) {
    final at = iso is String ? DateTime.tryParse(iso) : null;
    return at == null ? '' : widget.formats.formatDate(at);
  }

  Widget _row(BuildContext context, Map<String, dynamic> row) {
    final left = (row['days_left'] as num?)?.toInt() ?? 0;
    final lapsed = row['state'] == 'lapsed' || left < 0;
    return ListTile(
      key: ValueKey('hr-expiring-${row['user_id']}-${row['certification']}'),
      contentPadding: EdgeInsets.zero,
      leading: Icon(
        lapsed ? Icons.error_outline : Icons.badge_outlined,
        color: lapsed ? Theme.of(context).colorScheme.error : null,
      ),
      title: Text(
        '${row['name'] ?? ''}',
        style: const TextStyle(fontWeight: FontWeight.w700),
      ),
      subtitle: Text(
        [
          '${row['certification'] ?? ''}',
          _date(row['date']),
        ].where((s) => s.isNotEmpty).join(' · '),
      ),
      trailing: Tag(
        lapsed
            ? (left == 0 ? 'Lapsed today' : 'Lapsed ${-left} d ago')
            : left == 0
            ? 'Today'
            : 'In $left d',
        bad: lapsed,
        warn: !lapsed && left <= 14,
      ),
      onTap: () => DeepLinks.open(
        DeepLink(module: 'hr', type: 'person', id: '${row['user_id']}'),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final rows = _rows;
    final shown = [
      for (final row in rows ?? const <Map<String, dynamic>>[])
        if (_query.isEmpty ||
            '${row['name']} ${row['certification']}'.toLowerCase().contains(
              _query.toLowerCase(),
            ))
          row,
    ];
    return Card(
      key: const ValueKey('hr-expiring'),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Wrap(
              spacing: 8,
              runSpacing: 8,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                Text(
                  rows == null || rows.isEmpty
                      ? 'Expiring soon'
                      : 'Expiring soon · ${rows.length}',
                  style: theme.textTheme.titleMedium,
                ),
                for (final d in const [30, 60, 90])
                  ChoiceChip(
                    key: ValueKey('hr-expiring-$d'),
                    showCheckmark: false,
                    label: Text('$d days'),
                    selected: _days == d,
                    onSelected: (_) {
                      setState(() => _days = d);
                      _load();
                    },
                  ),
              ],
            ),
            if (_error != null) ...[
              const SizedBox(height: 8),
              ErrorNote(_error!),
            ],
            if ((rows?.length ?? 0) > 5) ...[
              const SizedBox(height: 8),
              ListSearch(
                hint: 'Search people or certifications',
                onChanged: (v) => setState(() => _query = v.trim()),
              ),
            ],
            const SizedBox(height: 4),
            if (rows == null)
              const Padding(
                padding: EdgeInsets.all(12),
                child: Center(child: CircularProgressIndicator()),
              )
            else if (rows.isEmpty && _error == null)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 8),
                child: Text(
                  'Nothing expires in the next $_days days, and nothing has '
                  'lapsed.',
                  style: theme.textTheme.bodyMedium,
                ),
              ),
            for (final row in shown) _row(context, row),
          ],
        ),
      ),
    );
  }
}
