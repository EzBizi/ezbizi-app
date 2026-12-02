// PROTOTYPE for the UI/UX renders (Jose 12-02): Ez AI follows you as a chat
// bubble anywhere in the app. Not wired into HomeShell; Grok builds the real
// one. Every state is a constructor argument so the renders can pin it.
import 'package:flutter/material.dart';

enum EzAiState { bubble, open, nav, mic, confirm, min, threads, build, sendbuild }

/// Assistant: Ez AI answers, opens screens and acts (with confirm).
/// Build: the request goes to the EzBizi team, who reply in the thread.
bool _isBuild(EzAiState s) => s == EzAiState.build;

/// Wraps the whole app. option 1 = docked panel (desktop) / sheet (phone),
/// 2 = floating chat window, 3 = command bar at the bottom.
class EzAiOverlay extends StatelessWidget {
  const EzAiOverlay({super.key, required this.child, this.option = 1, this.state = EzAiState.bubble});

  final Widget child;
  final int option;
  final EzAiState state;

  @override
  Widget build(BuildContext context) {
    if (option == 0) return child; // the render's Today: no bubble
    return LayoutBuilder(builder: (context, c) {
      final wide = c.maxWidth >= 760;
      final phoneBar = wide ? 0.0 : 72.0; // HomeShell's phone tab bar
      final shown = state != EzAiState.bubble && state != EzAiState.min;

      // Option 1 on a computer: the panel takes its own column, nothing is covered.
      if (option == 1 && wide && shown) {
        return Row(children: [
          Expanded(child: child),
          SizedBox(width: 400, child: _Panel(state: state, docked: true)),
        ]);
      }
      // Option 2 on a phone: the chat takes the whole screen.
      if (option == 2 && !wide && shown) {
        return _Panel(state: state, docked: true, fullScreen: true);
      }

      final h = c.maxHeight;
      return Stack(children: [
        Positioned.fill(child: child),
        if (option == 3)
          _bar3(context, wide, phoneBar, h, shown)
        else if (!shown)
          Positioned(
            right: 20,
            bottom: phoneBar + 20,
            child: state == EzAiState.min ? const _MinPill() : const _Bubble(),
          )
        else if (option == 1)
          // Phone sheet: drops to a peek while Ez AI drives the screen behind it.
          Positioned(
            left: 0,
            right: 0,
            bottom: 0,
            height: state == EzAiState.nav ? 214 : h * (state == EzAiState.confirm ? 0.78 : 0.64),
            child: _Panel(state: state, sheet: true, peek: state == EzAiState.nav),
          )
        else ...[
          // Option 2 on a computer: a window floating over the screen.
          Positioned(right: 24, bottom: 100, width: 400, height: 620, child: _Panel(state: state, floating: true)),
          const Positioned(right: 20, bottom: 20, child: _Bubble(close: true)),
        ],
      ]);
    });
  }

  Widget _bar3(BuildContext context, bool wide, double phoneBar, double h, bool shown) {
    final w = wide ? 640.0 : null;
    if (!shown) {
      return Positioned(
        left: wide ? null : 12,
        right: wide ? null : 12,
        bottom: phoneBar + 14,
        child: wide ? Center(child: SizedBox(width: w, child: _CommandBar(min: state == EzAiState.min))) : _CommandBar(min: state == EzAiState.min),
      );
    }
    final height = wide ? h * 0.62 : state == EzAiState.nav ? 214.0 : h * 0.66;
    final panel = _Panel(state: state, floating: wide, sheet: !wide, peek: !wide && state == EzAiState.nav);
    return wide
        ? Positioned(left: 0, right: 0, bottom: 20, height: height, child: Center(child: SizedBox(width: w, child: panel)))
        : Positioned(left: 0, right: 0, bottom: 0, height: height, child: panel);
  }
}

class _Bubble extends StatelessWidget {
  const _Bubble({this.close = false});
  final bool close;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    return Material(
      color: s.primary,
      shape: const CircleBorder(),
      elevation: 6,
      child: SizedBox(
        width: 60,
        height: 60,
        child: Icon(close ? Icons.close : Icons.auto_awesome, color: s.onPrimary, size: 28),
      ),
    );
  }
}

