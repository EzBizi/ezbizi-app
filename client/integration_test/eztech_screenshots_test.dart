// App Store screenshots for EzTech, the technicians' companion app, on a
// simulator. Run by scripts/store-screenshots.sh --eztech --device <udid> <set>.
//
// Signed in as the demo tenant (SHOT_EMAIL / SHOT_PASSWORD from the relay's
// screenshot.env), never a real company: these go on a public product page.
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

import 'package:ezbizi_client/main_eztech.dart' as app;

void main() {
  final binding = IntegrationTestWidgetsFlutterBinding.ensureInitialized();
  const email = String.fromEnvironment('SHOT_EMAIL');
  const password = String.fromEnvironment('SHOT_PASSWORD');

  testWidgets('EzTech App Store screenshots', (tester) async {
    expect(email, isNotEmpty, reason: 'pass --dart-define=SHOT_EMAIL=');

    // The app polls, so it never settles; wait by the clock.
    Future<void> settle([int s = 3]) async {
      final end = DateTime.now().add(Duration(seconds: s));
      while (DateTime.now().isBefore(end)) {
        await tester.pump(const Duration(milliseconds: 100));
      }
    }

    Future<void> waitFor(Finder f) async {
      for (var i = 0; i < 20 && f.evaluate().isEmpty; i++) {
        await settle(1);
      }
      if (f.evaluate().isEmpty) {
        // ignore: avoid_print
        print(
          '  missing $f; texts: ${find.byType(Text).evaluate().map((e) => (e.widget as Text).data).take(40).toList()}',
        );
      }
    }

    // App errors are logged, not fatal; a harness expect() still fails.
    final testOnError = FlutterError.onError;
    addTearDown(() => FlutterError.onError = testOnError);
    FlutterError.onError = (d) {
      if (d.exception is TestFailure) return testOnError?.call(d);
      // ignore: avoid_print
      print(
        '  app error, run continues: ${d.exceptionAsString().split('\n').first}',
      );
    };

    await app.main();
    if (!kIsWeb && Platform.isAndroid) {
      await binding.convertFlutterSurfaceToImage();
    }
    for (var i = 0; i < 30 && find.text('Sign in').evaluate().isEmpty; i++) {
      await settle(1);
    }

    final fields = find.byType(TextField);
    expect(
      fields,
      findsAtLeastNWidgets(2),
      reason: 'the sign-in form should be up',
    );
    await tester.enterText(fields.at(0), email);
    await tester.enterText(fields.at(1), password);
    await tester.tap(find.text('Sign in').last);
    await settle(10);
    expect(find.text('Sign in'), findsNothing, reason: 'still on sign-in');

    // Home: the clock card, the field strip and the four tiles.
    await waitFor(find.text('My profile').hitTestable());
    await binding.takeScreenshot('01-home');

    Future<void> open(String label, String shot) async {
      final f = find.text(label).hitTestable();
      await waitFor(f);
      if (f.evaluate().isEmpty) return;
      await tester.tap(f.last);
      await settle(5);
      await binding.takeScreenshot(shot);
    }

    Future<void> home() async {
      final back = find.text('Home').hitTestable();
      if (back.evaluate().isNotEmpty) await tester.tap(back.first);
      await settle(3);
    }

    await open('Inspect', '02-new-inspection');
    await home();
    await open('Review QR', '03-review-qr');
    await home();
    await open('Reports', '04-reports');
    await home();
    await open('Clock', '05-clock');

    FlutterError.onError = testOnError;
  });
}
