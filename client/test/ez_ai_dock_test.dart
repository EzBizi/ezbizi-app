import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/widgets/ez_ai_dock.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// EzAI follows you (Jose 12-02, option 1): a bubble; on a computer a 400 px
/// column beside the app (the app itself is not rebuilt); on a phone a
/// sheet; minimise keeps the conversation.
void main() {
  Future<Session> session() async {
    final api = ApiClient(
      client: MockClient(
        (r) async => http.Response(
          jsonEncode({'data': const []}),
          200,
          headers: {'content-type': 'application/json'},
        ),
      ),
    );
    return Session(api);
  }

  Future<void> pump(
    WidgetTester tester, {
    required bool phone,
    required Widget app,
    bool show = true,
  }) async {
    tester.view.physicalSize = phone
        ? const Size(390, 844)
        : const Size(1400, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final s = await session();
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: EzAiDock(
            api: s.api,
            session: s,
            show: show,
            phone: phone,
            child: app,
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('a computer docks the panel beside the app, which keeps its '
      'state', (tester) async {
    await pump(tester, phone: false, app: const _Counter());
    await tester.tap(find.byKey(const ValueKey('count')));
    await tester.pump();
    expect(find.text('1'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('ez-ai-bubble')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ez-ai-panel')), findsOneWidget);
    expect(
      tester.getSize(find.byKey(const ValueKey('ez-ai-panel'))).width,
      400,
    );
    expect(find.text('1'), findsOneWidget, reason: 'the app was not rebuilt');

    await tester.tap(find.byKey(const ValueKey('ez-ai-minimise')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ez-ai-pill')), findsOneWidget);
    expect(find.text('1'), findsOneWidget);
  });

  testWidgets('a phone opens a sheet over the lower part', (tester) async {
    await pump(tester, phone: true, app: const SizedBox.expand());
    await tester.tap(find.byKey(const ValueKey('ez-ai-bubble')));
    await tester.pumpAndSettle();
    final panel = tester.getRect(find.byKey(const ValueKey('ez-ai-panel')));
    expect(panel.width, 390);
    expect(panel.top, greaterThan(200));
    // Bar 12-03: bigger takes the whole screen, and back.
    await tester.tap(find.byKey(const ValueKey('ez-ai-expand')));
    await tester.pumpAndSettle();
    expect(tester.getRect(find.byKey(const ValueKey('ez-ai-panel'))).top, 0);
    await tester.tap(find.byKey(const ValueKey('ez-ai-expand')));
    await tester.pumpAndSettle();
    expect(tester.getRect(find.byKey(const ValueKey('ez-ai-panel'))).top, panel.top);
    await tester.tap(find.byKey(const ValueKey('ez-ai-close')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ez-ai-bubble')), findsOneWidget);
  });

  // Mobile review 12-02: on a phone the bubble sat on Paid Time Off's
  // search results while typing. It folds while the keyboard is up.
  testWidgets('on a phone the bubble steps aside while typing', (tester) async {
    await pump(tester, phone: true, app: const SizedBox.expand());
    expect(find.byKey(const ValueKey('ez-ai-bubble')), findsOneWidget);
    tester.view.viewInsets = const FakeViewPadding(bottom: 300);
    addTearDown(tester.view.resetViewInsets);
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ez-ai-bubble')), findsNothing);
    tester.view.resetViewInsets();
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ez-ai-bubble')), findsOneWidget);
  });

  testWidgets(
    'the bubble never covers a composer at the bottom (Mobile 12-03)',
    (tester) async {
      for (final phone in [true, false]) {
        // A chat composer as screens draw it: a 56 px field with mic and Send.
        await pump(
          tester,
          phone: phone,
          app: Column(
            children: [
              const Expanded(child: SizedBox()),
              Padding(
                key: const ValueKey('composer'),
                padding: const EdgeInsets.all(8),
                child: Row(
                  children: [
                    const Expanded(
                      child: SizedBox(height: 56, child: TextField()),
                    ),
                    IconButton(onPressed: () {}, icon: const Icon(Icons.mic)),
                    IconButton(onPressed: () {}, icon: const Icon(Icons.send)),
                  ],
                ),
              ),
            ],
          ),
        );
        final bubble = tester.getRect(
          find.byKey(const ValueKey('ez-ai-bubble')),
        );
        final composer = tester.getRect(find.byKey(const ValueKey('composer')));
        expect(
          bubble.overlaps(composer),
          isFalse,
          reason: phone ? 'phone' : 'computer',
        );
      }
    },
  );

  testWidgets('no bubble where it is not shown', (tester) async {
    await pump(tester, phone: false, app: const SizedBox.expand(), show: false);
    expect(find.byKey(const ValueKey('ez-ai-bubble')), findsNothing);
  });
}

class _Counter extends StatefulWidget {
  const _Counter();

  @override
  State<_Counter> createState() => _CounterState();
}

class _CounterState extends State<_Counter> {
  int _n = 0;

  @override
  Widget build(BuildContext context) => Center(
    child: TextButton(
      key: const ValueKey('count'),
      onPressed: () => setState(() => _n++),
      child: Text('$_n'),
    ),
  );
}
