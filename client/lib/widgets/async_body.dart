import 'package:flutter/material.dart';

import '../core/soft_keyboard.dart';
import '../core/theme.dart';
import 'error_note.dart';
import 'loading_skeleton.dart';

/// Loading / failed / loaded, in one place.
///
/// Every control-plane screen is the same shape: fetch a list, show a spinner,
/// show the server's message if it fails, otherwise show the content. Four
/// copies of that would be four chances for one screen to swallow an error and
/// render an empty list that looks like "no results".
///
/// ── What [loading] means ─────────────────────────────────────────
///
/// It means "there is nothing on screen yet", NOT "a request is in flight".
/// Every screen used to set its flag true at the top of every fetch, so saving
/// one field tore the whole page down to this spinner and rebuilt it from a
/// fresh request — the owner's complaint that the app "reloads for every
/// change". A refresh after a save, a delete or a toggle keeps what is already
/// rendered and swaps it when the new data lands. Only a first load and a retry
/// after a failure have nothing to preserve, and those are the two cases where
/// a spinner is the honest thing to draw.
///
/// Each caller works out which case it is in by asking whether it is holding
/// anything — typically `_loading = <what it renders>.isEmpty` at the top of
/// its `_load()`. That is deliberately not a `quietly:` parameter threaded
/// through every call site: the screen already knows, and a flag somebody has
/// to remember to pass is a flag somebody will forget.
class AsyncBody extends StatelessWidget {
  const AsyncBody({
    super.key,
    required this.loading,
    required this.error,
    required this.onRetry,
    required this.child,
    this.skeleton = true,
    this.refreshing = false,
  });

  /// A new answer is on its way while the old rows are still on screen
  /// (a filter changed). They are dimmed and not clickable under a thin
  /// progress line, so the screen never passes them off as the new filter's
  /// (Muse audit 4A).
  final bool refreshing;

  final bool loading;
  final String? error;
  final VoidCallback onRetry;
  final Widget child;

  /// Grey rows shaped like a list instead of a spinner. On by default since
  /// the mobile review of 2026-11-13 (P2, mobile-review-fixes.html §4 A): a
  /// lone spinner on an empty page read as a hang, and the rows mean nothing
  /// jumps when the data lands. False only for a body that is not a list.
  final bool skeleton;

  @override
  Widget build(BuildContext context) {
    if (loading) {
      if (skeleton) return const LoadingSkeleton();
      return const Center(child: CircularProgressIndicator());
    }

    if (error != null) {
      return Center(
        // Scrolls in a short pane: at 320 x 700 with large text the note and
        // Try again were taller than a phone's list area (UI pass 11-16).
        child: SingleChildScrollView(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 420),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                ErrorNote(error!),
                const SizedBox(height: 12),
                OutlinedButton(
                  onPressed: onRetry,
                  child: const Text('Try again'),
                ),
              ],
            ),
          ),
        ),
      );
    }

    if (!refreshing) return child;

    return Stack(
      children: [
        IgnorePointer(child: Opacity(opacity: 0.4, child: child)),
        const Positioned(
          left: 0,
          right: 0,
          top: 0,
          child: LinearProgressIndicator(minHeight: 2),
        ),
      ],
    );
  }
}

/// A list screen's header over its list. On a phone the header scrolls away
/// with the list; on anything larger it stays put above it.
///
/// Measured on a 411px Android phone: Customers' note, buttons, search and
/// filters stood over the list and took 470 of the 800 pixels under the app
/// bar, and Fleet's nine chips took 370. Only what was left scrolled.
///
/// [list] must not bring its own ScrollController: NestedScrollView reaches it
/// through the PrimaryScrollController, which is re-offered below for every
/// platform because Flutter only hands it down automatically on mobile ones,
/// and a narrow desktop window takes this path too.
class HeaderAboveList extends StatelessWidget {
  const HeaderAboveList({super.key, required this.header, required this.list});

  /// What a fixed header always leaves its list: two rows.
  static const double _listFloor = 120;

  final Widget header;
  final Widget list;

