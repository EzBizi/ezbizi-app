import 'package:ezbizi_client/widgets/tab_bar_like.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Bar, suggestion 01a23c49 (12-03): on a phone the tab strips slide away
/// while the page is scrolled down and come back on the way up.
void main() {
  testWidgets('a strip folds while the page is scrolled away, and returns', (
    tester,
  ) async {
    var selected = 0;
    Future<void> pump(bool away) => tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: PageScrolledAway(
            away: away,
            child: Column(
              children: [
                TabBarLike(
                  labels: const [('One', Icons.abc), ('Two', Icons.abc)],
                  selected: selected,
                  onSelected: (i) => selected = i,
                ),
              ],
            ),
          ),
        ),
      ),
    );
    await pump(false);
    await tester.pumpAndSettle();
    final open = tester.getSize(find.byType(TabBarLike)).height;
    expect(open, greaterThan(20));
    await pump(true);
    await tester.pumpAndSettle();
    expect(tester.getSize(find.byType(TabBarLike)).height, 0);
    expect(find.text('One').hitTestable(), findsNothing);
    await pump(false);
    await tester.pumpAndSettle();
    expect(tester.getSize(find.byType(TabBarLike)).height, open);
  });
}
