import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/screens/reports/jobs_report.dart';
import 'package:ezbizi_client/widgets/date_range_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Reports › Jobs (Jose, 2026-11-11): every job created, both ids, the
/// number dialed, filtered and counted by the server, a page at a time.
void main() {
  Map<String, dynamic> row(
    String workiz, {
    String? ezbizi,
    String? dialed,
    String? online,
  }) => {
    'ezbizi_number': ezbizi,
    'ezbizi_syncing': ezbizi == null,
    'workiz_id': workiz,
    'workiz_number': '6000$workiz',
    'created_at': '2026-11-10 09:05:00',
    'client': 'Ann Lee',
    'phone': '+12125550101',
    'branch': 'Ohio',
    'service_area': 'Cleveland',
    'source': 'LS Ads',
    'dialed': dialed,
    'dialed_name': dialed == null ? null : 'Ace Fireplace · Akron',
    'online': online,
    'called_at': dialed != null
        ? '2026-11-10 08:55:00'
        : online != null
        ? '2026-11-10 08:40:00'
        : null,
    'job_type': 'Chimney Sweep',
    'status': 'Submitted',
    'total': 300.5,
    'created_by': 'Dov',
  };

  testWidgets('both ids, the number dialed, the count and total, then more', (
    tester,
  ) async {
    final asked = <Map<String, String>>[];
    final api = ApiClient(
      client: MockClient((request) async {
        final q = request.url.queryParameters;
        asked.add(q);
        final next = q['offset'] != '0';
        return http.Response(
          jsonEncode({
            'data': {
              'rows': next
                  ? [row('J2', online: 'website booking')]
                  : [row('J1', ezbizi: '1042', dialed: '+13305550000')],
              'count': 2,
              'total': 601,
              'total_not_canceled': 451,
              'sources': [
                {'value': 'LS Ads', 'count': 2},
              ],
              'areas': [
                {'value': 'Cleveland', 'count': 2},
              ],
              'dialed': [
                {
                  'value': '+13305550000',
                  'count': 1,
                  'name': 'Ace Fireplace · Akron',
                },
                {'value': 'none', 'count': 1, 'name': null},
              ],
              'calls_read': true,
            },
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
    tester.view.physicalSize = const Size(2400, 1400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);

    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: JobsReport(
            api: api,
            span: DateSpan(DateTime(2026, 11, 9), DateTime(2026, 11, 10)),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(asked.single['from'], '2026-11-09');
    expect(asked.single['to'], '2026-11-10');
    expect(find.text('1042'), findsOneWidget);
    expect(find.text('6000J1'), findsOneWidget);
    expect(find.textContaining('Ace Fireplace · Akron'), findsWidgets);
    expect(find.text('\$601.00'), findsOneWidget);
    // What is counted, on the tile (Jose 11-30): booked, then without the cancelled.
    expect(find.text('BOOKED VALUE'), findsOneWidget);
    expect(find.text('BOOKED, NOT CANCELLED'), findsOneWidget);
    expect(find.text('\$451.00'), findsOneWidget);

    // Pressed twice before the page arrives: one request, its rows once (audit 2026-11-27).
    await tester.tap(find.byKey(const ValueKey('jobs-more')));
    await tester.tap(
      find.byKey(const ValueKey('jobs-more')),
      warnIfMissed: false,
    );
    await tester.pumpAndSettle();

    expect(asked.where((q) => q['offset'] == '1'), hasLength(1));
    expect(asked.last['offset'], '1');
    expect(find.text('6000J2'), findsOneWidget);
    expect(find.text('6000J1'), findsOneWidget);
    // Called at beside Number dialed (Jose 11-12); a job just in from Workiz says Syncing.
    expect(find.text('Called at'), findsOneWidget);
    expect(find.text('2026-11-10 08:55'), findsOneWidget);
    expect(find.text('Syncing'), findsOneWidget);
    // No call, booked online (Jose 11-30): said in Number dialed, the time in Called at.
    expect(find.text('Booked online · website booking'), findsOneWidget);
    expect(find.text('2026-11-10 08:40'), findsOneWidget);
    expect(find.byKey(const ValueKey('jobs-more')), findsNothing);
  });

  testWidgets(
    'Number dialed takes several, found by typing, with No call found '
    '(Jose 11-12: "Multiselect", "search for the sources and lines too")',
    (tester) async {
      final asked = <Map<String, List<String>>>[];
      final api = ApiClient(
        client: MockClient((request) async {
          asked.add(request.url.queryParametersAll);
          return http.Response(
            jsonEncode({
              'data': {
                'rows': [row('J1', ezbizi: '1042', dialed: '+12165550103')],
                'count': 1,
                'total': 300.5,
                'sources': [
                  {'value': 'LS Ads', 'count': 1},
                ],
                'areas': const [],
                'dialed': [
                  {
                    'value': '+12165550103',
                    'count': 11,
                    'name': 'CLE - LS Ads',
                  },
                  {'value': '+12162290000', 'count': 2, 'name': 'CLE - PPC'},
                  {'value': '+18565550100', 'count': 3, 'name': 'NJ - PPC'},
                  {'value': 'none', 'count': 62, 'name': null},
                ],
                'calls_read': true,
              },
            }),
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
      );
      tester.view.physicalSize = const Size(2400, 1400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);

      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: JobsReport(
              api: api,
              span: DateSpan(DateTime(2026, 11, 12), DateTime(2026, 11, 12)),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(asked.single['dialed[]'], isNull);

      await tester.tap(find.byKey(const ValueKey('jobs-dialed')));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField).last, 'cle');
      await tester.pumpAndSettle();
      expect(find.textContaining('NJ - PPC'), findsNothing);
      await tester.tap(find.byKey(const ValueKey('search-multi-select-shown')));
      await tester.enterText(find.byType(TextField).last, '');
      await tester.pumpAndSettle();
      await tester.tap(find.textContaining('No call found'));
      await tester.tap(find.text('Done'));
      await tester.pumpAndSettle();

      expect(
        asked.last['dialed[]'],
        unorderedEquals(['+12165550103', '+12162290000', 'none']),
      );
      expect(asked.last['source[]'], isNull);
    },
  );

  // Jose, 2026-11-16: a box without Workiz's duplicates, a Total that says
  // what it is, and phone numbers written as numbers.
  testWidgets(
    'counts without duplicates, names the gross, formats Workiz digits',
    (tester) async {
      final api = ApiClient(
        client: MockClient(
          (request) async => http.Response(
            jsonEncode({
              'data': {
                'rows': [
                  {
                    ...row('J1', ezbizi: '1042', dialed: '+17325550103'),
                    // As Workiz stores it: bare digits.
                    'phone': '7325550105',
                  },
                ],
                'count': 61,
                'unique': 47,
                'duplicates': {'tagged': 14, 'copies': 0},
                'total': 300.5,
                'sources': [],
                'areas': [],
                'dialed': [],
                'calls_read': true,
              },
            }),
            200,
            headers: {'content-type': 'application/json'},
          ),
        ),
      );
      tester.view.physicalSize = const Size(2400, 1400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);

      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: JobsReport(
              api: api,
              span: DateSpan(DateTime(2026, 10, 18), DateTime(2026, 11, 16)),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.text('JOBS CREATED (ALL)'), findsOneWidget);
      expect(find.text('61'), findsOneWidget);
      expect(find.text('WITHOUT DUPLICATES'), findsOneWidget);
      expect(find.text('47'), findsOneWidget);
      final why = tester.widget<Tooltip>(
        find.ancestor(
          of: find.byKey(const ValueKey('jobs-unique')),
          matching: find.byType(Tooltip),
        ),
      );
      expect(why.message, contains('PAID – ESTIMATED'));
      expect(why.message, contains('done pending approval'));
      expect(why.message, contains(': 14'));

      final booked = tester.widget<Tooltip>(
        find.ancestor(
          of: find.byKey(const ValueKey('jobs-gross')),
          matching: find.byType(Tooltip),
        ),
      );
      expect(booked.message, contains('cancelled and pending included'));
      // An older server sends no second figure: no tile, never $0.
      expect(find.byKey(const ValueKey('jobs-not-canceled')), findsNothing);
      expect(find.text('Job total'), findsOneWidget);

      expect(find.text('+1 (732) 555-0105'), findsOneWidget);
      expect(find.text('7325550105'), findsNothing);
      expect(find.textContaining('+1 (732) 555-0103'), findsOneWidget);
    },
  );

  // Jose 12-01: "we dont need it for everdoors": off per company in Settings.
  for (final shown in [true, false]) {
    testWidgets('Without duplicates follows the company setting: $shown', (
      tester,
    ) async {
      final api = ApiClient(
        client: MockClient(
          (request) async => http.Response(
            jsonEncode({
              'data': {
                'rows': [row('J1', ezbizi: '1042', dialed: '+17325550103')],
                'count': 45,
                'unique': 28,
                'show_unique': shown,
                'duplicates': {'tagged': 17, 'copies': 0},
                'total': 300.5,
                'sources': [],
                'areas': [],
                'dialed': [],
                'calls_read': true,
              },
            }),
            200,
            headers: {'content-type': 'application/json'},
          ),
        ),
      );
      tester.view.physicalSize = const Size(2400, 1400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);

      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: JobsReport(
              api: api,
              span: DateSpan(DateTime(2026, 11, 30), DateTime(2026, 11, 30)),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.text('JOBS CREATED (ALL)'), findsOneWidget);
      expect(
        find.byKey(const ValueKey('jobs-unique')),
        shown ? findsOneWidget : findsNothing,
      );
      expect(find.text('28'), shown ? findsOneWidget : findsNothing);
    });
  }

  // Jose 12-01: "I also want to have it show how this number is calculated".
  testWidgets('Without duplicates opens how it is counted', (tester) async {
    final asked = <Map<String, String>>[];
    Map<String, Object?> job(String id, {required bool kept}) => {
      'ezbizi_id': null,
      'ezbizi_number': null,
      'workiz_id': id,
      'workiz_number': '70$id',
      'client': 'Tim Lee',
      'phone': '2015550101',
      'created_at': '2026-11-30 12:41:41',
      'status': kept ? 'Done' : 'done pending approval',
      'total': kept ? 99 : 0,
      'kept': kept,
    };
    final api = ApiClient(
      client: MockClient((request) async {
        asked.add(request.url.queryParameters);
        return http.Response(
          jsonEncode({
            'data': {
              'rows': [row('J1', ezbizi: '1042', dialed: '+17325550103')],
              'count': 45,
              'unique': 28,
              'show_unique': true,
              'duplicates': {'tagged': 1, 'copies': 16},
              'total': 300.5,
              'sources': [],
              'areas': [],
              'dialed': [],
              'calls_read': true,
              if (request.url.queryParameters['breakdown'] == '1')
                'breakdown': {
                  'rule': {
                    'tagged':
                        'Tagged PAID - ESTIMATED: Settings leaves it out.',
                    'copy': r'$0 and status "done pending approval": a copy.',
                  },
                  'groups': [
                    {
                      'kind': 'copy',
                      'jobs': [job('20', kept: true), job('21', kept: false)],
                    },
                    {
                      'kind': 'tagged',
                      'jobs': [job('23', kept: false)],
                    },
                  ],
                },
            },
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
    tester.view.physicalSize = const Size(2400, 1400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);

    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: JobsReport(
            api: api,
            span: DateSpan(DateTime(2026, 11, 30), DateTime(2026, 11, 30)),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('jobs-unique')));
    await tester.pumpAndSettle();

    // Asked with the report's own dates.
    expect(asked.last['breakdown'], '1');
    expect(asked.last['from'], '2026-11-30');
    expect(find.text('45 created − 17 left out = 28'), findsOneWidget);
    expect(find.textContaining('PAID - ESTIMATED'), findsOneWidget);
    expect(
      find.textContaining('done pending approval": a copy'),
      findsOneWidget,
    );
    expect(find.text('Workiz copy, beside the job it copies'), findsOneWidget);
    expect(find.text('Kept'), findsOneWidget);
    expect(find.text('Left out'), findsNWidgets(2));
  });
}
