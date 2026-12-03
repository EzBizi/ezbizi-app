import 'package:ezbizi_client/widgets/phone_bottom_bar.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Jose 12-03, two iPhone screenshots: "there's a gap of unused space" under
/// the bottom bar. On an iPhone (34 pt home indicator) the labels sit just
/// above the indicator and the bar is no taller than it needs to be.
void main() {
  Future<void> pump(WidgetTester tester, List<String> labels) async {
    tester.view.physicalSize = const Size(402, 874);
    tester.view.devicePixelRatio = 1;
    tester.view.padding = const FakeViewPadding(top: 62, bottom: 34);
    tester.view.viewPadding = const FakeViewPadding(top: 62, bottom: 34);
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: const SizedBox.expand(key: Key('page')),
          bottomNavigationBar: PhoneBottomBar(
            selected: 0,
            items: [
              for (final l in labels) PhoneBarItem(icon: Icons.work, label: l),
            ],
          ),
        ),
      ),
    );
  }

  testWidgets('on an iPhone the labels sit just above the home indicator', (
    tester,
  ) async {
    await pump(tester, const ['Jobs', 'Scheduling', 'Leads', 'Comms', 'More']);
    final bar = tester.getRect(find.byType(PhoneBottomBar));
    expect(bar.bottom, 874, reason: 'the bar runs to the edge');
    expect(bar.height, lessThanOrEqualTo(PhoneBottomBar.height + 20));
    final label = tester.getRect(find.text('Scheduling'));
    expect(874 - label.bottom, lessThan(34), reason: 'a band under the labels');
    // The page stops where the bar starts: nothing floats with a gap.
    expect(tester.getRect(find.byKey(const Key('page'))).bottom, bar.top);
  });

  testWidgets('an Android gesture strip keeps all of its inset', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(411, 923);
    tester.view.devicePixelRatio = 1;
    tester.view.padding = const FakeViewPadding(bottom: 24);
    tester.view.viewPadding = const FakeViewPadding(bottom: 24);
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          bottomNavigationBar: PhoneBottomBar(
            selected: 0,
            items: const [PhoneBarItem(icon: Icons.work, label: 'Jobs')],
          ),
        ),
      ),
    );
    expect(923 - tester.getRect(find.text('Jobs')).bottom, greaterThan(24));
  });

  testWidgets('a two-word label keeps room for its second line', (
    tester,
  ) async {
    await pump(tester, const ['Task Board', 'Leads', 'More']);
    expect(tester.takeException(), isNull);
    expect(
      tester.getSize(find.byType(PhoneBottomBar)).height,
      PhoneBottomBar.twoLineHeight + 20,
    );
  });
}
