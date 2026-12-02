import 'package:ezbizi_client/core/soft_keyboard.dart';
import 'package:ezbizi_client/widgets/list_search.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Mobile review 12-02 (Work Hours › Paid Time Off › Balances, Android
/// 411×923): typing in the search stopped the field just above the keyboard
/// and every row it narrowed was under it.
void main() {
  Future<void> typeIn(WidgetTester tester, Size size, double keyboard) async {
    tester.view.physicalSize = size;
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: ListView(
            children: [
              SizedBox(height: size.height * 0.6), // What sits above.
              const ListSearch(hint: 'Search people'),
              for (var i = 0; i < 20; i++)
                SizedBox(height: 56, child: Text('row $i')),
            ],
          ),
        ),
      ),
    );
    await tester.tap(find.byType(TextField));
    await tester.pump();
    tester.view.viewInsets = FakeViewPadding(bottom: keyboard);
    addTearDown(tester.view.resetViewInsets);
    await tester.pumpAndSettle();
  }

  testWidgets('on a phone the rows stay between the search and the keyboard', (
    tester,
  ) async {
    await typeIn(tester, const Size(411, 923), 330);
    expect(find.byType(TextField).hitTestable(), findsOneWidget);
    expect(find.text('row 2').hitTestable(), findsOneWidget);
  });

  testWidgets('so does a Duo cover', (tester) async {
    await typeIn(tester, const Size(466, 678), 300);
    expect(find.byType(TextField).hitTestable(), findsOneWidget);
    expect(find.text('row 0').hitTestable(), findsOneWidget);
  });

  testWidgets('a phone on its side keeps the field itself in view', (
    tester,
  ) async {
    await typeIn(tester, const Size(923, 411), 200);
    expect(find.byType(TextField).hitTestable(), findsOneWidget);
  });

  testWidgets('a desk does not scroll the page on a click', (tester) async {
    final was = hasSoftKeyboard;
    hasSoftKeyboard = () => false;
    addTearDown(() => hasSoftKeyboard = was);
    await typeIn(tester, const Size(1280, 800), 0);
    final list = tester.state<ScrollableState>(find.byType(Scrollable).first);
    expect(list.position.pixels, 0);
  });
}
