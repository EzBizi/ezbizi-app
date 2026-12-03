import 'package:flutter/material.dart';

import '../core/api_client.dart';
import '../core/deep_links.dart';
import '../core/ez_ai_here.dart';
import '../core/session.dart';
import '../core/soft_keyboard.dart';
import '../core/timestamps.dart';
import '../screens/ai_assistance/ask_tab.dart';
import 'ez_ai_presence.dart';

/// EzAI follows you (Jose 12-02, design option 1, UI/UX render
/// BGe6Edfv9XAkgz9GwGAVDc): a bubble on every screen for EzAI holders. On a
/// computer the panel docks as a 400 px column and the app shrinks beside it,
/// covering nothing; on a phone it is a sheet over the lower 64 %, which
/// steps aside to a pill when EzAI opens a screen behind it. The same
/// conversation carries across navigation: one AskTab, kept alive while
/// closed. The sidebar's EzAI is the full-screen view of the same threads.
class EzAiDock extends StatefulWidget {
  const EzAiDock({
    super.key,
    required this.api,
    required this.session,
    required this.show,
    required this.phone,
    required this.child,
    this.here,
  });

  /// The screen the person is on (the shell's selection), for EzAI's
  /// "this job" context (12-03).
  final String? here;

  final ApiClient api;
  final Session session;

  /// False on the EzAI screen itself, and for anybody without EzAI.
  final bool show;

  /// The phone layout: a sheet, and the bubble above the tab bar.
  final bool phone;
  final Widget child;

  /// The bubble's resting height: clear of a composer row (a 56 px field in
  /// its padding) at the bottom of any screen, so it never covers mic or Send.
  static const double lift = 92;

  @override
  State<EzAiDock> createState() => _EzAiDockState();
}

class _EzAiDockState extends State<EzAiDock> {
  bool _open = false;
  bool _minimised = false;

  /// Bar 12-03, "the conversation view is too small": the panel takes the room.
  bool _full = false;

  /// The chat is made on first open: nobody pays its first load until then.
  bool _started = false;

  /// Where the bubble was dragged to, from the bottom-right corner.
  Offset _offset = Offset.zero;

  /// One chat for the whole session, so a conversation survives navigation.
  final _chatKey = GlobalKey(debugLabel: 'ez-ai-dock-chat');

  /// A GlobalKey: the chat moves between the panel and offstage, keeping its state.
  late final Widget _chat = AskTab(
    key: _chatKey,
    api: widget.api,
    formats: widget.session.me?.display ?? DisplayFormats.fallback,
    session: widget.session,
  );

  @override
  void initState() {
    super.initState();
    ezAiOnScreen(widget.here);
    DeepLinks.module.addListener(_navigated);
  }

  @override
  void didUpdateWidget(EzAiDock old) {
    super.didUpdateWidget(old);
    if (old.here != widget.here) ezAiOnScreen(widget.here);
  }

  @override
  void dispose() {
    DeepLinks.module.removeListener(_navigated);
    super.dispose();
  }

  /// EzAI opened a screen: on a phone the sheet steps aside so it shows.
  void _navigated() {
    if (widget.phone && _open && DeepLinks.module.value != null && mounted) {
      setState(() {
        _open = false;
        _minimised = true;
      });
    }
  }

  void _toggle() => setState(() {
    _started = true;
    _open = !_open;
    _minimised = false;
  });