/// Minimised: the conversation stays alive as a pill with its last line.
class _MinPill extends StatelessWidget {
  const _MinPill();

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    return Material(
      color: s.surfaceContainerHigh,
      elevation: 6,
      shape: StadiumBorder(side: BorderSide(color: s.outlineVariant)),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(8, 8, 18, 8),
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          Badge(
            label: const Text('1'),
            child: CircleAvatar(radius: 22, backgroundColor: s.primary, child: Icon(Icons.auto_awesome, color: s.onPrimary)),
          ),
          const SizedBox(width: 12),
          Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Ez AI', style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700)),
            Text('Waiting for you: move Laura’s job', style: t.bodySmall?.copyWith(color: s.onSurfaceVariant)),
          ]),
        ]),
      ),
    );
  }
}

class _CommandBar extends StatelessWidget {
  const _CommandBar({this.min = false});
  final bool min;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    return Material(
      color: s.surfaceContainerHigh,
      elevation: 6,
      shape: StadiumBorder(side: BorderSide(color: s.primary, width: 1.5)),
      child: SizedBox(
        height: 56,
        child: Row(children: [
          const SizedBox(width: 8),
          Badge(
            isLabelVisible: min,
            label: const Text('1'),
            child: CircleAvatar(radius: 20, backgroundColor: s.primary, child: Icon(Icons.auto_awesome, color: s.onPrimary, size: 20)),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Text(
              min ? 'Waiting for you: move Laura’s job' : 'Ask or tell Ez AI…',
              overflow: TextOverflow.ellipsis,
              style: t.bodyLarge?.copyWith(color: min ? s.onSurface : s.onSurfaceVariant),
            ),
          ),
          IconButton(onPressed: () {}, icon: Icon(Icons.mic_none, color: s.primary)),
          const SizedBox(width: 6),
        ]),
      ),
    );
  }
}

class _Panel extends StatelessWidget {
  const _Panel({required this.state, this.docked = false, this.floating = false, this.sheet = false, this.peek = false, this.fullScreen = false});

  final EzAiState state;
  final bool docked, floating, sheet, peek, fullScreen;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final shape = sheet
        ? const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24)))
        : floating
            ? RoundedRectangleBorder(borderRadius: BorderRadius.circular(20), side: BorderSide(color: s.outlineVariant))
            : Border(left: BorderSide(color: s.outlineVariant));
    return Material(
      color: s.surfaceContainerLow,
      elevation: docked ? 0 : 12,
      shape: shape,
      clipBehavior: Clip.antiAlias,
      child: SafeArea(
        top: fullScreen,
        child: Column(children: [
          if (sheet)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Container(width: 40, height: 4, decoration: BoxDecoration(color: s.outline, borderRadius: BorderRadius.circular(2))),
            ),
          _Header(fullScreen: fullScreen, peek: peek, state: state),
          if (peek) ...[
            const Padding(padding: EdgeInsets.fromLTRB(16, 0, 16, 10), child: _NavChip()),
            const Spacer(),
            const _Composer(listening: false, compact: true),
          ] else if (state == EzAiState.threads)
            const Expanded(child: _Threads())
          else ...[
            Expanded(child: _Thread(state: state)),
            _Composer(listening: state == EzAiState.mic, buildMode: _isBuild(state)),
          ],
        ]),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header({this.fullScreen = false, this.peek = false, required this.state});
  final bool fullScreen, peek;
  final EzAiState state;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 10, 6, 10),
      child: Row(children: [
        if (fullScreen) IconButton(onPressed: () {}, icon: const Icon(Icons.arrow_back)),
        _ModeAvatar(isBuild: _isBuild(state)),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(state == EzAiState.threads ? 'Conversations' : 'Ez AI', style: t.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
            Text(
                state == EzAiState.threads
                    ? 'Assistant and Build, newest first'
                    : _isBuild(state)
                        ? 'Build · goes to the EzBizi team'
                        : peek
                            ? 'Assistant · showing you a report'
                            : 'Assistant · sees your screen',
                style: t.bodySmall?.copyWith(color: s.onSurfaceVariant)),
          ]),
        ),
        if (state != EzAiState.threads)
          IconButton(tooltip: 'Conversations', onPressed: () {}, icon: const Icon(Icons.forum_outlined)),
        IconButton(tooltip: 'Minimise', onPressed: () {}, icon: const Icon(Icons.remove)),
        if (!fullScreen) IconButton(tooltip: 'Close', onPressed: () {}, icon: const Icon(Icons.close)),
      ]),
    );
  }
}

