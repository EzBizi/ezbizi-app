import 'package:ezbizi_client/screens/task_board_settings.dart';
import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Rows 62/69 (Monday's gap review): conditional colouring and item height.
void main() {
  Map<String, dynamic> board(
    List<Map<String, dynamic>> rules, {
    String? height,
  }) => {
    'statuses': [
      {'key': 'stuck', 'label': 'Stuck'},
      {'key': 'done', 'label': 'Done'},
    ],
    'columns': [
      {
        'id': 'c-area',
        'name': 'Area',
        'type': 'status',
        'settings': {
          'options': [
            {'id': 'o1', 'label': 'Ohio', 'colour': '#000000'},
          ],
        },
      },
    ],
    'settings': {'colour_rules': rules, 'row_height': ?height},
  };

  test('the first rule a task meets gives its colour', () {
    final b = board([
      {'column': 'status', 'op': 'is', 'value': 'stuck', 'colour': '#E2445C'},
      {'column': 'c-area', 'op': 'is', 'value': 'Ohio', 'colour': '#00C875'},
    ]);
    expect(
      ruleColour(b, {
        'status': 'stuck',
        'values': {'c-area': 'o1'},
      })?.toARGB32(),
      0xFFE2445C,
    );
    expect(
      ruleColour(b, {
        'status': 'done',
        'values': {'c-area': 'o1'},
      })?.toARGB32(),
      0xFF00C875,
      reason: 'an option column matches by its label',
    );
    expect(ruleColour(b, {'status': 'done', 'values': {}}), isNull);
  });

  test('empty and before-today rules', () {
    final b = board([
      {'column': 'due', 'op': 'before_today', 'colour': '#FDAB3D'},
      {'column': 'c-area', 'op': 'empty', 'colour': '#579BFC'},
    ]);
    final today = DateTime(2026, 11, 30);
    expect(
      ruleColour(b, {
        'due_on': '2026-11-29',
        'values': {'c-area': 'o1'},
      }, today: today)?.toARGB32(),
      0xFFFDAB3D,
    );
    expect(
      ruleColour(b, {
        'due_on': '2026-12-01',
        'values': {},
      }, today: today)?.toARGB32(),
      0xFF579BFC,
    );
  });

  test('item height follows the setting', () {
    expect(rowHeightFor(board(const [], height: 'compact')), 32);
    expect(rowHeightFor(board(const [])), 38);
    expect(rowHeightFor(board(const [], height: 'tall')), 52);
  });

  testWidgets(
    'the panel draws with the house pickers and saves every setting',
    (tester) async {
      tester.view.physicalSize = const Size(1200, 1400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      Object? sent;
      final api = ApiClient(
        client: MockClient((r) async {
          sent = jsonDecode(r.body);
          return http.Response(
            '{"data":{}}',
            200,
            headers: const {'content-type': 'application/json'},
          );
        }),
      );
      final b = {
        'id': 'b1',
        ...board([
          {
            'column': 'status',
            'op': 'is',
            'value': 'stuck',
            'colour': '#E2445C',
          },
        ], height: 'tall'),
      };
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: BoardSettingsPanel(api: api, board: b),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('board-settings-frozen')), findsOneWidget);
      expect(find.byKey(const Key('board-settings-rule-0')), findsOneWidget);
      await tester.tap(find.byKey(const Key('board-settings-save')));
      await tester.pumpAndSettle();
      final settings = (sent as Map)['settings'] as Map;
      expect(settings['row_height'], 'tall');
      expect(settings['frozen'], 0);
      expect((settings['kanban'] as Map)['by'], isNull);
      expect((settings['colour_rules'] as List).single['colour'], '#E2445C');
    },
  );
}
