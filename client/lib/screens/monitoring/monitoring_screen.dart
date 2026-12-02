import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../widgets/api_activity.dart';
import '../../widgets/tab_bar_like.dart';
import '../settings/activity_screen.dart';
import 'camera_monitoring_tab.dart';
import 'desktop_monitoring_tab.dart';
import 'files_tab.dart';
import 'general_tab.dart';
import 'lighting_tab.dart';
import 'ownership_tab.dart';
import 'pc_specs_tab.dart';

/// Monitoring — a sub-tab strip holding General, Map, PC Specs, Camera
/// Monitoring and Desktop Monitoring.
///
/// ── The strip is TabBarLike, and an ungranted tab is not drawn ─────────
///
/// It was a `Wrap` of `ChoiceChip`s with ticks, and a padlocked chip for every
/// tab the reader's role did not hold. On a phone that wrapped to two rows and
/// looked like no other module's strip. Jose, 2026-09-28, through the UI/UX
/// Android audit: "app needs to be cohesive." So it is the shared
/// [TabBarLike] — icons, one scrolling row, selected = fill — and an
/// ungranted tab is left out, as every other module leaves it out. The
/// padlock was Monitoring's own answer to a question the rest of the app
/// answers the other way, and two answers is the thing being fixed.
///
/// Each pane still checks its own grant (`session.me.can(...)`, see their
/// class docs), so leaving a tab off the strip is presentation, not the gate.
class MonitoringScreen extends StatefulWidget {
  const MonitoringScreen({
    super.key,
    required this.api,
    required this.session,
  });

  final ApiClient api;
  final Session session;

  @override
  State<MonitoringScreen> createState() => _MonitoringScreenState();
}

enum _SubTab {
  general,
  map,
  pcSpecs,
  files,
  cameraMonitoring,
  desktopMonitoring,
  lighting,
  activity,
  apiActivity,
}

class _MonitoringScreenState extends State<MonitoringScreen> {
  /// Opens on General — the ownership chart — rather than PC Specs.
  ///
  /// Jose, 2026-09-22: "When opening the monitoring tab it opens on PC Specs,
  /// it should open on General." The chart is the whole office in one table,
  /// which is the question the module gets asked first; PC Specs answers a
  /// narrower one about machines.
  ///
  /// `_body` still falls through to PC Specs, so a viewer without the General
  /// tab lands somewhere real rather than on a blank pane.
  _SubTab _active = _SubTab.general;

  /// The tabs this reader is granted, in strip order.
  ///
  /// Each is its own grant (TabDefinition, 2026-09-17), and an absent `/me`
  /// answers NO for every one. PC Specs is NOT filtered: its action is the
  /// module's own `view`, so anybody who reached this screen may open it —
  /// which is what keeps the strip from ever being empty.
  List<(_SubTab, String, IconData)> get _shownTabs {
    final me = widget.session.me;
    bool can(String key) => me?.can(key) ?? false;

    // Three groups (design 218, Jose 2026-12-01); see [_groupOf].
    return [
      if (can('monitoring.general.view'))
        (_SubTab.general, 'General', Icons.account_tree_outlined),
      // Office floor plans, with each desk's person on them.
      if (can('monitoring.map.view'))
        (_SubTab.map, 'Floor plan', Icons.map_outlined),
      // Activity and API activity open this screen without monitoring.view
      // (2026-11-25), so PC Specs is no longer reached by everybody here.
      if (can('monitoring.view'))
        (_SubTab.pcSpecs, 'PC Specs', Icons.computer_outlined),
      if (can('monitoring.files.view'))
        (_SubTab.files, 'Files', Icons.folder_open_outlined),
      if (can('monitoring.screenshots.view'))
        (
          _SubTab.desktopMonitoring,
          'Desktop',
          Icons.screenshot_monitor_outlined,
        ),
      if (can('monitoring.cameras.view'))
        (_SubTab.cameraMonitoring, 'Live view', Icons.videocam_outlined),
      if (can('monitoring.lighting.manage'))
        (_SubTab.lighting, 'Lighting', Icons.light_mode_outlined),
      // Moved from Settings (Jose, 2026-11-25).
      if (can('monitoring.activity.view'))
        (_SubTab.activity, 'Team activity', Icons.history),
      if (can('monitoring.api_activity.view'))
        (_SubTab.apiActivity, 'API activity', Icons.manage_search_outlined),
    ];
  }

