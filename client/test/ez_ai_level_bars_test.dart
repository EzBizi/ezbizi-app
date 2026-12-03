import 'dart:async';

import 'package:ezbizi_client/widgets/ez_ai_presence.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  // Health sweep 12-03: a fixed-length list threw on every mic level.
  testWidgets('the level bars take a level from the mic', (tester) async {
    final levels = StreamController<double>();
    await tester.pumpWidget(
      MaterialApp(home: Scaffold(body: EzAiLevelBars(levels: levels.stream))),
    );
    levels.add(0.8);
    levels.add(0.3);
    await tester.pump();
    expect(tester.takeException(), isNull);
    expect(find.byKey(const ValueKey('ez-ai-levels')), findsOneWidget);
    await levels.close();
  });
}
