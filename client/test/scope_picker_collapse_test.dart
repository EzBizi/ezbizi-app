import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/widgets/scope_picker_panel.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Jose, 2026-12-04: "Switch view" opens collapsed. The organization, each
/// top-level company and its own places show; sub-companies and their places
/// wait behind their parent's chevron. Search shows every match; the place in
/// view is always shown; open parents are remembered per person.
void main() {
  testWidgets('collapsed by default; the chevron opens and is remembered', (
    tester,
  ) async {
    await _pump(tester, user: 'u-collapse');

    expect(find.text('Brightside Group'), findsOneWidget);
    expect(find.text('Brightside Home'), findsOneWidget);
    expect(find.text('Springfield'), findsOneWidget);
    expect(find.text('Sweep Co'), findsNothing);
    expect(find.text('Sweep East'), findsNothing);
    expect(find.text('Air Co'), findsNothing);
    expect(find.text('2 sub-companies'), findsOneWidget);

    await tester.tap(find.byKey(const Key('scope-picker-subs-home')));
    await tester.pumpAndSettle();
    expect(find.text('Sweep Co'), findsOneWidget);
    expect(find.text('Sweep East'), findsOneWidget);
    expect(find.text('Air Co'), findsOneWidget);

    // Opened again later, for the same person: still open.
    await _pump(tester, user: 'u-collapse');
    expect(find.text('Sweep East'), findsOneWidget);
    // Somebody else on this device starts collapsed.
    await _pump(tester, user: 'u-other');
    expect(find.text('Sweep East'), findsNothing);
  });

  testWidgets('a search shows every match at every level', (tester) async {
    await _pump(tester, user: 'u-search');
    await tester.enterText(
      find.byKey(const Key('scope-picker-search')),
      'east',
    );
    await tester.pumpAndSettle();
    expect(find.text('Sweep East'), findsOneWidget);
    expect(find.text('Brightside Home › Sweep Co › Sweep East'), findsOneWidget);
    expect(find.byKey(const Key('scope-picker-subs-home')), findsNothing);
  });

  testWidgets('the place in view shows even inside a closed parent', (
    tester,
  ) async {
    await _pump(tester, user: 'u-here', scope: ('franchise', 'f-east'));
    expect(find.text('Sweep East'), findsOneWidget);
    expect(find.text('Sweep Co'), findsOneWidget);
    // Nothing was opened on their behalf for next time.
    await _pump(tester, user: 'u-here');
    expect(find.text('Sweep East'), findsNothing);
  });

  testWidgets('a sub-company whose parent is out of reach stands at the top', (
    tester,
  ) async {
    await _pump(tester, user: 'u-reach', withParent: false);
    expect(find.text('Sweep Co'), findsOneWidget);
    expect(find.text('Sweep East'), findsOneWidget);
    expect(find.byType(TextButton), findsNothing);
  });
}

Future<void> _pump(
  WidgetTester tester, {
  required String user,
  (String, String)? scope,
  bool withParent = true,
}) async {
  Map<String, Object?> co(String id, String name, String? parent) => {
    'id': id,
    'name': name,
    'parent_company_id': parent,
    'is_active': true,
  };
  Map<String, Object?> place(String id, String name, String company) => {
    'id': id,
    'name': name,
    'company_id': company,
    'is_active': true,
  };
  final api = ApiClient(
    client: MockClient(
      (request) async => !request.url.path.endsWith('/me')
          ? http.Response('{}', 404)
          : http.Response(
              jsonEncode({
                'data': {
                  'id': user,
                  'name': 'Dana',
                  'email': 'dana@brightside.example',
                  'organization': {
                    'id': 'org',
                    'name': 'Brightside Group',
                    'can_view': withParent,
                  },
                  'scope': {
                    'type': scope?.$1 ?? 'organization',
                    'id': scope?.$2,
                    'label': 'Here',
                    'path': ['Here'],
                  },
                  'companies': [
                    if (withParent) co('home', 'Brightside Home', null),
                    co('sweep', 'Sweep Co', 'home'),
                    co('air', 'Air Co', 'home'),
                    co('blue', 'Bluewater', null),
                  ],
                  'franchises': [
                    if (withParent) place('f-spring', 'Springfield', 'home'),
                    place('f-east', 'Sweep East', 'sweep'),
                    place('f-north', 'North', 'blue'),
                    place('f-a', 'A1', 'blue'),
                    place('f-b', 'B1', 'blue'),
                    place('f-c', 'C1', 'blue'),
                  ],
                },
              }),
              200,
            ),
    ),
  );
  final session = Session(api);
  await session.adopt('token');
  await tester.pumpWidget(const SizedBox());
  await tester.pumpWidget(
    MaterialApp(
      home: Scaffold(
        body: ScopePickerPanel(api: api, session: session),
      ),
    ),
  );
  await tester.pumpAndSettle();
}
