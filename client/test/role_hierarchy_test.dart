import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/screens/roles/role_hierarchy.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Settings › Roles › Hierarchy (Jose, 2026-12-04).
void main() {
  final roles = [
    {'id': 'own', 'name': 'Owners', 'reports_to': null, 'users_count': 1},
    {
      'id': 'gm',
      'name': 'General Manager',
      'reports_to': 'own',
      'users_count': 1,
    },
    {'id': 'tech', 'name': 'Technician', 'reports_to': null, 'users_count': 4},
  ];
  final titles = [
    {'id': 'ceo', 'role_id': 'own', 'name': 'CEO'},
  ];
  final people = [
    for (var i = 0; i < 7; i++)
      {
        'id': 'p$i',
        'name': 'Tech $i',
        'role_id': 'tech',
        'title_id': null,
        'has_avatar': false,
        'avatar_version': null,
      },
    {
      'id': 'boss',
      'name': 'Bo Boss',
      'role_id': 'own',
      'title_id': 'ceo',
      'has_avatar': false,
      'avatar_version': null,
    },
  ];

  Future<List<http.Request>> pump(WidgetTester tester) async {
    tester.view.physicalSize = const Size(1400, 1000);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    final calls = <http.Request>[];
    final api = ApiClient(
      client: MockClient((request) async {
        calls.add(request);
        return http.Response(
          jsonEncode({'data': roles, 'titles': titles, 'people': people}),
          200,
          headers: const {'content-type': 'application/json'},
        );
      }),
    );
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: RoleHierarchy(
            api: api,
            mayEdit: true,
            meId: 'boss',
            onBack: () {},
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    return calls;
  }

  testWidgets('the chart puts top roles on the first row, reports below', (
    tester,
  ) async {
    await pump(tester);
    final owners = tester.getTopLeft(
      find.byKey(const ValueKey('hierarchy-card:own')),
    );
    final tech = tester.getTopLeft(
      find.byKey(const ValueKey('hierarchy-card:tech')),
    );
    final gm = tester.getTopLeft(
      find.byKey(const ValueKey('hierarchy-card:gm')),
    );
    expect(owners.dy, tech.dy, reason: 'Both report to nobody: one rank.');
    expect(gm.dy, greaterThan(owners.dy));
  });

  testWidgets('dragging a role onto another and saving sends only that link', (
    tester,
  ) async {
    final calls = await pump(tester);
    await tester.tap(find.byKey(const ValueKey('hierarchy-edit')));
    await tester.pumpAndSettle();

    final from = tester.getCenter(
      find.byKey(const ValueKey('hierarchy-card:tech')),
    );
    final to = tester.getCenter(
      find.byKey(const ValueKey('hierarchy-card:gm')),
    );
    final gesture = await tester.startGesture(from);
    await tester.pump(const Duration(milliseconds: 50));
    await gesture.moveTo(to);
    await tester.pump();
    await gesture.up();
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const ValueKey('hierarchy-save')));
    await tester.pumpAndSettle();

    final put = calls.singleWhere((c) => c.method == 'PUT');
    expect(jsonDecode(put.body), {
      'links': {'tech': 'gm'},
      'title_links': <String, String>{},
    });
  });

  testWidgets('a role cannot be dropped onto one of its own reports', (
    tester,
  ) async {
    final calls = await pump(tester);
    await tester.tap(find.byKey(const ValueKey('hierarchy-edit')));
    await tester.pumpAndSettle();

    final gesture = await tester.startGesture(
      tester.getCenter(find.byKey(const ValueKey('hierarchy-card:own'))),
    );
    await tester.pump(const Duration(milliseconds: 50));
    await gesture.moveTo(
      tester.getCenter(find.byKey(const ValueKey('hierarchy-card:gm'))),
    );
    await tester.pump();
    await gesture.up();
    await tester.pumpAndSettle();

    expect(find.byKey(const ValueKey('hierarchy-save')), findsNothing);
    expect(calls.where((c) => c.method == 'PUT'), isEmpty);
  });

  testWidgets('List shows each role with its manager and its direct reports', (
    tester,
  ) async {
    await pump(tester);
    await tester.tap(find.text('List'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('hierarchy-row:gm')), findsOneWidget);
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('hierarchy-row:own')),
        matching: find.text('1'),
      ),
      findsOneWidget,
    );
  });

  testWidgets('a title is a card one rank under its role, with its people', (
    tester,
  ) async {
    await pump(tester);
    final owners = tester.getTopLeft(
      find.byKey(const ValueKey('hierarchy-card:own')),
    );
    final ceo = tester.getTopLeft(
      find.byKey(const ValueKey('hierarchy-card:t:ceo')),
    );
    expect(ceo.dy, greaterThan(owners.dy));
    // The role card names the title; the title card the person alone.
    expect(find.text('Bo Boss · CEO'), findsOneWidget);
    expect(find.text('Bo Boss'), findsOneWidget);
    expect(find.text('You'), findsNWidgets(2));
    // Five shown, then the rest behind "+2 more".
    expect(find.text('Tech 6'), findsNothing);
    await tester.tap(find.text('+2 more'));
    await tester.pumpAndSettle();
    expect(find.text('Tech 6'), findsOneWidget);
  });

  testWidgets('dropping a role on a title sends it as a title link', (
    tester,
  ) async {
    final calls = await pump(tester);
    await tester.tap(find.byKey(const ValueKey('hierarchy-edit')));
    await tester.pumpAndSettle();
    final gesture = await tester.startGesture(
      tester.getCenter(find.byKey(const ValueKey('hierarchy-card:tech'))),
    );
    await tester.pump(const Duration(milliseconds: 50));
    await gesture.moveTo(
      tester.getCenter(find.byKey(const ValueKey('hierarchy-card:t:ceo'))),
    );
    await tester.pump();
    await gesture.up();
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('hierarchy-save')));
    await tester.pumpAndSettle();
    expect(jsonDecode(calls.singleWhere((c) => c.method == 'PUT').body), {
      'links': <String, String>{},
      'title_links': {'tech': 'ceo'},
    });
  });
}
