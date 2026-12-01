import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../widgets/list_search.dart';
import '../../widgets/status_pill.dart';

/// One whole-fleet list under Inventory › Fleet (design 218, Jose approved
/// 2026-12-02): Assignments or Service across every vehicle in view. Server
/// search and paging (`GET /fleet/assignments`, `/fleet/service`); a row opens
/// its vehicle in the register.
class FleetWideList extends StatefulWidget {
  const FleetWideList.assignments({
    super.key,
    required this.api,
    required this.session,
    required this.onOpenVehicle,
  }) : kind = 'assignments';

  const FleetWideList.service({
    super.key,
    required this.api,
    required this.session,
    required this.onOpenVehicle,
  }) : kind = 'service';

  final ApiClient api;
  final Session session;
  final String kind;
  final ValueChanged<Map<String, dynamic>> onOpenVehicle;

  @override
  State<FleetWideList> createState() => _FleetWideListState();
}

class _FleetWideListState extends State<FleetWideList> {
  final _search = TextEditingController();
  Timer? _debounce;
  int _request = 0;

  bool _loading = true;
  String? _error;
  List<Map<String, dynamic>> _rows = [];
  int _page = 1;
  int _lastPage = 1;
  int _total = 0;

  late String _status = _service ? 'overdue,due_soon' : 'current';

  bool get _service => widget.kind == 'service';

  List<(String, String)> get _chips => _service
      ? const [
          ('overdue,due_soon', 'Overdue or due soon'),
          ('overdue', 'Overdue'),
          ('due_soon', 'Due soon'),
          ('done', 'Done'),
          ('all', 'All'),
        ]
      : const [('current', 'Current'), ('past', 'Past'), ('all', 'All')];

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  /// "Overdue or due soon" is two server statuses: read both, newest first.
  Future<void> _load({int page = 1}) async {
    final request = ++_request;
    setState(() {
      _loading = page == 1 && _rows.isEmpty;
      _error = null;
    });

    final statuses = _status.split(',');
    final rows = <Map<String, dynamic>>[];
    var last = 1;
    var total = 0;
    for (final status in statuses) {
      final response = await widget.api
          .get(_service ? '/fleet/service' : '/fleet/assignments', {
            'status': status,
            'page': '$page',
            if (_search.text.trim().isNotEmpty) 'q': _search.text.trim(),
          });
      if (!mounted || request != _request) return;
      if (!response.ok) {
        setState(() {
          _loading = false;
          _error = response.message;
        });
        return;
      }
      rows.addAll([
        for (final r in response.data as List? ?? const [])
          Map<String, dynamic>.from(r as Map),
      ]);
      final meta = response.body['meta'] as Map?;
      last = [
        last,
        (meta?['last_page'] as num?)?.toInt() ?? 1,
      ].reduce((a, b) => a > b ? a : b);
      total += (meta?['total'] as num?)?.toInt() ?? 0;
    }

    setState(() {
      _loading = false;
      _rows = page == 1 ? rows : [..._rows, ...rows];
      _page = page;
      _lastPage = last;
      _total = total;
    });
  }

  String _day(Object? iso) {
    final at = iso is String ? DateTime.tryParse(iso)?.toLocal() : null;
    return at == null ? '—' : widget.session.me!.display.formatDate(at);
  }

  String _vehicle(Map<String, dynamic> row) {
    final v = row['vehicle'] as Map?;
    return [
      v?['name'],
      v?['plate'],
    ].where((p) => p != null && '$p'.isNotEmpty).join(' · ');
  }

  Widget _tag(Map<String, dynamic> row) {
    if (!_service) {
      return row['to'] == null
          ? const StatusPill('Current', tone: Tone.ok, dense: true)
          : const StatusPill('Ended', dense: true);
    }
    return switch (row['status']) {
      'overdue' => const StatusPill('Overdue', tone: Tone.bad, dense: true),
      'due_soon' => const StatusPill(
        'Due in 30 days',
        tone: Tone.caution,
        dense: true,
      ),
      _ => const StatusPill('Done', dense: true),
    };
  }

  String _line(Map<String, dynamic> row) {
    if (!_service) {
      return [
        row['driver'] ?? 'No driver',
        '${_day(row['from'])} – ${row['to'] == null ? 'Current' : _day(row['to'])}',
        row['company'] is Map
            ? (row['company'] as Map)['name']
            : row['company'],
        row['branch'] is Map ? (row['branch'] as Map)['name'] : row['branch'],
      ].where((p) => p != null && '$p'.isNotEmpty).join(' · ');
    }
    final cost = row['cost_cents'];
    return [
      '${row['what'] ?? 'Service'}'.replaceAll('_', ' '),
      _day(row['date']),
      if (row['odometer_miles'] != null) '${row['odometer_miles']} mi',
      if (cost is num) '\$${(cost / 100).toStringAsFixed(2)}',
      if (row['next_service_on'] != null)
        'next ${_day(row['next_service_on'])}',
    ].join(' · ');
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
          child: ListSearch(
            key: _service
                ? const ValueKey('fleet-service-search')
                : const ValueKey('fleet-assignments-search'),
            controller: _search,
            hint: _service
                ? 'Vehicle, plate or what was done'
                : 'Vehicle, plate or driver',
            onChanged: (_) {
              _debounce?.cancel();
              _debounce = Timer(const Duration(milliseconds: 300), _load);
            },
            onSubmitted: (_) => _load(),
            onClear: () {
              _search.clear();
              _load();
            },
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
          child: Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final (value, label) in _chips)
                ChoiceChip(
                  label: Text(label),
                  selected: _status == value,
                  onSelected: (_) {
                    setState(() => _status = value);
                    _load();
                  },
                ),
            ],
          ),
        ),
        Expanded(
          child: _loading
              ? const Center(child: CircularProgressIndicator())
              : _error != null
              ? Center(child: Text(_error!))
              : _rows.isEmpty
              ? Center(
                  child: Text(
                    _service
                        ? 'No service visits here.'
                        : 'No assignments here.',
                  ),
                )
              : ListView.builder(
                  key: _service
                      ? const ValueKey('fleet-service-list')
                      : const ValueKey('fleet-assignments-list'),
                  itemCount: _rows.length + (_page < _lastPage ? 1 : 0),
                  itemBuilder: (context, i) {
                    if (i == _rows.length) {
                      return Center(
                        child: TextButton(
                          onPressed: () => _load(page: _page + 1),
                          child: Text('Show more (${_rows.length} of $_total)'),
                        ),
                      );
                    }
                    final row = _rows[i];
                    final vehicle = row['vehicle'];
                    return ListTile(
                      key: ValueKey('fleet-${widget.kind}-row-${row['id']}'),
                      title: Text(_vehicle(row)),
                      subtitle: Text(
                        _line(row),
                        style: theme.textTheme.bodySmall,
                      ),
                      trailing: _tag(row),
                      onTap: vehicle is Map
                          ? () => widget.onOpenVehicle(
                              Map<String, dynamic>.from(vehicle),
                            )
                          : null,
                    );
                  },
                ),
        ),
      ],
    );
  }
}
