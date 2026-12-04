import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/deep_links.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/ez_ai_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// EzAI is one screen with three modes, each for who holds it (Jose 12-03,
/// "worried about permissions"): Assistant (ask_ezbizi.view), Build (the
/// build grant), Suggestions (everyone). No tabs: AI Knowledge is Settings'.
void main() {
  late List<http.Request> sent;

  Future<void> pump(WidgetTester tester, List<String> permissions) async {
    tester.view.physicalSize = const Size(1400, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    sent = [];
    http.Response json(Object body, [int status = 200]) => http.Response(
      jsonEncode(body),
      status,
      headers: {'content-type': 'application/json'},
    );
    final api = ApiClient(
      client: MockClient((r) async {
        sent.add(r);
        final path = r.url.path;
        if (path.endsWith('/me')) {
          return json({
            'data': {
              'id': 'u-1',
              'name': 'Bar',
              'email': 'b@example.com',
              'has_avatar': false,
              'role': {'id': 'r', 'name': 'Tech'},
              'permissions': permissions,
              'modules': [
                {
                  'key': 'ask_ezbizi',
                  'label': 'EzAI',
                  'available': true,
                  'reachable': permissions.contains('ask_ezbizi.view'),
                },
                {
                  'key': 'ai_assistance',
                  'label': 'AI Knowledge',
                  'parent': 'ask_ezbizi',
                  'available': true,
                  'reachable': true,
                },
              ],
              'preferences': <String, dynamic>{},
              'organization': {
                'id': 'org-1',
                'name': 'A1-Group',
                'franchise_label': 'Franchise',
                'is_read_only': false,
              },
              'scope': {
                'type': 'organization',
                'id': 'org-1',
                'label': 'A1-Group',
                'path': ['A1-Group'],
              },
              'companies': <Object>[],
              'franchises': <Object>[],
            },
          });
        }
        if (path.endsWith('/suggestions') && r.method == 'POST') {
          return json({
            'data': {'id': 'sg-2'},
          }, 201);
        }
        if (path.endsWith('/suggestions')) {
          return json({
            'data': [
              {
                'id': 'sg-1',
                'body': 'Add a tip line on invoices',
                'status': 'approved',
                'progress': 'live',
                'steps': {
                  'sent': '2026-12-02T15:00:00Z',
                  'approved': '2026-12-03T10:00:00Z',
                  'live': '2026-12-04T18:00:00Z',
                },
                'release_version': '0.0.0701',
                'decision_note': 'Thanks, Bar.',
                'files': <Object>[],
                'created_at': '2026-12-02T15:00:00Z',
                'decided_at': '2026-12-03T10:00:00Z',
              },
            ],
          });
        }
        if (path.endsWith('/ask/threads')) {
          return json({
            'data': [
              {'id': 't-1', 'title': 'Jobs this week', 'mode': 'assistant'},
            ],
          });
        }
        return json({'data': const []});
      }),
    );
    final session = Session(api);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: EzAiScreen(api: api, session: session),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  Future<Set<String>> modes(WidgetTester tester) async {
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    final toggle = find.byKey(const ValueKey('ask-mode-toggle'));
    if (toggle.evaluate().isEmpty) return {};
    return {
      for (final s in tester.widget<SegmentedButton<String>>(toggle).segments)
        s.value,
    };
  }

  testWidgets('without EzAI: Suggestions only, no switch, and the EzAI '
      'conversations are never asked for', (tester) async {
    await pump(tester, const []);
    expect(find.text('Suggest a change'), findsOneWidget);
    expect(await modes(tester), isEmpty);
    expect(sent.where((r) => r.url.path.endsWith('/ask/threads')), isEmpty);
    expect(find.text('AI Knowledge'), findsNothing);

    // Their suggestion is a conversation, with its lightbulb and status.
    expect(find.text('Add a tip line on invoices'), findsOneWidget);
    expect(find.byIcon(Icons.lightbulb_outline), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('ask-thread-s:sg-1')));
    await tester.pumpAndSettle();
    // B (Jose 12-04): the thread is the timeline; live with its release.
    expect(find.byKey(const ValueKey('ask-step-sent')), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-live-card')), findsOneWidget);
    expect(find.text('Live in 0.0.0701'), findsOneWidget);
    expect(find.textContaining('Thanks, Bar.'), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-suggestion-note')), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-composer')), findsNothing);
    // Not a dead end (Jose 12-04): New suggestion opens a fresh one.
    await tester.tap(find.text('New suggestion'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-composer')), findsOneWidget);
    expect(find.text('Suggest a change…'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('ask-thread-s:sg-1')));
    await tester.pumpAndSettle();

    // A new one files the same suggestion record as before.
    await tester.tap(find.text('Suggest a change'));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('ask-composer')),
      'Dark mode, please',
    );
    await tester.tap(find.byKey(const ValueKey('ask-send')));
    await tester.pumpAndSettle();
    final post = sent.where((r) => r.method == 'POST').single;
    expect(post.url.path, endsWith('/suggestions'));
    expect(latin1.decode(post.bodyBytes), contains('Dark mode, please'));
  });

  testWidgets('with EzAI: Assistant and Suggestions, never Build', (
    tester,
  ) async {
    await pump(tester, const ['ask_ezbizi.view']);
    expect(await modes(tester), {'assistant', 'suggestion'});
    expect(find.text('Jobs this week'), findsOneWidget);
    expect(find.text('Add a tip line on invoices'), findsOneWidget);
    expect(find.text('AI Knowledge'), findsNothing);
  });

  testWidgets('a builder: all three', (tester) async {
    await pump(tester, const ['ask_ezbizi.view', 'ask_ezbizi.build']);
    expect(await modes(tester), {'assistant', 'build', 'suggestion'});
  });

  testWidgets("a suggestion's link opens its conversation", (tester) async {
    addTearDown(() => DeepLinks.pending.value = null);
    DeepLinks.open(
      const DeepLink(module: 'suggestions', type: 'suggestion', id: 'sg-1'),
    );
    await pump(tester, const []);
    expect(find.text('Live in 0.0.0701'), findsOneWidget);
    expect(DeepLinks.pending.value, isNull);
  });
}
