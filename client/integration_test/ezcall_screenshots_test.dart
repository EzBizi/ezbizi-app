// App Store screenshots for EzCall, the calls-and-texts companion, on a simulator.
// Run by scripts/store-screenshots.sh --ezcall --device <udid> <set>.
//
// Signed in as the demo tenant (SHOT_EMAIL / SHOT_PASSWORD from the relay's
// screenshot.env), never a real company: these go on a public product page.
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

import 'package:ezbizi_client/main_ezcall.dart' as app;

void main() {
  final binding = IntegrationTestWidgetsFlutterBinding.ensureInitialized();
  const email = String.fromEnvironment('SHOT_EMAIL');
  const password = String.fromEnvironment('SHOT_PASSWORD');

  testWidgets('EzCall App Store screenshots', (tester) async {
    expect(email, isNotEmpty, reason: 'pass --dart-define=SHOT_EMAIL=');

    // The app polls, so it never settles; wait by the clock.
    Future<void> settle([int s = 3]) async {
      final end = DateTime.now().add(Duration(seconds: s));
      while (DateTime.now().isBefore(end)) {
        await tester.pump(const Duration(milliseconds: 100));
      }
    }

    // App errors are logged, not fatal; a harness expect() still fails.
    final testOnError = FlutterError.onError;
    addTearDown(() => FlutterError.onError = testOnError);
    FlutterError.onError = (d) {
      if (d.exception is TestFailure) return testOnError?.call(d);
      // ignore: avoid_print
      print('  app error, run continues: ${d.exceptionAsString().split('\n').first}\n${d.stack.toString().split('\n').take(8).join('\n')}');
    };

    await app.main();
    // Android draws into a SurfaceView the screenshot path cannot read; swap
    // it first (same as store_screenshots_test.dart). Android only.
    if (!kIsWeb && Platform.isAndroid) {
      await binding.convertFlutterSurfaceToImage();
    }
    // Cold start on the iPad sim is slow; wait for the button, not the clock.
    for (var i = 0; i < 30 && find.text('Sign in').evaluate().isEmpty; i++) {
      await settle(1);
    }

    final fields = find.byType(TextField);
    expect(fields, findsAtLeastNWidgets(2), reason: 'the sign-in form should be up');
    await tester.enterText(fields.at(0), email);
    await tester.enterText(fields.at(1), password);
    final signIn = find.text('Sign in');
    if (signIn.evaluate().isEmpty) {
      // ignore: avoid_print
      print('  no Sign in; texts: ${find.byType(Text).evaluate().map((e) => (e.widget as Text).data).take(30).toList()}');
    }
    await tester.tap(signIn.last);
    await settle(10);
    expect(find.text('Sign in'), findsNothing, reason: 'still on sign-in');

    Future<void> waitFor(Finder f) async {
      for (var i = 0; i < 20 && f.evaluate().isEmpty; i++) {
        await settle(1);
      }
      // ignore: avoid_print
      if (f.evaluate().isEmpty) print('  missing $f; texts: ${find.byType(Text).evaluate().map((e) => (e.widget as Text).data).take(40).toList()}');
    }

    final bar = find.byKey(const ValueKey('ezcall-bar'));
    Future<void> tab(String label) async {
      await waitFor(bar);
      await tester.tap(find.descendant(of: bar, matching: find.text(label)));
      await settle(5);
    }

    await waitFor(bar);
    await settle(3);
    await binding.takeScreenshot('01-calls');

    await tab('Messages');
    await binding.takeScreenshot('02-messages');

    await tab('Voicemail');
    await binding.takeScreenshot('03-voicemail');

    await tab('You');
    await binding.takeScreenshot('04-you');

    FlutterError.onError = testOnError;
  });
}