class _NavChip extends StatelessWidget {
  const _NavChip();

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    return Container(
      padding: const EdgeInsets.fromLTRB(12, 8, 4, 8),
      decoration: BoxDecoration(color: s.secondaryContainer, borderRadius: BorderRadius.circular(14)),
      child: Row(children: [
        Icon(Icons.open_in_new, size: 18, color: s.onSecondaryContainer),
        const SizedBox(width: 10),
        Expanded(
          child: Text.rich(
            TextSpan(children: [
              const TextSpan(text: 'Opened ', style: TextStyle(fontWeight: FontWeight.w400)),
              const TextSpan(text: 'Reports › Jobs done this week', style: TextStyle(fontWeight: FontWeight.w700)),
            ]),
            style: t.bodyMedium?.copyWith(color: s.onSecondaryContainer),
          ),
        ),
        TextButton(onPressed: () {}, child: const Text('Go back')),
      ]),
    );
  }
}

class _Thread extends StatelessWidget {
  const _Thread({required this.state});
  final EzAiState state;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    final items = <Widget>[];
    if (state == EzAiState.build) {
      items.addAll(const [
        _Msg(ai: false, text: 'Customers should be able to add a tip when they pay from the text.'),
        _Note('Sent to the EzBizi team · Dec 2, 10:14 AM'),
        _Msg(ai: true, team: true, text: 'Thanks Dana. We’re adding a tip choice to the pay page: 10%, 15%, 20% or an amount. It shows on every invoice link.'),
        _BuildStatus(step: 1),
      ]);
    } else if (state == EzAiState.sendbuild) {
      items.addAll(const [
        _Msg(ai: false, text: 'Can customers add a tip on the pay link?'),
        _Msg(ai: true, text: 'Not today. The pay link takes the invoice total only. That sounds like a change for the EzBizi team.'),
        _SendToBuild(),
      ]);
    } else if (state == EzAiState.open) {
      items.addAll([
        const _Msg(ai: true, text: 'Hi Dana. I can see you’re on Jobs. Ask me anything, or tell me what to do and I’ll do it with you.'),
        const SizedBox(height: 4),
        Wrap(spacing: 8, runSpacing: 8, children: [
          for (final q in const ['Last week’s jobs', 'Move a job', 'Who’s on the clock?', 'Unpaid invoices'])
            ActionChip(label: Text(q), onPressed: () {}),
        ]),
      ]);
    } else {
      items.addAll(const [
        _Msg(ai: false, text: 'How many jobs did we finish this week?'),
        _Msg(ai: true, text: 'Six jobs, \$2,934 in all. The water heater install was the big one. I opened the report so you can see them.'),
        _NavChip(),
      ]);
      if (state == EzAiState.confirm) {
        items.add(const _Msg(ai: false, text: 'Move Laura Bennett’s Thursday job to Friday morning and let her know.'));
      }
      if (state == EzAiState.confirm) items.add(const _Confirm());
    }
    // Newest at the bottom, the list anchored there, as every chat is.
    final children = [
      for (final w in items) Padding(padding: const EdgeInsets.only(bottom: 10), child: w),
      if (state == EzAiState.open)
        Text('Ez AI can open screens and make changes for you. It always asks before it changes anything.',
            style: t.bodySmall?.copyWith(color: s.onSurfaceVariant)),
    ];
    return ListView(
      reverse: true,
      padding: const EdgeInsets.fromLTRB(16, 4, 16, 12),
      children: children.reversed.toList(),
    );
  }
}