  Widget _header(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Material(
      color: scheme.surfaceContainerHigh,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(12, 6, 4, 6),
        child: Row(
          children: [
            const EzAiPresence(size: 36),
            const SizedBox(width: 10),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  const Text(
                    'EzAI',
                    style: TextStyle(fontWeight: FontWeight.w800),
                  ),
                  ValueListenableBuilder<EzAiMood>(
                    valueListenable: ezAiMood,
                    builder: (context, mood, _) => Text(
                      ezAiMoodLabel(mood),
                      key: const ValueKey('ez-ai-mood'),
                      style: Theme.of(context).textTheme.labelSmall,
                    ),
                  ),
                ],
              ),
            ),
            IconButton(
              key: const ValueKey('ez-ai-expand'),
              tooltip: _full ? 'Make it smaller' : 'Make it bigger',
              icon: Icon(_full ? Icons.close_fullscreen : Icons.open_in_full),
              onPressed: () => setState(() => _full = !_full),
            ),
            IconButton(
              key: const ValueKey('ez-ai-minimise'),
              tooltip: 'Minimise',
              icon: const Icon(Icons.remove),
              onPressed: () => setState(() {
                _open = false;
                _minimised = true;
              }),
            ),
            IconButton(
              key: const ValueKey('ez-ai-close'),
              tooltip: 'Close',
              icon: const Icon(Icons.close),
              onPressed: () => setState(() {
                _open = false;
                _minimised = false;
              }),
            ),
          ],
        ),
      ),
    );
  }

  Widget _panel(BuildContext context) => Material(
    key: const ValueKey('ez-ai-panel'),
    elevation: widget.phone ? 12 : 0,
    borderRadius: widget.phone
        ? const BorderRadius.vertical(top: Radius.circular(18))
        : null,
    clipBehavior: Clip.antiAlias,
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _header(context),
        const Divider(height: 1),
        Expanded(child: _chat),
      ],
    ),
  );

  Widget _bubble(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    if (_minimised) {
      return Material(
        key: const ValueKey('ez-ai-pill'),
        color: scheme.surfaceContainerHigh,
        elevation: 6,
        shape: StadiumBorder(side: BorderSide(color: scheme.outlineVariant)),
        child: InkWell(
          customBorder: const StadiumBorder(),
          onTap: _toggle,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(8, 8, 18, 8),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                const EzAiPresence(size: 36),
                const SizedBox(width: 10),
                const Text(
                  'EzAI · tap to continue',
                  style: TextStyle(fontWeight: FontWeight.w700),
                ),
              ],
            ),
          ),
        ),
      );
    }
    return Material(
      key: const ValueKey('ez-ai-bubble'),
      color: scheme.surface,
      shape: const CircleBorder(),
      elevation: 6,
      child: InkWell(
        customBorder: const CircleBorder(),
        onTap: _toggle,
        child: const SizedBox(
          width: 60,
          height: 60,
          child: Tooltip(
            message: 'EzAI',
            child: Center(child: EzAiPresence(size: 48)),
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    // One shape whatever the state, so the app beside it is never rebuilt
    // when the panel opens, closes, or the bubble is not shown.
    final show = widget.show;
    final docked = show && !widget.phone && _open;
    final sheet = show && widget.phone && _open;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Expanded(
          child: LayoutBuilder(
            builder: (context, box) => Stack(
              children: [
                Positioned.fill(child: widget.child),
                if (sheet)
                  Positioned(
                    left: 0,
                    right: 0,
                    bottom: 0,
                    height: box.maxHeight * (_full ? 1 : 0.64),
                    child: _panel(context),
                  ),
                // Kept alive while closed: the conversation is not lost.
                if (show && !_open && _started) Offstage(child: _chat),
                if (show && !_open)
                  Positioned(
                    // Above the phone's tab bar, which sits outside this body,
                    // and above any composer's mic and Send (Mobile 12-03).
                    // Inside the safe area: on an iPhone on its side the
                    // Dynamic Island's strip is not content (Jose 12-03).
                    right:
                        20 + MediaQuery.paddingOf(context).right - _offset.dx,
                    bottom: EzAiDock.lift - _offset.dy,
                    child: GestureDetector(
                      onPanUpdate: (d) => setState(() {
                        _offset = Offset(
                          (_offset.dx + d.delta.dx).clamp(
                            -(box.maxWidth - 100),
                            0,
                          ),
                          (_offset.dy + d.delta.dy).clamp(
                            -(box.maxHeight - EzAiDock.lift - 80),
                            EzAiDock.lift - 20,
                          ),
                        );
                      }),
                      // Not over the rows being typed for on a phone (mobile
                      // review 12-02: it sat on PTO's search results).
                      child: FoldWhileTyping(child: _bubble(context)),
                    ),
                  ),
              ],
            ),
          ),
        ),
        if (docked) ...[
          const VerticalDivider(width: 1),
          // Bigger: wide enough for the list beside the conversation.
          SizedBox(width: _full ? 780 : 400, child: _panel(context)),
        ],
      ],
    );
  }
}
