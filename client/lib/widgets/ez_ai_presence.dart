import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/material.dart';

import '../core/files.dart';
import '../core/theme.dart';

/// What EzAI is doing, for every place that draws it (the tab, the bubble):
/// set by the chat, read by the presence and the header's words.
enum EzAiMood { idle, listening, thinking, answering }

final ValueNotifier<EzAiMood> ezAiMood = ValueNotifier(EzAiMood.idle);

const _cyan = EzBiziTheme.ezAiLight;
const _deep = EzBiziTheme.ezAiDeep;

/// The header's words for a mood (UI-UX render VctQtEeWVJaWWnQBSMopo5).
String ezAiMoodLabel(EzAiMood m) => switch (m) {
  EzAiMood.idle => 'Ready',
  EzAiMood.listening => 'Listening…',
  EzAiMood.thinking => 'Thinking…',
  EzAiMood.answering => 'Answering',
};

/// EzAI's mark, alive (Jose 12-02, design option 2, the sparkle-bot): a
/// rounded bot head, cyan to violet, with sparkle eyes. Idle it breathes and
/// blinks; listening, two rings ripple out; thinking, a gradient ring spins
/// and the eyes look about. With reduced motion it is the still mark.
class EzAiPresence extends StatefulWidget {
  const EzAiPresence({super.key, this.size = 44, this.mood});

  final double size;

  /// Null follows [ezAiMood].
  final EzAiMood? mood;

  @override
  State<EzAiPresence> createState() => _EzAiPresenceState();
}

class _EzAiPresenceState extends State<EzAiPresence>
    with SingleTickerProviderStateMixin {
  late final AnimationController _t = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 6400),
  );

  @override
  void dispose() {
    _t.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    // Still with reduced motion, and under `flutter test`, where a mark that
    // never stops would keep every pumpAndSettle waiting.
    final still =
        (MediaQuery.maybeDisableAnimationsOf(context) ?? false) ||
        Files.underTest;
    if (still) {
      if (_t.isAnimating) _t.stop();
    } else if (!_t.isAnimating) {
      _t.repeat();
    }
    return ValueListenableBuilder<EzAiMood>(
      valueListenable: ezAiMood,
      builder: (context, shared, _) {
        final mood = widget.mood ?? shared;
        return SizedBox.square(
          dimension: widget.size,
          child: AnimatedBuilder(
            animation: _t,
            builder: (context, _) => CustomPaint(
              painter: _BotPainter(
                t: still ? 0 : _t.value,
                mood: mood,
                still: still,
                face: Theme.of(context).colorScheme.onPrimary,
              ),
            ),
          ),
        );
      },
    );
  }
}

class _BotPainter extends CustomPainter {
  _BotPainter({
    required this.t,
    required this.mood,
    required this.still,
    required this.face,
  });

  /// The eyes and smile: the theme's colour on its primary.
  final Color face;

  /// 0..1 over 6.4 s.
  final double t;
  final EzAiMood mood;
  final bool still;

  @override
  void paint(Canvas canvas, Size size) {
    final s = size.width / 48;
    final c = Offset(size.width / 2, size.height / 2);
    final secs = t * 6.4;

    // Listening: two rings ripple out (1.6 s, the second 0.8 s behind).
    if (mood == EzAiMood.listening && !still) {
      for (final lag in const [0.0, 0.8]) {
        final p = ((secs + lag) % 1.6) / 1.6;
        canvas.drawCircle(
          c,
          24 * s * (0.85 + 0.75 * p),
          Paint()
            ..style = PaintingStyle.stroke
            ..strokeWidth = 2 * s
            ..color = _cyan.withValues(alpha: 1 - p),
        );
      }
    }
    // Thinking: a gradient ring spins once a 1.1 s.
    if (mood == EzAiMood.thinking) {
      final turn = still ? 0.0 : (secs % 1.1) / 1.1 * 2 * math.pi;
      final rect = Rect.fromCircle(center: c, radius: 23 * s);
      canvas.drawArc(
        rect,
        0,
        2 * math.pi,
        false,
        Paint()
          ..style = PaintingStyle.stroke
          ..strokeWidth = 3 * s
          ..shader = SweepGradient(
            colors: [_cyan.withValues(alpha: 0), _cyan, _deep],
            transform: GradientRotation(turn),
          ).createShader(rect),
      );
    }

    // Idle breathes 1 → 1.06 over 3.2 s.
    final breathe = mood == EzAiMood.idle && !still
        ? 1 + 0.03 * (1 - math.cos(secs / 3.2 * 2 * math.pi))
        : 1.0;
    canvas.save();
    canvas.translate(c.dx, c.dy);
    canvas.scale(breathe);
    canvas.translate(-c.dx, -c.dy);

    final head = RRect.fromRectAndRadius(
      Rect.fromCenter(
        center: c.translate(0, 2 * s),
        width: 38 * s,
        height: 32 * s,
      ),
      Radius.circular(16 * s),
    );
    canvas.drawRRect(
      head,
      Paint()
        ..shader = const LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [_cyan, _deep],
        ).createShader(head.outerRect),
    );

