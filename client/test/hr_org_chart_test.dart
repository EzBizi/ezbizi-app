// HR › People › Org chart (design 219 option A, Jose 2026-12-01).
import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/hr/org_chart_tab.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

Map<String, Object?> _p(String id, String name, String role, String? boss) => {
  'id': id,
  'name': name,
  'role': {'id': 'r-$role', 'name': role},
  'reports_to_user_id': boss,
  'assigned': [
    {'type': 'franchise', 'company': 'Everdoors', 'branch': 'Stamford'},
  ],
};

final _people = [
  _p('u-1', 'Dana Whitaker', 'Owner', null),
  _p('u-2', 'Ben Carter', 'Dispatcher', 'u-1'),
  _p('u-3', 'Ana Ruiz', 'Technician', 'u-2'),
  _p('u-4', 'Jamie Ortiz', 'Technician', 'u-2'),
];

Future<List<(String, String, Map<String, dynamic>?)>> _pump(
  WidgetTester tester, {
  bool edit = true,
  Size size = const Size(1400, 900),
}) async {
  tester.view.physicalSize = size;
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);
  final sent = <(String, String, Map<String, dynamic>?)>[];
  final api = ApiClient(
    client: MockClient((request) async {
      final path = request.url.path;
      if (path.endsWith('/me')) {
        return _json({
          'data': {
            'id': 'u-1',
            'name': 'Dana Whitaker',
            'email': 'dana@example.com',
            'has_avatar': false,
            'role': {'id': 'r-1', 'name': 'Owner'},
            'permissions': [
              'hr.view',
              'hr.org_chart.view',
              if (edit) 'hr.edit',
            ],
            'modules': const [],
            'preferences': const <String, dynamic>{},
            'organization': const {
              'id': 'org-1',
              'name': 'Everdoors',
              'franchise_label': 'Branch',
              'is_read_only': false,
            },
            'scope': const {
              'type': 'organization',
              'id': 'org-1',
              'label': 'Everdoors',
              'path': ['Everdoors'],
            },
            'companies': const [],
            'franchises': const [],
          },
        });
      }
      if (path.endsWith('/hr/ownership') && request.method == 'GET') {
        return _json({
          'data': {
            'people': _people,
            'owners': [
              {
                'kind': 'process',
                'key': 'booking',
                'scope_type': null,
                'user': {'id': 'u-2', 'name': 'Ben Carter'},
              },
            ],
            'steps': ['lead', 'booking'],
          },
        });
      }
      sent.add((
        request.method,
        path,
        request.body.isEmpty
            ? null
            : jsonDecode(request.body) as Map<String, dynamic>,
      ));
      return _json({'data': {}});
    }),
  );
  final session = Session(api);
  await tester.runAsync(() => session.adopt('tok'));
  await tester.pumpWidget(
    MaterialApp(
      theme: EzBiziTheme.light(),
      home: Scaffold(
        body: OrgChartTab(api: api, session: session),
      ),
    ),
  );
  await tester.pumpAndSettle();
  return sent;
}

http.Response _json(Object body) => http.Response(
  jsonEncode(body),
  200,
  headers: const {'content-type': 'application/json'},
);

void main() {
  testWidgets('a tree of cards, each team foldable from its count line', (
    tester,
  ) async {
    await _pump(tester);
    for (final id in ['u-1', 'u-2', 'u-3', 'u-4']) {
      expect(find.byKey(ValueKey('org-$id')), findsOneWidget, reason: id);
    }
    // The owner sits above the dispatcher, who sits above the technicians.
    final owner = tester.getCenter(find.byKey(const ValueKey('org-u-1')));
    final boss = tester.getCenter(find.byKey(const ValueKey('org-u-2')));
    final tech = tester.getCenter(find.byKey(const ValueKey('org-u-3')));
    expect(owner.dy, lessThan(boss.dy));
    expect(boss.dy, lessThan(tech.dy));
    expect(find.text('2 direct · 2 in team'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('org-toggle-u-2')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('org-u-3')), findsNothing);
  });

  testWidgets('a card opens Vitals, and HR can change who they report to', (
    tester,
  ) async {
    final sent = await _pump(tester);
    await tester.tap(find.byKey(const ValueKey('org-u-3')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('org-vitals')), findsOneWidget);
    expect(find.byKey(const ValueKey('org-open-record')), findsOneWidget);
    expect(find.byKey(const ValueKey('org-boss')), findsOneWidget);
    expect(sent, isEmpty);
  });

  testWidgets('without hr.edit, Vitals names the manager and changes nothing', (
    tester,
  ) async {
    await _pump(tester, edit: false);
    await tester.tap(find.byKey(const ValueKey('org-u-3')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('org-boss')), findsNothing);
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('org-vitals')),
        matching: find.text('Ben Carter'),
      ),
      findsOneWidget,
    );
  });

  testWidgets('Who owns what lists every step, owned or not', (tester) async {
    await _pump(tester, edit: false);
    await tester.tap(find.byKey(const ValueKey('tour-hr-org-owners')));
    await tester.pumpAndSettle();
    final panel = find.byKey(const ValueKey('org-owners'));
    expect(
      find.descendant(of: panel, matching: find.text('New leads')),
      findsOneWidget,
    );
    expect(
      find.descendant(of: panel, matching: find.text('Nobody yet')),
      findsOneWidget,
    );
    expect(
      find.descendant(of: panel, matching: find.text('Ben Carter')),
      findsOneWidget,
    );
  });

  testWidgets('on a phone it drills down one level at a time', (tester) async {
    await _pump(tester, size: const Size(390, 844));
    expect(find.byKey(const ValueKey('org-u-1')), findsOneWidget);
    expect(find.byKey(const ValueKey('org-u-3')), findsNothing);
    await tester.tap(find.byKey(const ValueKey('org-drill-u-1')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('org-drill-u-2')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('org-u-3')), findsOneWidget);
    expect(find.text('Reports to Ben · 2'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
