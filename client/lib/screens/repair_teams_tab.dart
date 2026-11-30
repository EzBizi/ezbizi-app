import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';

import '../core/api_client.dart';
import '../widgets/error_note.dart';
import 'scheduling/availability_suggestion.dart' show mapTileUrl;

/// Project Management › Repair teams (Jose + Shoval, 2026-11-23): each repair
/// team's and contractor's open jobs as a list, and where they are on a field
/// map; a pin's hover card shows the job, its type, date and parts.
class RepairTeamsTab extends StatefulWidget {
  const RepairTeamsTab({super.key, required this.api});

  final ApiClient api;

  @override
  State<RepairTeamsTab> createState() => _RepairTeamsTabState();
}

class _RepairTeamsTabState extends State<RepairTeamsTab> {
  List<Map<String, dynamic>>? _jobs;
  String? _error;

  /// One team shown, or every team.
  String? _team;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/project-board/repair-teams/jobs');
    if (!mounted) return;
    setState(() {
      _error = r.ok ? null : r.reason;
      if (r.ok) {
        _jobs = [
          for (final j in (r.data as List? ?? const []))
            if (j is Map) Map<String, dynamic>.from(j),
        ];
      }
      _jobs ??= const [];
    });
  }

  Color _colour(BuildContext context, String team) {
    final teams = {for (final j in _jobs!) '${j['team']}'}.toList()..sort();
    final hues = [
      Theme.of(context).colorScheme.primary,
      Theme.of(context).colorScheme.tertiary,
      Theme.of(context).colorScheme.error,
      Theme.of(context).colorScheme.secondary,
    ];
    final i = teams.indexOf(team);
    final base = hues[i % hues.length];
    // Past four teams, lighter and darker turns of the same four.
    return i < hues.length
        ? base
        : HSLColor.fromColor(
            base,
          ).withLightness((i ~/ hues.length).isOdd ? 0.35 : 0.6).toColor();
  }

  String _card(Map<String, dynamic> j) => [
    '${j['number']} · ${j['customer'] ?? ''}',
    if (j['job_type'] != null) '${j['job_type']}',
    '${j['status'] ?? ''}${j['scheduled_for'] == null ? '' : ' · ${j['scheduled_for']}'}',
    if (j['city'] != null) '${j['city']}',
    if ((j['parts'] as List?)?.isNotEmpty ?? false)
      'Parts: ${(j['parts'] as List).join(', ')}',
  ].join('\n');

  @override
  Widget build(BuildContext context) {
    final jobs = _jobs;
    if (jobs == null) return const Center(child: CircularProgressIndicator());
    final theme = Theme.of(context);
    final teams = <String, List<Map<String, dynamic>>>{};
    for (final j in jobs) {
      teams.putIfAbsent('${j['team']}', () => []).add(j);
    }
    final shown = [
      for (final j in jobs)
        if (_team == null || j['team'] == _team) j,
    ];
    final pins = [
      for (final j in shown)
        if (j['latitude'] is num && j['longitude'] is num) j,
    ];

    final list = ListView(
      key: const Key('repair-teams-list'),
      children: [
        if (_error != null) ...[ErrorNote(_error!), const SizedBox(height: 8)],
        if (teams.isEmpty)
          const Padding(
            padding: EdgeInsets.all(16),
            child: Text('No repair team or contractor has an open job.'),
          ),
        for (final MapEntry(key: team, value: own) in teams.entries) ...[
          ListTile(
            key: ValueKey('repair-team:$team'),
            selected: _team == team,
            leading: CircleAvatar(
              radius: 7,
              backgroundColor: _colour(context, team),
            ),
            title: Text(team),
            trailing: Text('${own.length}'),
            onTap: () => setState(() => _team = _team == team ? null : team),
          ),
          if (_team == null || _team == team)
            for (final j in own)
              Padding(
                padding: const EdgeInsets.only(left: 40, right: 8, bottom: 6),
                child: Tooltip(
                  message: _card(j),
                  child: Text(
                    '${j['number']} · ${j['customer'] ?? ''}'
                    '${j['scheduled_for'] == null ? '' : ' · ${j['scheduled_for']}'}',
                    style: theme.textTheme.bodySmall,
                  ),
                ),
              ),
        ],
      ],
    );

    final map = ClipRRect(
      borderRadius: BorderRadius.circular(12),
      child: FutureBuilder<String?>(
        future: mapTileUrl(widget.api, theme.brightness),
        builder: (context, tiles) => FlutterMap(
          key: const Key('repair-teams-map'),
          options: MapOptions(
            backgroundColor: theme.colorScheme.surfaceContainerHighest,
            initialCameraFit: pins.length < 2
                ? null
                : CameraFit.coordinates(
                    coordinates: [
                      for (final j in pins)
                        LatLng(
                          (j['latitude'] as num).toDouble(),
                          (j['longitude'] as num).toDouble(),
                        ),
                    ],
                    padding: const EdgeInsets.all(40),
                  ),
            initialCenter: pins.length == 1
                ? LatLng(
                    (pins.single['latitude'] as num).toDouble(),
                    (pins.single['longitude'] as num).toDouble(),
                  )
                : const LatLng(39.5, -98.35),
            initialZoom: pins.length == 1 ? 11 : 4,
          ),
          children: [
            if (tiles.data != null)
              TileLayer(
                urlTemplate: tiles.data,
                userAgentPackageName: 'com.ezbizi.app',
              ),
            MarkerLayer(
              markers: [
                for (final j in pins)
                  Marker(
                    point: LatLng(
                      (j['latitude'] as num).toDouble(),
                      (j['longitude'] as num).toDouble(),
                    ),
                    width: 28,
                    height: 28,
                    child: Tooltip(
                      key: ValueKey('repair-team-pin:${j['id']}:${j['team']}'),
                      message: '${j['team']}\n${_card(j)}',
                      child: Icon(
                        Icons.location_on,
                        size: 28,
                        color: _colour(context, '${j['team']}'),
                      ),
                    ),
                  ),
              ],
            ),
          ],
        ),
      ),
    );

    return LayoutBuilder(
      builder: (context, box) => box.maxWidth < 760
          ? Column(
              children: [
                SizedBox(height: 320, child: map),
                const SizedBox(height: 12),
                Expanded(child: list),
              ],
            )
          : Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                SizedBox(width: 340, child: list),
                const SizedBox(width: 16),
                Expanded(child: map),
              ],
            ),
    );
  }
}