class _Msg extends StatelessWidget {
  const _Msg({required this.ai, required this.text, this.team = false});
  final bool ai, team;
  final String text;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    return Align(
      alignment: ai ? Alignment.centerLeft : Alignment.centerRight,
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 310),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
          decoration: BoxDecoration(
            color: team ? s.tertiaryContainer : ai ? s.surfaceContainerHighest : s.primary,
            borderRadius: BorderRadius.only(
              topLeft: const Radius.circular(18),
              topRight: const Radius.circular(18),
              bottomLeft: Radius.circular(ai ? 4 : 18),
              bottomRight: Radius.circular(ai ? 18 : 4),
            ),
          ),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
            if (team)
              Padding(
                padding: const EdgeInsets.only(bottom: 4),
                child: Row(mainAxisSize: MainAxisSize.min, children: [
                  Icon(Icons.groups, size: 16, color: s.onTertiaryContainer),
                  const SizedBox(width: 6),
                  Text('EzBizi team', style: t.labelMedium?.copyWith(color: s.onTertiaryContainer, fontWeight: FontWeight.w700)),
                ]),
              ),
            Text(text, style: t.bodyMedium?.copyWith(color: team ? s.onTertiaryContainer : ai ? s.onSurface : s.onPrimary, height: 1.35)),
          ]),
        ),
      ),
    );
  }
}

/// A change Ez AI wants to make through the API: nothing happens until Do it.
class _Confirm extends StatelessWidget {
  const _Confirm();

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    Widget row(String k, String? from, String to) => Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            SizedBox(width: 74, child: Text(k, style: t.bodySmall?.copyWith(color: s.onSurfaceVariant))),
            Expanded(
              child: Text.rich(TextSpan(children: [
                if (from != null)
                  TextSpan(text: '$from\n', style: TextStyle(color: s.onSurfaceVariant, decoration: TextDecoration.lineThrough)),
                TextSpan(text: to, style: const TextStyle(fontWeight: FontWeight.w600)),
              ]), style: t.bodyMedium),
            ),
          ]),
        );
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: s.surface,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: s.primary, width: 1.5),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Icon(Icons.edit_calendar, color: s.primary),
          const SizedBox(width: 8),
          Expanded(child: Text('Reschedule job #2091', style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700))),
        ]),
        const SizedBox(height: 10),
        row('Customer', null, 'Laura Bennett · 418 Maple Ridge Dr'),
        row('When', 'Thu Dec 3 · 1–3 PM', 'Fri Dec 4 · 9–11 AM'),
        row('Technician', null, 'Ana Ruiz (free then)'),
        Row(children: [
          Checkbox(value: true, onChanged: (_) {}),
          Expanded(child: Text('Text Laura the new window', style: t.bodyMedium)),
        ]),
        const SizedBox(height: 6),
        Row(children: [
          Expanded(
            child: FilledButton.icon(
              onPressed: () {},
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
              icon: const Icon(Icons.check),
              label: const Text('Do it'),
            ),
          ),
          const SizedBox(width: 10),
          OutlinedButton(
            onPressed: () {},
            style: OutlinedButton.styleFrom(minimumSize: const Size(0, 48)),
            child: const Text('Not now'),
          ),
        ]),
        const SizedBox(height: 8),
        Text('Nothing changes until you press Do it.', style: t.bodySmall?.copyWith(color: s.onSurfaceVariant)),
      ]),
    );
  }
}

