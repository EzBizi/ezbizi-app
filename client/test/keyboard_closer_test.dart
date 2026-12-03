import 'package:ezbizi_client/core/soft_keyboard.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Bar, suggestion 01a238ec (12-02): "need to add option to close the
/// keyboard on mobile everywhere that has text box or input".
void main() {
  var tapped = 0;

  Future<void> pump(
    WidgetTester tester, {
    bool closer = true,
    TextInputType type = TextInputType.text,
    int? maxLines = 1,
    bool sendInRegion = false,
  }) async {
    tapped = 0;
    final send = ElevatedButton(
      onPressed: () => tapped++,
      child: const Text('Send'),
    );
    await tester.pumpWidget(
      MaterialApp(
        builder: closer
            ? (context, child) => KeyboardCloser(child: child!)
            : null,
        home: Scaffold(
          body: Column(
            children: [
              TextField(keyboardType: type, maxLines: maxLines),
              const SizedBox(height: 100),
              sendInRegion ? TextFieldTapRegion(child: send) : send,
            ],
          ),
        ),
      ),
    );
    await tester.tap(find.byType(TextField));
    await tester.pump();
  }

  bool focused(WidgetTester tester) => tester
      .state<EditableTextState>(find.byType(EditableText))
      .widget
      .focusNode
      .hasFocus;

  testWidgets('a tap outside the box closes it, and the tap still lands', (
    tester,
  ) async {
    await pump(tester);
    expect(focused(tester), isTrue);
    await tester.tap(find.text('Send'));
    await tester.pump();
    expect(tapped, 1);
    expect(focused(tester), isFalse);
  });

  testWidgets('without it a phone kept the keyboard (the control)', (
    tester,
  ) async {
    await pump(tester, closer: false);
    await tester.tap(find.text('Send'));
    await tester.pump();
    expect(focused(tester), isTrue);
  });

  testWidgets("a box's own controls keep it open", (tester) async {
    await pump(tester, sendInRegion: true);
    await tester.tap(find.text('Send'));
    await tester.pump();
    expect(tapped, 1);
    expect(focused(tester), isTrue);
  });

  group('on an iPhone', () {
    setUp(() => debugDefaultTargetPlatformOverride = TargetPlatform.iOS);
    tearDown(() => debugDefaultTargetPlatformOverride = null);

    Future<void> keyboardUp(WidgetTester tester) async {
      tester.view.viewInsets = const FakeViewPadding(bottom: 300);
      addTearDown(tester.view.resetViewInsets);
      await tester.pump();
    }

    testWidgets('a number pad gets Done, and Done closes it', (tester) async {
      await pump(tester, type: TextInputType.number);
      await keyboardUp(tester);
      expect(find.byKey(const Key('keyboard-done')), findsOneWidget);
      await tester.tap(find.byKey(const Key('keyboard-done')));
      await tester.pump();
      expect(focused(tester), isFalse);
      debugDefaultTargetPlatformOverride = null;
    });

    testWidgets('so does a phone pad', (tester) async {
      await pump(tester, type: TextInputType.phone);
      await keyboardUp(tester);
      expect(find.byKey(const Key('keyboard-done')), findsOneWidget);
      expect(focused(tester), isTrue, reason: 'the bar kept the focus');
      debugDefaultTargetPlatformOverride = null;
    });

    testWidgets('a multi-line box keeps Enter and gets no bar', (
      tester,
    ) async {
      await pump(tester, type: TextInputType.multiline, maxLines: null);
      await keyboardUp(tester);
      expect(find.byKey(const Key('keyboard-done')), findsNothing);
      debugDefaultTargetPlatformOverride = null;
    });
  });

  testWidgets('an Android number pad has its own key and gets no bar', (
    tester,
  ) async {
    await pump(tester, type: TextInputType.number);
    tester.view.viewInsets = const FakeViewPadding(bottom: 300);
    addTearDown(tester.view.resetViewInsets);
    await tester.pump();
    expect(find.byKey(const Key('keyboard-done')), findsNothing);
  });
}
