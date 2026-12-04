import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../widgets/search_picker.dart';

/// Which Dashboard layout a role starts its people on (server b693014c5).
/// Saved on its own: PATCH roles/{id} with `dashboard_template` only.
class RoleDashboardTemplate extends StatefulWidget {
  const RoleDashboardTemplate({
    super.key,
    required this.api,
    required this.roleId,
    required this.value,
    required this.writable,
    required this.onSaved,
  });

  final ApiClient api;
  final String roleId;

  /// owner, office, field, sales, people, or null for the standard layout.
  final String? value;
  final bool writable;
  final VoidCallback onSaved;

  static const labels = {
    '': 'Standard layout',
    'owner': 'Whole business',
    'office': 'Office and dispatch',
    'field': 'Field operations',
    'sales': 'Sales and marketing',
    'people': 'People',
  };

  /// The role rows' `dashboard_template`, by role id.
  static Map<String, String?> from(Object? data) => {
    if (data is List)
      for (final r in data)
        if (r is Map && r['id'] != null)
          '${r['id']}': r['dashboard_template'] is String
              ? r['dashboard_template'] as String
              : null,
  };

  @override
  State<RoleDashboardTemplate> createState() => _RoleDashboardTemplateState();
}

class _RoleDashboardTemplateState extends State<RoleDashboardTemplate> {
  late String _value = widget.value ?? '';
  bool _busy = false;
  String? _error;

  Future<void> _save(String? picked) async {
    final next = picked ?? '';
    if (next == _value) return;
    final before = _value;
    setState(() {
      _value = next;
      _busy = true;
      _error = null;
    });
    final r = await widget.api.patch('/roles/${widget.roleId}', {
      'dashboard_template': next.isEmpty ? null : next,
    });
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (!r.ok) {
        _value = before;
        _error = r.reason;
      }
    });
    if (r.ok) widget.onSaved();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SearchPickerField<String>(
          key: const ValueKey('role-dashboard-template'),
          value: _value,
          label: 'Dashboard template',
          isDense: true,
          border: const OutlineInputBorder(),
          options: [
            for (final e in RoleDashboardTemplate.labels.entries)
              SearchOption(value: e.key, label: e.value),
          ],
          onChanged: widget.writable && !_busy ? _save : null,
        ),
        const SizedBox(height: 4),
        Text(
          'What people with this role see on the Dashboard until they '
          'arrange their own.',
          style: theme.textTheme.bodySmall,
        ),
        if (_error != null)
          Text(
            _error!,
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.error,
            ),
          ),
      ],
    );
  }
}