class _Composer extends StatelessWidget {
  const _Composer({required this.listening, this.buildMode = false, this.compact = false});
  final bool listening, buildMode, compact;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    if (listening) {
      return Container(
        margin: const EdgeInsets.fromLTRB(12, 0, 12, 12),
        padding: const EdgeInsets.fromLTRB(16, 12, 8, 12),
        decoration: BoxDecoration(color: s.primaryContainer, borderRadius: BorderRadius.circular(20)),
        child: Row(children: [
          for (final h in const <double>[10, 22, 14, 30, 18, 26, 12, 20, 8])
            Container(
              width: 4,
              height: h,
              margin: const EdgeInsets.only(right: 3),
              decoration: BoxDecoration(color: s.primary, borderRadius: BorderRadius.circular(2)),
            ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
              Text('Listening…', style: t.labelMedium?.copyWith(color: s.onPrimaryContainer, fontWeight: FontWeight.w700)),
              Text('move laura’s thursday job to friday morn', maxLines: 2, style: t.bodyMedium?.copyWith(color: s.onPrimaryContainer)),
            ]),
          ),
          Material(
            color: s.error,
            shape: const CircleBorder(),
            child: SizedBox(width: 52, height: 52, child: Icon(Icons.stop, color: s.onError)),
          ),
        ]),
      );
    }
    final input = Padding(
      padding: const EdgeInsets.fromLTRB(12, 0, 12, 12),
      child: Row(children: [
        Expanded(
          child: Container(
            height: 52,
            padding: const EdgeInsets.symmetric(horizontal: 16),
            alignment: Alignment.centerLeft,
            decoration: BoxDecoration(
              color: s.surface,
              borderRadius: BorderRadius.circular(26),
              border: Border.all(color: s.outlineVariant),
            ),
            child: Text(buildMode ? 'Describe the change you want…' : 'Ask or tell Ez AI…', style: t.bodyLarge?.copyWith(color: s.onSurfaceVariant)),
          ),
        ),
        const SizedBox(width: 8),
        IconButton.filledTonal(onPressed: () {}, iconSize: 26, style: IconButton.styleFrom(minimumSize: const Size(52, 52)), icon: const Icon(Icons.mic_none)),
        const SizedBox(width: 6),
        IconButton.filled(onPressed: () {}, iconSize: 24, style: IconButton.styleFrom(minimumSize: const Size(52, 52)), icon: const Icon(Icons.arrow_upward)),
      ]),
    );
    if (compact) return input;
    return Column(mainAxisSize: MainAxisSize.min, children: [
      Padding(padding: const EdgeInsets.fromLTRB(12, 4, 12, 8), child: _ModeSwitch(isBuild: buildMode)),
      input,
    ]);
  }
}


class _ModeAvatar extends StatelessWidget {
  const _ModeAvatar({required this.isBuild});
  final bool isBuild;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    return CircleAvatar(
      radius: 20,
      backgroundColor: isBuild ? s.tertiary : s.primary,
      child: Icon(isBuild ? Icons.construction : Icons.auto_awesome, color: isBuild ? s.onTertiary : s.onPrimary, size: 20),
    );
  }
}

/// The visible switch: which way the next message goes.
class _ModeSwitch extends StatelessWidget {
  const _ModeSwitch({required this.isBuild});
  final bool isBuild;

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      width: double.infinity,
      child: SegmentedButton<bool>(
        showSelectedIcon: false,
        style: SegmentedButton.styleFrom(minimumSize: const Size(0, 44)),
        segments: const [
          ButtonSegment(value: false, icon: Icon(Icons.auto_awesome, size: 18), label: Text('Assistant')),
          ButtonSegment(value: true, icon: Icon(Icons.construction, size: 18), label: Text('Build')),
        ],
        selected: {isBuild},
        onSelectionChanged: (_) {},
      ),
    );
  }
}

class _Note extends StatelessWidget {
  const _Note(this.text);
  final String text;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    return Center(child: Text(text, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: s.onSurfaceVariant)));
  }
}

