import 'dart:async';

import 'package:flutter/material.dart';

import '../core/api_client.dart';

import '../core/build_info.dart';
import '../core/theme.dart';
import '../core/timestamps.dart';
import '../core/version_history.dart';
import 'side_panel.dart';
import 'tag.dart';

/// Open the version history from the stamp at the foot of the sidebar.
Future<void> showVersionHistory(BuildContext context, {ApiClient? api}) {
  return showSidePanel<void>(
    context,
    builder: (_) => VersionHistoryPanel(api: api),
  );
}

/// What shipped in each client version, newest first.
///
/// This is a memory, not a marketing page: the number on the sidebar is how
/// you get here, and the date next to each version is how you remember when
/// something landed. Add a row in [VersionHistory] in the same commit that
/// bumps `client/VERSION`.
class VersionHistoryPanel extends StatefulWidget {
  const VersionHistoryPanel({super.key, this.api});

  /// Signed in: asks for the release on its way. Null shows the list only.
  final ApiClient? api;

  static const _every = Duration(seconds: 10);

  @override
  State<VersionHistoryPanel> createState() => _VersionHistoryPanelState();
}

/// Jose 11-12: the Releases bar here too, "so people know when an update is
/// coming". Asked every 10 seconds while the panel is open, like Releases.
class _VersionHistoryPanelState extends State<VersionHistoryPanel> {
  Map? _upcoming;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    if (widget.api == null) return;
    _load();
    _timer = Timer.periodic(VersionHistoryPanel._every, (_) => _load());
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    final response = await widget.api!.get('/release/upcoming');
    if (!mounted || !response.ok) return;
    final data = response.data;
    setState(() => _upcoming = data is Map ? data : null);
  }

  @override
  Widget build(BuildContext context) {
    final upcoming = _upcoming;
    return SidePanel(
      title: 'What\'s been built',
      subtitle:
          'This app is ${BuildInfo.short}. Newest first. The number at the '
          'bottom of the sidebar is how you open this.',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (upcoming != null) ...[
            _Upcoming(
              version: '${upcoming['version'] ?? ''}',
              percent: (upcoming['percent'] as num?)?.toInt() ?? 0,
            ),
            const SizedBox(height: 22),
          ],
          for (var i = 0; i < VersionHistory.releases.length; i++) ...[
            if (i > 0) const SizedBox(height: 22),
            _ReleaseBlock(release: VersionHistory.releases[i]),
          ],
        ],
      ),
    );
  }
}

class _Upcoming extends StatelessWidget {
  const _Upcoming({required this.version, required this.percent});

  final String version;
  final int percent;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Column(
      key: const ValueKey('version-upcoming'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text('v$version is on its way · $percent%', style: text.titleSmall),
        const SizedBox(height: 8),
        LinearProgressIndicator(
          value: percent / 100,
          minHeight: 6,
          borderRadius: BorderRadius.circular(3),
          semanticsLabel: 'Update progress',
        ),
        const SizedBox(height: 6),
        Text(
          'What it brings is listed here once it is out.',
          style: text.bodySmall,
        ),
      ],
    );
  }
}

class _ReleaseBlock extends StatelessWidget {
  const _ReleaseBlock({required this.release});

  final VersionRelease release;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final current = release.version == BuildInfo.version;

    return DecoratedBox(
      decoration: BoxDecoration(
        color: current
            ? scheme.surfaceContainerHighest.withValues(alpha: 0.55)
            : null,
        borderRadius: BorderRadius.circular(10),
      ),
      child: Padding(
        padding: current
            ? const EdgeInsets.fromLTRB(12, 10, 12, 12)
            : EdgeInsets.zero,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Wrap(
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: 8,
              runSpacing: 4,
              children: [
                Text(
                  'v${release.version}',
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontFeatures: const [FontFeature.tabularFigures()],
                  ),
                ),
                Text(
                  _when(context, release, current),
                  style: theme.textTheme.bodySmall,
                ),
                if (current) const Tag('This build'),
              ],
            ),
            const SizedBox(height: 8),
            for (final (i, item) in release.items.indexed)
              if (item is VersionNote)
                VersionNoteLine(
                  note: item,
                  first: i == 0 || release.items[i - 1] is! VersionNote,
                )
              else
                Padding(
                  padding: const EdgeInsets.only(bottom: 6),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('·  ', style: theme.textTheme.bodyMedium),
                      Expanded(
                        child: Text('$item', style: theme.textTheme.bodyMedium),
                      ),
                    ],
                  ),
                ),
          ],
        ),
      ),
    );
  }
}

/// "24 Nov 2026 · 2:28 PM": the deploy time in the viewer's own zone and
/// 12/24-hour setting (Jose 11-24). A row with no recorded time keeps its date;
/// the build you are running knows its own compile time.
String _when(BuildContext context, VersionRelease release, bool current) {
  final utc =
      release.deployed ??
      (current && BuildInfo.builtAt.isNotEmpty ? BuildInfo.builtAt : null);
  final at = utc == null
      ? null
      : DateTime.tryParse('${utc.replaceFirst(' ', 'T')}:00Z')?.toLocal();
  if (at == null) return release.date;
  return '${at.day} ${shortMonths[at.month - 1]} ${at.year} · ${TimeOfDay.fromDateTime(at).format(context)}';
}

/// One note in Jose's 12-04 style: "Jobs – Fix" in the tab's blue and the
/// tag's colour, the sentence under it, a thin line between notes.
class VersionNoteLine extends StatelessWidget {
  const VersionNoteLine({super.key, required this.note, this.first = true});

  final VersionNote note;
  final bool first;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      key: ValueKey('version-note-${note.tab}-${note.tag.name}'),
      padding: const EdgeInsets.symmetric(vertical: 8),
      decoration: first
          ? null
          : BoxDecoration(
              border: Border(
                top: BorderSide(color: theme.colorScheme.outlineVariant),
              ),
            ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text.rich(
            TextSpan(
              children: [
                TextSpan(
                  text: note.tab,
                  style: TextStyle(
                    fontWeight: FontWeight.w700,
                    color: EzBiziTheme.noteTab(context),
                  ),
                ),
                const TextSpan(text: ' – '),
                TextSpan(
                  text: note.tag.label,
                  style: TextStyle(
                    fontWeight: FontWeight.w600,
                    color: EzBiziTheme.noteTag(context, note.tag.name),
                  ),
                ),
              ],
            ),
            style: theme.textTheme.bodyMedium,
          ),
          const SizedBox(height: 2),
          Text(note.text, style: theme.textTheme.bodyMedium),
        ],
      ),
    );
  }
}
