import 'package:flutter/foundation.dart';
import 'package:flutter/gestures.dart' show PointerDeviceKind;
import 'package:flutter/material.dart';

/// Whether this device types on an on-screen keyboard (a phone or tablet,
/// native or in a browser). A function so a test can say which device it is.
bool Function() hasSoftKeyboard = () =>
    defaultTargetPlatform == TargetPlatform.android ||
    defaultTargetPlatform == TargetPlatform.iOS;

/// `autofocus:` for a box that is focused merely because something OPENED: a
/// picker's search bar, the first field of a form panel.
///
/// Jose, 2026-11-24: "Whenever opening any dropdown with search bar, do not
/// open keyboard by default". On a phone the keyboard then covers half of what
/// just opened; it comes up when the box is tapped. A desktop keeps the focus,
/// where it costs nothing and saves a click.
///
/// A literal `autofocus: true` is only for a box whose one purpose is typing,
/// opened by asking to type (a code, a password, a rename, a reply), and says
/// so with a `// keyboard:` comment. client/test/soft_keyboard_guard_test.dart.
bool get autofocusOnOpen => !hasSoftKeyboard();

/// The app's scrolling, plus one rule: dragging a page puts the keyboard away.
///
/// Mobile review 11-24: on a phone Flutter never closes the keyboard on a tap
/// outside the box, and the iPhone number pad has no Done key, so after a
/// Year, an amount or a multi-line note the keyboard stayed over half the
/// screen with no way down. Dragging the page is how iPhone apps close it.
/// A scroll made by the app (bringing a field into view) is not a drag.
final ScrollBehavior dragClosesKeyboard = const MaterialScrollBehavior()
    .copyWith(
      keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
    );

/// The on-screen keyboard is up. Read from the window, not `MediaQuery`: inside
/// a Scaffold body (every module) `MediaQuery.viewInsets` is already zeroed by
/// the resize, so `MediaQuery.viewInsetsOf(context).bottom > 0` never fires
/// there. The body shrinking is what rebuilds a LayoutBuilder that asks this.
bool keyboardUp(BuildContext context) => View.of(context).viewInsets.bottom > 0;

/// The keyboard is up and leaves under 560 above it, so chrome folds at any
/// width: the unfolded Duo is 951 wide and keeps 405, where the Leads reply
/// box was pushed off the pane. A computer-sized window keeps its header.
bool typingShort(BuildContext context) {
  final view = View.of(context);
  final inset = view.viewInsets.bottom;
  return inset > 0 &&
      (view.physicalSize.height - inset) / view.devicePixelRatio < 560;
}

/// Hides [child] on a phone while the keyboard is up, keeping its state:
/// summary tiles above a search, a floating Compose or Keypad button. Typing,
/// the results get the room (mobile review 11-24: Jobs showed one job, and
/// Project Management's totals pushed its table 35 px past the bottom).
class FoldWhileTyping extends StatefulWidget {
  const FoldWhileTyping({super.key, required this.child});

  final Widget child;

  @override
  State<FoldWhileTyping> createState() => _FoldWhileTypingState();
}

class _FoldWhileTypingState extends State<FoldWhileTyping>
    with WidgetsBindingObserver {
  bool _up = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  // A Scaffold body sees no keyboard inset, so nothing rebuilds this when the
  // keyboard comes up; the window's metrics change does.
  @override
  void didChangeMetrics() {
    if (!mounted) return;
    final up = keyboardUp(context);
    if (up != _up) setState(() => _up = up);
  }

  @override
  Widget build(BuildContext context) => Visibility(
    visible:
        !(_up &&
            (MediaQuery.sizeOf(context).width < 900 || typingShort(context))),
    maintainState: true,
    child: widget.child,
  );
}