    // Eyes: four-point sparkles; they look about while thinking and blink
    // every 4 s while idle.
    final look = mood == EzAiMood.thinking && !still
        ? 1.5 * s * math.sin(secs * 2 * math.pi / 1.1)
        : 0.0;
    final blink = mood == EzAiMood.idle && !still && (secs % 4.0) > 3.85
        ? 0.15
        : 1.0;
    final white = Paint()..color = face;
    for (final x in const [-8.0, 8.0]) {
      _sparkle(
        canvas,
        c.translate(x * s + look, 0),
        5 * s,
        white,
        squash: blink,
      );
    }
    // A small smile.
    canvas.drawArc(
      Rect.fromCenter(
        center: c.translate(0, 7 * s),
        width: 10 * s,
        height: 6 * s,
      ),
      0.2,
      math.pi - 0.4,
      false,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeCap = StrokeCap.round
        ..strokeWidth = 1.8 * s
        ..color = face,
    );
    canvas.restore();

    // The cyan sparkle at the top right.
    _sparkle(canvas, Offset(41 * s, 7 * s), 5 * s, Paint()..color = _cyan);
  }

  void _sparkle(
    Canvas canvas,
    Offset at,
    double r,
    Paint paint, {
    double squash = 1,
  }) {
    final k = r * 0.28;
    final path = Path()
      ..moveTo(at.dx, at.dy - r * squash)
      ..quadraticBezierTo(at.dx + k, at.dy - k * squash, at.dx + r, at.dy)
      ..quadraticBezierTo(
        at.dx + k,
        at.dy + k * squash,
        at.dx,
        at.dy + r * squash,
      )
      ..quadraticBezierTo(at.dx - k, at.dy + k * squash, at.dx - r, at.dy)
      ..quadraticBezierTo(
        at.dx - k,
        at.dy - k * squash,
        at.dx,
        at.dy - r * squash,
      )
      ..close();
    canvas.drawPath(path, paint);
  }

  @override
  bool shouldRepaint(_BotPainter old) =>
      old.t != t || old.mood != mood || old.still != still || old.face != face;
}

/// The real steps of a turn (Jose 12-02: "a thinking pattern"): live while it
/// runs, a green tick and its time when done, a spinner on the running one.
/// When the answer is in, one line: "Thought for 1.4s · 4 steps", which opens.
class EzAiTrace extends StatefulWidget {
  const EzAiTrace({super.key, required this.steps, this.thoughtMs});

  final List<Map> steps;

  /// Set once the answer is in: the card folds to its summary.
  final int? thoughtMs;

  @override
  State<EzAiTrace> createState() => _EzAiTraceState();
}

