import 'package:ezbizi_client/core/files.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Bar 12-02: on an iPhone, attaching in Suggestions offered Files only, so a
/// screenshot could not be sent. A phone asks Photo Library / Take Photo /
/// Files; a non-picture accept, and the desktop, keep the file dialog.
void main() {
  Future<void> pump(WidgetTester tester, String accept, List<String> log) =>
      tester.pumpWidget(
        MaterialApp(
          home: Builder(
            builder: (context) => TextButton(
              onPressed: () async {
                final picked = await Files.pickFrom(context, accept: accept);
                log.add(picked?.name ?? 'none');
              },
              child: const Text('Attach'),
            ),
          ),
        ),
      );

  testWidgets('a phone asks where the picture comes from', (tester) async {
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    addTearDown(() => debugDefaultTargetPlatformOverride = null);
    final log = <String>[];
    await pump(tester, '.png,.jpg,.pdf', log);

    await tester.tap(find.text('Attach'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('attach-library')), findsOneWidget);
    expect(find.byKey(const ValueKey('attach-camera')), findsOneWidget);
    expect(find.byKey(const ValueKey('attach-files')), findsOneWidget);

    // Dismissed: nothing picked, nothing sent.
    await tester.tapAt(const Offset(10, 10));
    await tester.pumpAndSettle();
    expect(log, ['none']);
    debugDefaultTargetPlatformOverride = null;
  });
}