/// Wherever there is a box to type in, the keyboard can be put away (Bar,
/// suggestion 01a238ec, 12-02). Wraps every app's screens once, in
/// `MaterialApp.builder`:
///
/// * A tap outside the box closes it. Flutter keeps the keyboard up on a
///   phone's touch; this closes it when the finger LIFTS, so the button or
///   row under it still gets its tap and nothing moves before it does. A
///   box's own controls (a composer's Send, a picker's list) stay inside its
///   `TextFieldTapRegion` and keep it open. A desk is unchanged.
/// * A drag closes it: [dragClosesKeyboard], the apps' scroll behaviour.
/// * On an iPhone a number or phone pad has no return key, so a "Done" bar
///   sits on top of it. Multi-line boxes keep Enter as a new line.
class KeyboardCloser extends StatefulWidget {
  const KeyboardCloser({super.key, required this.child});

  final Widget child;

  /// The height of the "Done" bar.
  static const double barHeight = 44;

  @override
  State<KeyboardCloser> createState() => _KeyboardCloserState();
}

class _KeyboardCloserState extends State<KeyboardCloser> {
  @override
  void initState() {
    super.initState();
    FocusManager.instance.addListener(_focusChanged);
  }

  @override
  void dispose() {
    FocusManager.instance.removeListener(_focusChanged);
    super.dispose();
  }

  void _focusChanged() {
    if (mounted) setState(() {});
  }

  /// The focused box is an iPhone number or phone pad.
  bool _padWithoutReturn() {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.iOS) return false;
    final box = FocusManager.instance.primaryFocus?.context
        ?.findAncestorStateOfType<EditableTextState>();
    final type = box?.widget.keyboardType.index;
    return type == TextInputType.number.index ||
        type == TextInputType.phone.index;
  }

  @override
  Widget build(BuildContext context) {
    final media = MediaQuery.of(context);
    final keyboard = media.viewInsets.bottom;
    final done = keyboard > 0 && _padWithoutReturn();
    final child = Actions(
      actions: {
        EditableTextTapUpOutsideIntent:
            CallbackAction<EditableTextTapUpOutsideIntent>(
              onInvoke: (intent) {
                final kind = intent.pointerUpEvent.kind;
                if (hasSoftKeyboard() &&
                    (kind == PointerDeviceKind.touch ||
                        kind == PointerDeviceKind.stylus)) {
                  intent.focusNode.unfocus();
                }
                return null;
              },
            ),
      },
      child: widget.child,
    );
    // One shape either way: the bar coming up must not rebuild the screen
    // (and drop the focus) it sits on. The screens shrink by the bar too, so
    // it never covers the box.
    return Stack(
      children: [
        Positioned.fill(
          child: MediaQuery(
            data: done
                ? media.copyWith(
                    viewInsets: media.viewInsets.copyWith(
                      bottom: keyboard + KeyboardCloser.barHeight,
                    ),
                  )
                : media,
            child: child,
          ),
        ),
        if (done)
          Positioned(
            left: 0,
            right: 0,
            bottom: keyboard,
            height: KeyboardCloser.barHeight,
            child: TextFieldTapRegion(
              child: Material(
                color: Theme.of(context).colorScheme.surfaceContainerHigh,
                child: Align(
                  alignment: Alignment.centerRight,
                  child: TextButton(
                    key: const Key('keyboard-done'),
                    onPressed: () =>
                        FocusManager.instance.primaryFocus?.unfocus(),
                    child: const Text('Done'),
                  ),
                ),
              ),
            ),
          ),
      ],
    );
  }
}

/// What sits under a thread (a composer with its attachments, a reply
/// preview) takes at most [share] of the thread's [height]; past that it
/// scrolls inside itself with its bottom, the box being typed in, in view.
///
/// Bar, 01a23c43 (12-03): on an iPhone Duo's cover an attachment grew EzAI's
/// composer until the box itself was pushed off the screen ("bottom
/// overflowed by 50 pixels"), and the keyboard only made it worse.
class ComposerRoom extends StatelessWidget {
  const ComposerRoom({
    super.key,
    required this.height,
    required this.child,
    this.share = 0.6,
  });

  final double height;
  final Widget child;
  final double share;

  @override
  Widget build(BuildContext context) => ConstrainedBox(
    constraints: BoxConstraints(
      maxHeight: height.isFinite ? height * share : double.infinity,
    ),
    child: SingleChildScrollView(reverse: true, primary: false, child: child),
  );
}
