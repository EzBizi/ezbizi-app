import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/project_board_screen.dart';
import 'package:flutter/gestures.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Jose, 2026-11-16: the sideways bar was pushed away as rows loaded, the
/// button column was cut at "Ready to sch", and he wants middle-button
/// panning. Many columns so the table is wider than the window.
void main() {
  const keys = [
    'number',
    'workiz_id',
    'customer',
    'area',
    'service_area',
    'status',
    'status_days',
    'technician',
    'part_status',
    'required',
    'tags',
    'paid',
    'due',
    'total',
    'notes',
  ];

  Future<Session> app(
    WidgetTester tester, {
    Size size = const Size(1440, 900),
    double above = 0,
    bool canEdit = false,
    List<http.Request>? sent,
  }) async {
    final api = ApiClient(
      client: MockClient((request) async {
        final path = request.url.path;
        if (path.endsWith('/review')) {
          if (request.method == 'POST') sent?.add(request);
          final signed = request.method == 'POST';
          return _json({
            'data': {
              'id': 'j-1-0',
              'review': signed
                  ? {
                      'quality': {'by': 'Dana', 'at': '2026-11-30T10:00:00Z'},
                    }
                  : <String, dynamic>{},
              'money': {
                'total_minor': 250000,
                'paid_minor': 100000,
                'due_minor': 150000,
              },
              'missing': signed
                  ? ['the financials review']
                  : ['the quality review', 'the financials review'],
            },
          });
        }
        if (request.method == 'PUT') {
          sent?.add(request);
          return _json({'data': <String, dynamic>{}});
        }
        if (path.endsWith('/me')) {
          return _json({
            'data': {
              'id': 'u-1',
              'name': 'Dana',
              'email': 'dana@brightside.example',
              'permissions': ['project_board.view', 'jobs.view'],
              'modules': <dynamic>[],
              'organization': {'id': 'org-1', 'name': 'Brightside'},
              'scope': {
                'type': 'organization',
                'id': null,
                'label': 'Brightside',
                'path': ['Brightside'],
              },
            },
          });
        }
        if (path.endsWith('/settings')) return _json({'data': <dynamic>[]});
        if (path.endsWith('/project-board/options')) {
          return _json({'data': <String, dynamic>{}});
        }
        // A sort answers slowly, so a test can look at the table meanwhile.
        if (request.url.queryParameters.containsKey('sort')) {
          await Future<void>.delayed(const Duration(seconds: 1));
        }
        final page =
            int.tryParse(request.url.queryParameters['page'] ?? '') ?? 1;
        return _json({
          'data': [
            for (var i = 0; i < 50; i++)
              {
                'id': 'j-$page-$i',
                'number': 'J-$page$i',
                'customer': 'Person $page-$i',
                'status': 'Pending',
                'required': 'One\nTwo\nThree\nFour\nFive',
                'ready_missing': <String>[],
                'tags': <String>[],
              },
          ],
          'meta': {
            'total': 100,
            'last_page': 2,
            'counts': {'unscheduled': 100, 'scheduled': 100},
            'totals': {
              'paid': 57178215,
              'due': 61675577,
              'total': 117580268,
              'overpaid': 1273524,
            },
            'places': <dynamic>[],
            'columns': [
              for (final k in keys) {'key': k, 'label': k, 'visible': true},
            ],
            'labels': <String, dynamic>{},
            'can_edit': canEdit,
            'sortable': ['customer'],
          },
        });
      }),
    );
    final session = Session(api);
    await tester.runAsync(() => session.adopt('tok'));
    tester.view.physicalSize = size;
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          // [above] stands for the shell's bars over the module.
          body: Column(
            children: [
              SizedBox(height: above),
              Expanded(
                child: ProjectBoardScreen(api: api, session: session),
              ),
            ],
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    // The stages are pills under one Board since design 218: open it.
    final board = find.descendant(
      of: find.byKey(const Key('project-board-tabs')),
      matching: find.text('Board'),
    );
    if (board.evaluate().isNotEmpty) {
      await tester.tap(board);
      await tester.pumpAndSettle();
    }
    return session;
  }

  Finder tab(String label) => find.descendant(
    of: find.byKey(const Key('project-board-stages')),
    matching: find.textContaining(RegExp('^$label( ·|\$)')),
  );

  Finder sidewaysBar() => find.byWidgetPredicate(
    (w) => w is Scrollbar && w.thumbVisibility == true,
  );
  ScrollPosition sideways(WidgetTester tester) => tester
      .widget<SingleChildScrollView>(
        find
            .byWidgetPredicate(
              (w) =>
                  w is SingleChildScrollView &&
                  w.scrollDirection == Axis.horizontal &&
                  // The table's is the last; the tab strip scrolls too.
                  w.controller != null,
            )
            .last,
      )
      .controller!
      .position;

  // Mobile review 11-24: an iPhone Duo's cover screen is 678 tall, but after
  // the shell's bars the board gets ~400. Deciding by the screen, the table
  // was given the leftover and ran 81 px past the bottom.
  testWidgets('a short board on a tall-enough screen does not overflow', (
    tester,
  ) async {
    await app(tester, size: const Size(466, 678), above: 278);
    expect(tester.takeException(), isNull);
  });

  testWidgets('the sideways bar stays put as more rows load', (tester) async {
    await app(tester);
    final before = tester.getRect(sidewaysBar().first).bottom;
    expect(before, lessThanOrEqualTo(900));
    await tester.tap(find.byKey(const Key('project-board-more')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('project-board-more')), findsNothing);
    expect(tester.getRect(sidewaysBar().first).bottom, before);
  });

  testWidgets('the six stages are pills under one Board (design 218)', (
    tester,
  ) async {
    await app(tester);
    final top = find.byKey(const Key('project-board-tabs'));
    final stages = find.byKey(const Key('project-board-stages'));
    // The top strip names the Board, not the stages.
    expect(
      find.descendant(of: top, matching: find.text('Board')),
      findsOneWidget,
    );
    expect(
      find.descendant(
        of: top,
        matching: find.textContaining(RegExp('^Ready to Schedule')),
      ),
      findsNothing,
    );
    // Under it, a pill per stage.
    for (final stage in const [
      'Unscheduled',
      'Ready to Schedule',
      'Scheduled',
      'In Progress',
      'Done Waiting Payment',
      'Complete',
    ]) {
      expect(
        find.descendant(
          of: stages,
          matching: find.textContaining(RegExp('^$stage( ·|\$)')),
        ),
        findsOneWidget,
        reason: stage,
      );
    }
  });

  testWidgets('the Action column is on screen without scrolling', (
    tester,
  ) async {
    await app(tester);
    final heading = tester.getRect(find.text('ACTION'));
    expect(heading.right, lessThan(1440));
    final button = tester.getRect(find.text('Ready to schedule').first);
    expect(button.left, greaterThanOrEqualTo(0));
    expect(button.right, lessThan(1440));
    expect(find.textContaining('+3 more'), findsWidgets);
  });

  // Jose, 2026-11-16: every sub-tab behaves like Unscheduled.
  testWidgets('every sub-tab has resize, the fixed bar and its Action', (
    tester,
  ) async {
    await app(tester);
    const tabs = {
      'Unscheduled': 'unscheduled',
      'Ready to Schedule': 'ready_to_schedule',
      'Scheduled': 'scheduled',
      'In Progress': 'in_progress',
      'Done Waiting Payment': 'done_waiting_payment',
      'Complete': 'complete',
    };
    for (final MapEntry(key: label, value: key) in tabs.entries) {
      await tester.tap(tab(label));
      await tester.pumpAndSettle();
      final table = find.byKey(ValueKey('project-board-table:$key'));
      expect(table, findsOneWidget, reason: label);
      expect(
        find.descendant(
          of: table,
          matching: find.byKey(const Key('list-resize-0')),
        ),
        findsOneWidget,
        reason: label,
      );
      final bar = find.descendant(of: table, matching: sidewaysBar());
      expect(bar, findsWidgets, reason: label);
      expect(tester.getRect(bar.first).bottom, lessThanOrEqualTo(900));
      final hasAction = key != 'scheduled' && key != 'complete';
      expect(
        find.descendant(of: table, matching: find.text('ACTION')),
        hasAction ? findsOneWidget : findsNothing,
        reason: label,
      );
      if (key == 'ready_to_schedule') {
        expect(
          find.byKey(const ValueKey('project-board-proposal:j-1-0')),
          findsOneWidget,
        );
        // First column: left of the first data column's heading.
        expect(
          tester.getRect(find.text('ACTION')).left,
          lessThan(tester.getRect(find.text('NUMBER')).left),
        );
      }
    }
  });

  // Jose + Shoval, 2026-11-23: several visits, each its own crew and items.
  testWidgets('Ready to Schedule takes several appointments for a job', (
    tester,
  ) async {
    final sent = <http.Request>[];
    await app(tester, canEdit: true, sent: sent);
    await tester.tap(tab('Ready to Schedule'));
    await tester.pumpAndSettle();
    await tester.tap(
      find.byKey(const ValueKey('project-board-appointments:j-1-0')),
    );
    await tester.pumpAndSettle();
    for (final (i, at, items) in [
      (0, '2026-12-01 09:00', 'cap'),
      (1, '2026-12-03 13:00', 'crown'),
    ]) {
      await tester.tap(find.byKey(const Key('project-board-appointment-add')));
      await tester.pumpAndSettle();
      await tester.enterText(find.byKey(ValueKey('appointment-when-$i')), at);
      await tester.enterText(
        find.byKey(ValueKey('appointment-items-$i')),
        items,
      );
    }
    await tester.tap(find.byKey(const Key('project-board-appointments-save')));
    await tester.pumpAndSettle();

    expect(
      sent.single.url.path,
      endsWith('/project-board/jobs/j-1-0/appointments'),
    );
    final body = jsonDecode(sent.single.body) as Map;
    expect(
      [
        for (final a in body['appointments'] as List)
          '${a['starts_at']} ${a['items']}',
      ],
      ['2026-12-01 09:00 cap', '2026-12-03 13:00 crown'],
    );
  });

  // Jose's PM flow, 2026-11-23: the PM signs off quality and financials before Done.
  testWidgets(
    'In Progress has a Review that signs off a step and says what still holds Done',
    (tester) async {
      final sent = <http.Request>[];
      await app(tester, canEdit: true, sent: sent);
      await tester.tap(tab('In Progress'));
      await tester.pumpAndSettle();
      await tester.tap(
        find.byKey(const ValueKey('project-board-review:j-1-0')),
      );
      await tester.pumpAndSettle();
      expect(find.textContaining('Due \$1,500.00'), findsOneWidget);
      await tester.tap(
        find.byKey(const ValueKey('project-board-review-sign-quality')),
      );
      await tester.pumpAndSettle();

      expect(jsonDecode(sent.single.body)['step'], 'quality');
      expect(
        tester
            .widget<Text>(find.byKey(const Key('project-board-review-missing')))
            .data,
        'Before Done: the financials review.',
      );
      expect(
        find.byKey(const ValueKey('project-board-review-sign-quality')),
        findsNothing,
      );
    },
  );

  testWidgets('a width is saved by column key, not position', (tester) async {
    final session = await app(tester);
    await tester.tap(tab('Scheduled'));
    await tester.pumpAndSettle();
    final g = await tester.startGesture(
      tester.getCenter(find.byKey(const Key('list-resize-0'))),
      kind: PointerDeviceKind.mouse,
    );
    await g.moveBy(const Offset(40, 0));
    await g.up();
    await tester.pumpAndSettle();
    final saved =
        session.me!.preferences['lists.column_widths'] as Map? ?? const {};
    expect(saved.keys, contains('project-board-col:number'));
  });

  testWidgets('a middle-button drag pans sideways', (tester) async {
    await app(tester);
    expect(sideways(tester).pixels, 0);
    final g = await tester.startGesture(
      tester.getCenter(find.text('Person 1-0')),
      kind: PointerDeviceKind.mouse,
      buttons: kMiddleMouseButton,
    );
    for (var i = 0; i < 10; i++) {
      await g.moveBy(const Offset(-20, 0));
      await tester.pump();
    }
    await g.up();
    await tester.pumpAndSettle();
    expect(sideways(tester).pixels, closeTo(200, 1));
  });

  testWidgets('sorting keeps the rows on screen', (tester) async {
    await app(tester);
    final heading = find.text('CUSTOMER');
    expect(heading, findsOneWidget);
    await tester.tap(heading);
    // The very next frame: rows still there, never a blank table.
    await tester.pump();
    expect(find.text('Person 1-0'), findsOneWidget);
    await tester.pumpAndSettle();
    expect(find.textContaining('Person 1-'), findsWidgets);
  });
}

http.Response _json(Object body) => http.Response(
  jsonEncode(body),
  200,
  headers: {'content-type': 'application/json'},
);
