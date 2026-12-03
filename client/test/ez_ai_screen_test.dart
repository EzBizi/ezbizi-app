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

/// EzAI is the only AI module (Jose 12-02): Chat, and Knowledge where AI
/// Assistance's tabs now live; an old AI Assistance link lands on Knowledge.
void main() {
  Future<void> pump(
    WidgetTester tester,
    List<String> modules, {
    Widget? suggestions,
  }) async {
    tester.view.physicalSize = const Size(1400, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final api = ApiClient(
      client: MockClient((r) async {
        if (r.url.path.endsWith('/me')) {
          return http.Response(
            jsonEncode({
              'data': {
                'id': 'u-1',
                'name': 'Merav',
                'email': 'm@example.com',
                'has_avatar': false,
                'role': {'id': 'r', 'name': 'Lead Accounting'},
                'permissions': [
                  'ask_ezbizi.view',
                  'ai_assistance.view',
                  'ai_assistance.library.view',
                ],
                'modules': [
                  for (final m in modules)
                    {
                      'key': m,
                      'label': m,
                      'available': true,
                      'reachable': true,
                      if (m == 'ai_assistance') 'parent': 'ask_ezbizi',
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
            }),
            200,
            headers: {'content-type': 'application/json'},
          );
        }
        return http.Response(
          jsonEncode({'data': const []}),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
    final session = Session(api);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: EzAiScreen(
            api: api,
            session: session,
            suggestions: suggestions,
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('Chat and Knowledge; an old AI Assistance link opens Knowledge', (
    tester,
  ) async {
    addTearDown(() => DeepLinks.childTab.value = null);
    DeepLinks.childTab.value = 'ai_assistance';
    await pump(tester, ['ask_ezbizi', 'ai_assistance']);

    expect(find.byKey(const ValueKey('ez-ai-tabs')), findsOneWidget);
    expect(find.text('Chat'), findsOneWidget);
    expect(find.text('AI Knowledge'), findsOneWidget);
    expect(DeepLinks.childTab.value, isNull, reason: 'the link was taken');
    expect(find.byKey(const ValueKey('ask-threads')), findsNothing);
  });

  testWidgets('without any Knowledge tab it is the chat alone', (tester) async {
    await pump(tester, ['ask_ezbizi']);
    expect(find.byKey(const ValueKey('ez-ai-tabs')), findsNothing);
    expect(find.byKey(const ValueKey('ask-threads')), findsOneWidget);
  });

  // Bar 01a23ccf (12-03): Suggestions folds into EzAI, for everyone.
  testWidgets('Suggestions is a tab of EzAI; its old link opens it', (
    tester,
  ) async {
    addTearDown(() => DeepLinks.childTab.value = null);
    DeepLinks.childTab.value = 'suggestions';
    await pump(
      tester,
      ['ask_ezbizi'],
      suggestions: const Text('my-suggestions', key: ValueKey('sugg')),
    );
    expect(find.text('Suggestions'), findsOneWidget);
    expect(DeepLinks.childTab.value, isNull);
    expect(find.byKey(const ValueKey('sugg')), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-threads')), findsNothing);
  });

  testWidgets('without EzAI, EzAI is Suggestions alone', (tester) async {
    await pump(
      tester,
      const [],
      suggestions: const Text('my-suggestions', key: ValueKey('sugg')),
    );
    expect(find.byKey(const ValueKey('ez-ai-tabs')), findsNothing);
    expect(find.byKey(const ValueKey('sugg')), findsOneWidget);
  });
}