  @override
  Widget build(BuildContext context) {
    // The window's width, not this widget's: a desktop screen beside the
    // navigation rail is narrower than 600 and is not short of height.
    //
    // Never a NestedScrollView inside another one's body: the inner one takes
    // the outer's inner controller as its parent and the two overflowed the
    // stack (Inventory > Orders on a phone, mobile review 11-24). Nested, it
    // is a plain column; the outer one already scrolls.
    //
    // And short windows scroll too: a phone on its side is 923 wide but ~250
    // tall under the bars, and the fixed header overflowed by 136 px
    // (Android landscape, mobile review 11-24).
    //
    // A touch screen short of a desk's size scrolls its header too: on an
    // iPhone Duo (669 or 951 wide) Voicemail's fixed filters took the screen
    // and the list could not be reached (suggestion 01a2320e, 12-01). A desk
    // and a large tablet keep the fixed header.
    final nested = context.getInheritedWidgetOfExactType<_ScrollingHeader>();
    final size = MediaQuery.sizeOf(context);
    final touchSmall =
        hasSoftKeyboard() && (size.width < 900 || size.height < 700);
    if ((size.width >= 600 && size.height >= 560 && !touchSmall) ||
        nested != null) {
      // The window keeps its size when the keyboard comes up: on the unfolded
      // Duo (951 wide, 405 left above the keyboard) Customers' header took it
      // all and the list got 0 (mobile review 11-25). So the header always
      // sits in a scroll view that leaves the list [_listFloor]: always, so
      // the keyboard coming up never rebuilds the box being typed in.
      return LayoutBuilder(
        builder: (context, box) => Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            ConstrainedBox(
              constraints: BoxConstraints(
                maxHeight: box.maxHeight.isFinite
                    ? (box.maxHeight - _listFloor).clamp(0, box.maxHeight)
                    : double.infinity,
              ),
              child: SingleChildScrollView(primary: false, child: header),
            ),
            Expanded(child: list),
          ],
        ),
      );
    }

    // Floating: any scroll back up brings the header back. Scrolled with the
    // body alone, a short section (HR's Pay, one card) left an empty screen
    // with the name, Back and the section tabs all gone (phone audit
    // 2026-11-04, Section 3 #5).
    //
    // Capped like the fixed header: Flutter's SliverFloatingHeader aligns a
    // header taller than its viewport by its BOTTOM, so at the top its first
    // rows sat above the screen and could not be reached (Voicemail's
    // mailboxes on the Duo's cover, 311 header in 273, 12-02). Capped, it
    // scrolls inside itself and the list keeps [_listFloor] to drag.
    return _ScrollingHeader(
      child: LayoutBuilder(
        builder: (context, box) => NestedScrollView(
          floatHeaderSlivers: true,
          headerSliverBuilder: (context, _) => [
            SliverFloatingHeader(
              child: ConstrainedBox(
                constraints: BoxConstraints(
                  maxHeight: box.maxHeight.isFinite
                      ? (box.maxHeight - _listFloor).clamp(0, box.maxHeight)
                      : double.infinity,
                ),
                // Opaque: floating back in mid-list it is drawn OVER the
                // rows, which showed through it (mobile review 12-03).
                child: ColoredBox(
                  color: Theme.of(context).scaffoldBackgroundColor,
                  child: SingleChildScrollView(primary: false, child: header),
                ),
              ),
            ),
          ],
          body: Builder(
            builder: (context) => PrimaryScrollController(
              controller: PrimaryScrollController.of(context),
              automaticallyInheritForPlatforms: TargetPlatform.values.toSet(),
              child: list,
            ),
          ),
        ),
      ),
    );
  }
}

/// Marks the body of a HeaderAboveList that scrolls its header.
class _ScrollingHeader extends InheritedWidget {
  const _ScrollingHeader({required super.child});

  @override
  bool updateShouldNotify(_ScrollingHeader oldWidget) => false;
}

/// A screen heading with an optional action on the right.
///
/// ── Why the action drops below on a narrow screen ────────────────
///
/// R7: this has to work on a phone, and as a plain Row it did not. A button
/// keeps its intrinsic width in a Row and `Expanded` takes what is left, so at
/// 375px the paragraph beside it was laid out into a column a few characters
/// wide. Measured, on the Contracts tab: a header 1270px tall inside a 900px
/// window, overflowing by 370 and taking the list with it. Every screen using
/// this had the same header, so every one of them was broken at that width.
///
/// Below the threshold the action goes under the text and gets the full width
/// instead. That is a real breakpoint rather than a guess: it is roughly where
/// the note stops having room for a readable line beside a button.
class PanelHeader extends StatelessWidget {
  const PanelHeader({super.key, this.title, required this.note, this.action});

  /// The heading, or null when something above has already said it.
  ///
  /// Optional since the shell began drawing every module's name at the top of
  /// the page. Fifteen call sites were repeating what was already on screen —
  /// four the module's own name ("Customers" under "Customers"), eleven their
  /// own tab's label ("Records" under a highlighted Records chip). The NOTE is
  /// what those headers were really carrying: it holds the live count and the
  /// sentence explaining the list, and it is never redundant.
  final String? title;
  final String note;
  final Widget? action;

  /// Below this the action goes under the heading rather than beside it.
  static const double _besideAbove = 620;

  @override
  Widget build(BuildContext context) {
    final text = Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (title != null) ...[
          Text(title!, style: Theme.of(context).textTheme.headlineMedium),
          const SizedBox(height: 4),
        ],
        Text(note, style: Theme.of(context).textTheme.bodyMedium),
      ],
    );

    final gutter = Gutter.of(context);
    return Padding(
      padding: EdgeInsets.fromLTRB(gutter, 8, gutter, 12),
      child: LayoutBuilder(
        builder: (context, constraints) {
          if (action == null) return text;

          if (constraints.maxWidth < _besideAbove) {
            return Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                text,
                const SizedBox(height: 12),
                // Aligned to the start, so it reads as the next thing to do
                // rather than as a control floating off the right edge.
                Align(alignment: Alignment.centerLeft, child: action!),
              ],
            );
          }

          return Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(child: text),
              const SizedBox(width: 16),
              // ── The action has to be BOUNDED, not merely placed ──
              //
              // A non-flex child of a Row is handed unbounded width. For a
              // single button that is harmless — it takes its intrinsic width
              // and `Expanded` gets the rest. For an action that can WRAP it is
              // the whole bug: a Wrap given infinite width never wraps, so the
              // Customers screen's three controls laid out at their full 571px
              // in one line and squeezed the note to 64px, 787px tall inside a
              // 600px window. The stack-below-620 rule did not catch it because
              // 700px is above 620.
              //
              // A cap rather than `Flexible`: two flex children split the free
              // space by their factors, so `Flexible` would hold the action to
              // half the header even on a wide screen where the note wants the
              // room and one button needs 150px. `maxWidth` only ever binds
              // when the action is genuinely wide, and then it is what lets the
              // Wrap do its job.
              //
              // 55% rather than half. The action is the denser content — three
              // controls against a paragraph — and a note reading two words a
              // line is the failure being fixed, so the tie goes to the text
              // only after the action has what it needs.
              ConstrainedBox(
                constraints: BoxConstraints(
                  maxWidth: constraints.maxWidth * 0.55,
                ),
                child: action!,
              ),
            ],
          );
        },
      ),
    );
  }
}