class _EzAiTraceState extends State<EzAiTrace> {
  bool _open = false;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final done = widget.thoughtMs != null;
    final steps = widget.steps;
    if (done && !_open) {
      return InkWell(
        key: const ValueKey('ez-ai-trace-summary'),
        borderRadius: BorderRadius.circular(8),
        onTap: () => setState(() => _open = true),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 4),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                'Thought for ${(widget.thoughtMs! / 1000).toStringAsFixed(1)}s'
                ' · ${steps.length} step${steps.length == 1 ? '' : 's'}',
                style: theme.textTheme.labelMedium?.copyWith(
                  color: scheme.onSurfaceVariant,
                ),
              ),
              Icon(Icons.expand_more, size: 16, color: scheme.onSurfaceVariant),
            ],
          ),
        ),
      );
    }
    return Container(
      key: const ValueKey('ez-ai-trace'),
      margin: const EdgeInsets.symmetric(vertical: 6),
      padding: const EdgeInsets.all(12),
      constraints: const BoxConstraints(maxWidth: 420),
      decoration: BoxDecoration(
        color: scheme.surfaceContainer,
        borderRadius: BorderRadius.circular(14),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Row(
            children: [
              const Text(
                'Thinking',
                style: TextStyle(fontWeight: FontWeight.w800),
              ),
              const Spacer(),
              if (steps.isNotEmpty)
                Text(
                  'step ${steps.where((s) => s['done'] == true).length + (done ? 0 : 1)} '
                  'of ${steps.length}',
                  style: theme.textTheme.labelSmall,
                ),
            ],
          ),
          const SizedBox(height: 8),
          if (steps.isEmpty)
            const _Step(label: 'Starting…', done: false, ms: null),
          for (final s in steps)
            _Step(
              label: '${s['label']}',
              done: s['done'] == true,
              ms: s['ms'] as int?,
            ),
        ],
      ),
    );
  }
}

class _Step extends StatelessWidget {
  const _Step({required this.label, required this.done, required this.ms});

  final String label;
  final bool done;
  final int? ms;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        children: [
          SizedBox.square(
            dimension: 16,
            child: done
                ? const Icon(
                    Icons.check_circle,
                    size: 16,
                    color: EzBiziTheme.fieldGreen,
                  )
                : const CircularProgressIndicator(strokeWidth: 2),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              label,
              style: theme.textTheme.bodySmall?.copyWith(
                color: done ? null : theme.colorScheme.primary,
              ),
            ),
          ),
          if (done && ms != null && ms! > 0)
            Text(
              '${(ms! / 1000).toStringAsFixed(1)}s',
              style: theme.textTheme.labelSmall,
            ),
        ],
      ),
    );
  }
}

/// The answer typed out (Jose 12-02): the real text, shown progressively
/// with a caret, then whole. Reduced motion shows it at once.
class EzAiTypeOut extends StatefulWidget {
  const EzAiTypeOut({super.key, required this.text, required this.build});

  final String text;

  /// Draws the shown part (the bubble's own text style and emphasis).
  final Widget Function(String shown, bool typing) build;

  @override
  State<EzAiTypeOut> createState() => _EzAiTypeOutState();
}

class _EzAiTypeOutState extends State<EzAiTypeOut>
    with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(
    vsync: this,
    // ~60 characters a second, never longer than 3 s.
    duration: Duration(
      milliseconds: math.min(3000, math.max(300, widget.text.length * 16)),
    ),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final still =
        (MediaQuery.maybeDisableAnimationsOf(context) ?? false) ||
        Files.underTest;
    if (still) {
      _c.value = 1;
    } else if (!_c.isAnimating && _c.value == 0) {
      _c.forward().whenComplete(() {
        if (ezAiMood.value == EzAiMood.answering) {
          ezAiMood.value = EzAiMood.idle;
        }
      });
    }
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: _c,
    builder: (context, _) {
      final n = (widget.text.length * _c.value).round();
      return widget.build(widget.text.substring(0, n), _c.value < 1);
    },
  );
}

/// The listening bars: the microphone's last 14 levels, newest on the right.
class EzAiLevelBars extends StatefulWidget {
  const EzAiLevelBars({super.key, required this.levels});

  final Stream<double> levels;

  @override
  State<EzAiLevelBars> createState() => _EzAiLevelBarsState();
}

class _EzAiLevelBarsState extends State<EzAiLevelBars> {
  final List<double> _last = List.filled(14, 0.05, growable: true);
  StreamSubscription<double>? _sub;

  @override
  void initState() {
    super.initState();
    _sub = widget.levels.listen((v) {
      if (!mounted) return;
      setState(() {
        _last
          ..removeAt(0)
          ..add(v);
      });
    });
  }

  @override
  void dispose() {
    _sub?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final color = Theme.of(context).colorScheme.primary;
    return SizedBox(
      key: const ValueKey('ez-ai-levels'),
      height: 22,
      child: Row(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.center,
        children: [
          for (final v in _last)
            Container(
              width: 3,
              height: 4 + 18 * v,
              margin: const EdgeInsets.symmetric(horizontal: 1),
              decoration: BoxDecoration(
                color: color,
                borderRadius: BorderRadius.circular(2),
              ),
            ),
        ],
      ),
    );
  }
}