/// Received → Building → Merged → Live, as the team moves it.
class _BuildStatus extends StatelessWidget {
  const _BuildStatus({required this.step});
  final int step;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    const names = ['Received', 'Building', 'Merged', 'Live'];
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
      decoration: BoxDecoration(color: s.surface, borderRadius: BorderRadius.circular(16), border: Border.all(color: s.outlineVariant)),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('Tip choice on the pay page', style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700)),
        const SizedBox(height: 12),
        Row(children: [
          for (var i = 0; i < names.length; i++) ...[
            if (i > 0) Expanded(child: Container(height: 3, color: i <= step ? s.tertiary : s.outlineVariant)),
            CircleAvatar(
              radius: 13,
              backgroundColor: i <= step ? s.tertiary : s.surfaceContainerHighest,
              child: Icon(i < step ? Icons.check : i == step ? Icons.more_horiz : Icons.circle_outlined,
                  size: 15, color: i <= step ? s.onTertiary : s.outline),
            ),
          ],
        ]),
        const SizedBox(height: 6),
        Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          for (var i = 0; i < names.length; i++)
            Text(names[i],
                style: t.labelSmall?.copyWith(
                    color: i <= step ? s.onSurface : s.onSurfaceVariant, fontWeight: i == step ? FontWeight.w700 : FontWeight.w400)),
        ]),
      ]),
    );
  }
}

/// Assistant hands a change request to Build in one tap.
class _SendToBuild extends StatelessWidget {
  const _SendToBuild();

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(color: s.surface, borderRadius: BorderRadius.circular(16), border: Border.all(color: s.tertiary, width: 1.5)),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Icon(Icons.construction, color: s.tertiary),
          const SizedBox(width: 8),
          Text('Change request', style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700)),
        ]),
        const SizedBox(height: 8),
        Text('Let customers add a tip on the pay page when they pay from a text.', style: t.bodyMedium),
        const SizedBox(height: 12),
        Row(children: [
          Expanded(
            child: FilledButton.icon(
              onPressed: () {},
              style: FilledButton.styleFrom(backgroundColor: s.tertiary, foregroundColor: s.onTertiary, minimumSize: const Size.fromHeight(48)),
              icon: const Icon(Icons.send),
              label: const Text('Send to Build'),
            ),
          ),
          const SizedBox(width: 10),
          OutlinedButton(onPressed: () {}, style: OutlinedButton.styleFrom(minimumSize: const Size(0, 48)), child: const Text('Edit first')),
        ]),
        const SizedBox(height: 8),
        Text('The team replies here. You’ll see Received, Building, Merged, Live.', style: t.bodySmall?.copyWith(color: s.onSurfaceVariant)),
      ]),
    );
  }
}

/// Every conversation, each marked with its mode; Build ones carry their status.
class _Threads extends StatelessWidget {
  const _Threads();

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    const rows = [
      ('Jobs finished this week', false, 'Opened Reports › Jobs done this week', '2 min'),
      ('Tip choice on the pay page', true, 'Building', '10:14 AM'),
      ('Move Laura’s job to Friday', false, 'Done: rescheduled, Laura texted', '9:02 AM'),
      ('Bigger buttons on Book', true, 'Live in 0692', 'Yesterday'),
      ('Customer notes on the van', true, 'Received', 'Mon'),
    ];
    return ListView(padding: const EdgeInsets.fromLTRB(12, 0, 12, 12), children: [
      FilledButton.icon(
        onPressed: () {},
        style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
        icon: const Icon(Icons.add_comment_outlined),
        label: const Text('New conversation'),
      ),
      const SizedBox(height: 10),
      for (final (title, b, line, at) in rows)
        Card(
          margin: const EdgeInsets.only(bottom: 8),
          color: s.surface,
          child: ListTile(
            minVerticalPadding: 12,
            leading: _ModeAvatar(isBuild: b),
            title: Text(title, style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700)),
            subtitle: Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Row(children: [
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                  decoration: BoxDecoration(
                    color: b ? s.tertiaryContainer : s.primaryContainer,
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(b ? 'Build' : 'Assistant',
                      style: t.labelSmall?.copyWith(color: b ? s.onTertiaryContainer : s.onPrimaryContainer, fontWeight: FontWeight.w700)),
                ),
                const SizedBox(width: 8),
                Expanded(child: Text(line, overflow: TextOverflow.ellipsis)),
              ]),
            ),
            trailing: Text(at, style: t.bodySmall?.copyWith(color: s.onSurfaceVariant)),
          ),
        ),
    ]);
  }
}
