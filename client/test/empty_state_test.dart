import 'package:ezbizi_client/core/soft_keyboard.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/widgets/empty_state.dart';
import 'package:ezbizi_client/widgets/async_body.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// UI queue 70: the next step is a button, full width on a phone, and only
/// for someone who may take it.
void main() {
  Future<void> pump(
    WidgetTester tester,
    double width, {
    bool may = true,
  }) async {
    tester.view.physicalSize = Size(width, 800);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: EmptyState(
            icon: Icons.phone_outlined,
            title: 'No phone lines yet',
            message: 'Calls and texts come in on a line.',
            actionLabel: 'Add a phone line',
            onAction: may ? () {} : null,
            otherwise: 'An owner can add one.',
          ),
        ),
      ),
    );
  }

  testWidgets('on a phone the button spans the width', (tester) async {
    await pump(tester, 375);
    final button = tester.getSize(find.byType(FilledButton)).width;
    expect(button, 375 - 48); // The width, less the padding.
    expect(tester.takeException(), isNull);
  });

  testWidgets('on a desk the button is its own size', (tester) async {
    await pump(tester, 1200);
    expect(
      tester.getSize(find.byType(FilledButton)).width,
      lessThan(440),
    ); // Not the column.
  });

  testWidgets('no button for someone who may not, and it says who can', (
    tester,
  ) async {
    await pump(tester, 1200, may: false);
    expect(find.byType(FilledButton), findsNothing);
    expect(find.text('An owner can add one.'), findsOneWidget);
  });

  // Mobile review 11-24: inside HeaderAboveList's NestedScrollView on iOS an
  // empty state that took the page's scroll controller overflowed the stack
  // ("could not be drawn", Inventory > Orders on an iPhone Duo). It scrolls on
  // its own controller.
  testWidgets('its scroll view never takes the page scroller', (tester) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(
          body: EmptyState(icon: Icons.inbox, title: 'None', message: 'Yet.'),
        ),
      ),
    );
    final scroll = tester.widget<SingleChildScrollView>(
      find.descendant(
        of: find.byType(EmptyState),
        matching: find.byType(SingleChildScrollView),
      ),
    );
    expect(scroll.primary, isFalse);
  });

  // Mobile review 11-24: Inventory > Orders put a HeaderAboveList inside the
  // one InventorySplitScaffold already draws. Two NestedScrollViews, the
  // inner taking the outer's controller, overflowed the stack on "Add
  // purchase order". Nested, the inner one is a plain column.
  testWidgets('a HeaderAboveList inside another adds no second scroller', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(390, 800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: HeaderAboveList(
            header: const Text('outer'),
            list: HeaderAboveList(
              header: const Text('inner'),
              list: ListView(children: const [Text('row')]),
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.byType(NestedScrollView), findsOneWidget);
    expect(find.text('inner'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  // Mobile review 11-24: a phone on its side is 923 wide but short, and the
  // fixed header overflowed by 136 px. Short windows scroll the header too.
  testWidgets('a wide but short window scrolls the header', (tester) async {
    tester.view.physicalSize = const Size(923, 300);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: HeaderAboveList(
            header: const SizedBox(height: 400, child: Text('tall header')),
            list: ListView(children: const [Text('row')]),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    expect(find.byType(NestedScrollView), findsOneWidget);
  });

  // Mobile review 11-25: the unfolded Duo is 951 wide and keeps 405 above its
  // keyboard. Customers' header took it all: the list got 0 and overflowed.
  // The header scrolls within what leaves the list two rows, and the box
  // being typed in keeps its focus (the tree is the same either way).
  // A desk-sized window (no on-screen keyboard of its own) keeps the fixed
  // header, capped so the list keeps two rows.
  testWidgets('typing on a wide window still leaves the list rows', (
    tester,
  ) async {
    final was = hasSoftKeyboard;
    hasSoftKeyboard = () => false;
    addTearDown(() => hasSoftKeyboard = was);
    tester.view.physicalSize = const Size(951, 669);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: HeaderAboveList(
            header: const Column(
              children: [
                TextField(key: Key('search')),
                SizedBox(height: 380),
              ],
            ),
            list: ListView(children: const [Text('row')]),
          ),
        ),
      ),
    );
    await tester.tap(find.byKey(const Key('search')));
    await tester.pump();
    tester.view.viewInsets = const FakeViewPadding(bottom: 264);
    addTearDown(tester.view.resetViewInsets);
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    expect(find.text('row').hitTestable(), findsOneWidget);
    final field = tester.state<EditableTextState>(find.byType(EditableText));
    expect(field.widget.focusNode.hasFocus, isTrue);
    expect(find.byType(NestedScrollView), findsNothing);
  });

  // Suggestion 01a2320e (Bar, an iPhone Duo, 12-01): at 951x669 on a touch
  // screen the fixed filters took the screen. There the header scrolls with
  // the list.
  testWidgets('a small touch screen scrolls the header with the list', (
    tester,
  ) async {
    final was = hasSoftKeyboard;
    hasSoftKeyboard = () => true;
    addTearDown(() => hasSoftKeyboard = was);
    tester.view.physicalSize = const Size(951, 669);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: HeaderAboveList(
            header: const Column(
              children: [
                TextField(key: Key('search')),
                SizedBox(key: Key('filters'), height: 700),
              ],
            ),
            list: ListView(children: const [Text('row')]),
          ),
        ),
      ),
    );
    expect(find.byType(NestedScrollView), findsOneWidget);
    final search = find.byKey(const Key('search'));
    expect(search.hitTestable(), findsOneWidget);
    await tester.drag(find.text('row'), const Offset(0, -500));
    await tester.pumpAndSettle();
    expect(search.hitTestable(), findsNothing, reason: 'the header stayed');
    expect(find.text('row').hitTestable(), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  // Voicemail on the Duo's cover (12-02): a floating header taller than its
  // screen was drawn bottom-aligned, so its first row sat above the top and
  // could not be reached. Capped, the first row is at the top and the list
  // keeps room to drag.
  testWidgets('a header taller than the screen keeps its first row', (
    tester,
  ) async {
    final was = hasSoftKeyboard;
    hasSoftKeyboard = () => true;
    addTearDown(() => hasSoftKeyboard = was);
    tester.view.physicalSize = const Size(466, 300);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: HeaderAboveList(
            header: const Column(
              children: [
                Text('first'),
                SizedBox(height: 400),
                TextField(key: Key('search')),
              ],
            ),
            list: ListView(children: const [Text('row')]),
          ),
        ),
      ),
    );
    expect(find.text('first').hitTestable(), findsOneWidget);
    expect(find.text('row').hitTestable(), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  // Mobile review 12-03: floating back in mid-list the header is drawn over
  // the rows, and with no background of its own they showed through it.
  testWidgets('a floating header is opaque over the rows', (tester) async {
    final was = hasSoftKeyboard;
    hasSoftKeyboard = () => true;
    addTearDown(() => hasSoftKeyboard = was);
    tester.view.physicalSize = const Size(411, 800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: HeaderAboveList(
            header: const SizedBox(height: 200, child: Text('header')),
            list: ListView(children: const [Text('row')]),
          ),
        ),
      ),
    );
    final box = tester.widget<ColoredBox>(
      find.ancestor(of: find.text('header'), matching: find.byType(ColoredBox)).first,
    );
    expect(box.color.a, 1, reason: 'the rows show through the header');
  });
}
