import 'package:flutter/material.dart';

import '../core/api_client.dart';

/// One field of a call set by hand (design 179, Jose 2026-11-03, for Trey):
/// a segment per value, and "Set by X · Automatic ↺" to undo. Saves itself,
/// then [onSaved] so the screen reloads its counts. [current] null selects
/// nothing (the screen does not know the automatic value).
class CallCorrection extends StatefulWidget {
  const CallCorrection({
    super.key,
    required this.api,
    required this.callId,
    required this.field,
    required this.label,
    required this.values,
    required this.current,
    required this.setBy,
    required this.onSaved,
    this.onError,
  });

  /// What a call can be corrected on, as the server names it. A mark (Trey,
  /// 2026-11-04) leaves the call out of the booking rate.
  static const client = [('new', 'New'), ('existing', 'Existing')];
  static const booking = [('booked', 'Booked'), ('not_booked', 'Not booked')];
  static const mark = [('spam', 'Spam'), ('not_a_customer', 'Not a customer')];

  final ApiClient api;
  final String callId;
  final String field;
  final String label;
  final List<(String, String)> values;
  final String? current;
  final Object? setBy;
  final VoidCallback onSaved;
  final void Function(String? message)? onError;

  @override
  State<CallCorrection> createState() => _CallCorrectionState();
}

class _CallCorrectionState extends State<CallCorrection> {
  bool _busy = false;

  Future<void> _save(String? value) async {
    if (_busy) return;
    setState(() => _busy = true);
    final path = '/reports/experimental/calls/${widget.callId}/override';
    final response = value == null
        ? await widget.api.delete(path, {'field': widget.field})
        : await widget.api.put(path, {'field': widget.field, 'value': value});
    if (!mounted) return;
    setState(() => _busy = false);
    if (!response.ok) {
      widget.onError?.call(response.message);
      return;
    }
    widget.onSaved();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final id = widget.callId;
    final by = widget.setBy;
    return Wrap(
      spacing: 8,
      runSpacing: 4,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        SizedBox(
          width: 64,
          child: Text(widget.label, style: theme.textTheme.labelMedium),
        ),
        SegmentedButton<String>(
          key: ValueKey('set-${widget.field}-$id'),
          emptySelectionAllowed: true,
          style: const ButtonStyle(visualDensity: VisualDensity.compact),
          segments: [
            for (final (value, text) in widget.values)
              ButtonSegment(value: value, label: Text(text)),
          ],
          selected: {?widget.current},
          onSelectionChanged: _busy
              ? null
              : (picked) {
                  if (picked.isNotEmpty) _save(picked.first);
                },
        ),
        if (by != null) ...[
          Text(
            'Set by ${'$by'.split(' ').first} ·',
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          TextButton(
            key: ValueKey('automatic-${widget.field}-$id'),
            onPressed: _busy ? null : () => _save(null),
            child: const Text('Automatic ↺'),
          ),
        ],
      ],
    );
  }
}

/// Leaves a call out of its person's rating, with a reason (Jose, 2026-12-02:
/// Rayna's headset broke mid-call). The call, its transcript and its AI score
/// stay; Scoring, the Leaderboard and every average skip it until "Count it
/// again ↺". [excluded] is the server's {reason, by}, null while it counts.
class RatingExclusion extends StatefulWidget {
  const RatingExclusion({
    super.key,
    required this.api,
    required this.callId,
    required this.excluded,
    required this.editable,
    required this.onSaved,
    this.onError,
  });

  final ApiClient api;
  final String callId;
  final Map? excluded;
  final bool editable;
  final VoidCallback onSaved;
  final void Function(String? message)? onError;

  @override
  State<RatingExclusion> createState() => _RatingExclusionState();
}

class _RatingExclusionState extends State<RatingExclusion> {
  bool _busy = false;

  String get _path => '/reports/experimental/calls/${widget.callId}/override';

  Future<void> _send(Future<ApiResponse> Function() call) async {
    if (_busy) return;
    setState(() => _busy = true);
    final response = await call();
    if (!mounted) return;
    setState(() => _busy = false);
    if (!response.ok) {
      widget.onError?.call(response.message);
      return;
    }
    widget.onSaved();
  }

  Future<void> _exclude() async {
    final reason = await showDialog<String>(
      context: context,
      builder: (_) => const _ExcludeReason(),
    );
    if (reason == null || !mounted) return;
    await _send(
      () => widget.api.put(_path, {
        'field': 'rating',
        'value': 'excluded',
        'reason': reason,
      }),
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final id = widget.callId;
    final excluded = widget.excluded;
    if (excluded == null) {
      return widget.editable
          ? TextButton.icon(
              key: ValueKey('exclude-rating-$id'),
              onPressed: _busy ? null : _exclude,
              icon: const Icon(Icons.block, size: 16),
              label: const Text('Exclude from rating'),
            )
          : const SizedBox.shrink();
    }
    final by = excluded['by'];
    return Wrap(
      spacing: 8,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        Text(
          'Excluded from rating: ${excluded['reason'] ?? 'no reason given'}',
          key: ValueKey('rating-excluded-$id'),
          style: theme.textTheme.bodySmall?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        if (by != null)
          Text(
            'by ${'$by'.split(' ').first}${widget.editable ? ' ·' : ''}',
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        if (widget.editable)
          TextButton(
            key: ValueKey('include-rating-$id'),
            onPressed: _busy
                ? null
                : () => _send(
                    () => widget.api.delete(_path, {'field': 'rating'}),
                  ),
            child: const Text('Count it again ↺'),
          ),
      ],
    );
  }
}

/// Asks why; Exclude stays off until there is a reason.
class _ExcludeReason extends StatefulWidget {
  const _ExcludeReason();

  @override
  State<_ExcludeReason> createState() => _ExcludeReasonState();
}

class _ExcludeReasonState extends State<_ExcludeReason> {
  final _reason = TextEditingController();

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final reason = _reason.text.trim();
    return AlertDialog(
      title: const Text('Exclude from rating'),
      content: TextField(
        key: const ValueKey('exclude-reason'),
        controller: _reason,
        autofocus: true,
        maxLength: 255,
        onChanged: (_) => setState(() {}),
        decoration: const InputDecoration(
          labelText: 'Reason',
          hintText: 'Technical problem: headset broke',
          helperText: 'Shown on the call. Its score stops counting.',
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: const Text('Cancel'),
        ),
        FilledButton(
          key: const ValueKey('exclude-confirm'),
          onPressed: reason.isEmpty
              ? null
              : () => Navigator.of(context).pop(reason),
          child: const Text('Exclude'),
        ),
      ],
    );
  }
}