  /// The group a pane is drawn in (design 218): Devices, Cameras, Activity.
  static (String, IconData) _groupOf(_SubTab tab) => switch (tab) {
    _SubTab.cameraMonitoring ||
    _SubTab.lighting => ('Cameras', Icons.videocam_outlined),
    _SubTab.activity ||
    _SubTab.apiActivity => ('Activity', Icons.history),
    _ => ('Devices', Icons.computer_outlined),
  };

  /// The pane last open in each group, so a group reopens where it was left.
  final Map<String, _SubTab> _lastIn = {};

  /// The tab actually shown: the chosen one if it is on the strip, else the
  /// first that is. hr_screen's pattern, which TabBarLike's own comment says
  /// to copy — one getter feeds both the bar and the body, so the two cannot
  /// disagree when a grant filters the list.
  _SubTab get _activeTab {
    final shown = _shownTabs;

    return shown.any((tab) => tab.$1 == _active) ? _active : shown.first.$1;
  }

  @override
  Widget build(BuildContext context) {
    final shown = _shownTabs;
    if (shown.isEmpty) {
      return const Center(
        child: Text('Your role does not open any part of Monitoring.'),
      );
    }
    final active = _activeTab;
    final group = _groupOf(active).$1;
    _lastIn[group] = active;
    final groups = <(String, IconData)>[
      for (final t in shown)
        _groupOf(t.$1),
    ].fold<List<(String, IconData)>>(
      [],
      (out, g) => out.any((o) => o.$1 == g.$1) ? out : [...out, g],
    );
    final inGroup = [
      for (final t in shown)
        if (_groupOf(t.$1).$1 == group) t,
    ];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Material(
          color: Theme.of(context).colorScheme.surface,
          child: TabBarLike(
            key: const ValueKey('tour-monitoring-tabs'),
            labels: [for (final g in groups) (g.$1, g.$2)],
            selected: groups.indexWhere((g) => g.$1 == group),
            onSelected: (i) => setState(() {
              final name = groups[i].$1;
              final panes = [
                for (final t in shown)
                  if (_groupOf(t.$1).$1 == name) t.$1,
              ];
              final last = _lastIn[name];
              _active = last != null && panes.contains(last)
                  ? last
                  : panes.first;
            }),
          ),
        ),
        if (inGroup.length > 1)
          Material(
            color: Theme.of(context).colorScheme.surface,
            child: TabBarLike(
              key: const ValueKey('monitoring-pills'),
              level: TabLevel.secondary,
              labels: [for (final t in inGroup) (t.$2, t.$3)],
              selected: inGroup.indexWhere((t) => t.$1 == active),
              onSelected: (i) => setState(() {
                _active = inGroup[i].$1;
                _lastIn[group] = _active;
              }),
            ),
          ),
        const Divider(height: 1),
        Expanded(child: _body(active)),
      ],
    );
  }

  Widget _body(_SubTab active) {
    switch (active) {
      case _SubTab.general:
        return OwnershipTab(api: widget.api, session: widget.session);
      case _SubTab.map:
        // The Map's person summary offers a jump to Desktop Monitoring. The
        // sub-tab is not a route, so the switch is handed down as a callback —
        // ONLY when Desktop Monitoring is on the strip. A jump to a tab you
        // cannot open is a button that can only ever fail; null makes the
        // summary show none.
        final canOpenDesktop = _shownTabs.any(
          (tab) => tab.$1 == _SubTab.desktopMonitoring,
        );
        return GeneralTab(
          api: widget.api,
          session: widget.session,
          onOpenDesktopMonitoring: canOpenDesktop
              ? () => setState(() => _active = _SubTab.desktopMonitoring)
              : null,
        );
      case _SubTab.desktopMonitoring:
        return DesktopMonitoringTab(api: widget.api, session: widget.session);
      case _SubTab.cameraMonitoring:
        return CameraMonitoringTab(api: widget.api, session: widget.session);
      case _SubTab.files:
        return FilesTab(api: widget.api, session: widget.session);
      case _SubTab.lighting:
        return LightingTab(api: widget.api, session: widget.session);
      case _SubTab.activity:
        return ActivityScreen(api: widget.api, session: widget.session);
      case _SubTab.apiActivity:
        return SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(24, 16, 24, 24),
          child: ApiActivity(
            api: widget.api,
            formats: widget.session.me!.display,
            everyone: true,
          ),
        );
      case _SubTab.pcSpecs:
        return PcSpecsTab(api: widget.api, session: widget.session);
    }
  }
}
