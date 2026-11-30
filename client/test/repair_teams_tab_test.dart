import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/repair_teams_tab.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Jose + Shoval, 2026-11-23: a Repair teams tab with each team's jobs as a
/// list and on a field map, a hover card per job.
void main() {
  testWidgets(
    'lists each team with its jobs, pins the placed ones, and one team can be shown alone',
    (tester) async {
      final api = ApiClient(
        client: MockClient((request) async {
          if (request.url.path.endsWith('/project-board/repair-teams/jobs')) {
            return http.Response(
              jsonEncode({
                'data': [
                  {
                    'team': 'CONTRACTOR: OMER',
                    'id': 'j-2',
                    'number': 'J-2',
                    'customer': 'Ann',
                    'latitude': 41.9,
                    'longitude': -87.6,
                    'parts': <String>[],
                  },
                  {
                    'team': 'KENNI REPAIR TEAM',
                    'id': 'j-1',
                    'number': 'J-1',
                    'customer': 'Lena',
                    'job_type': 'Rebuild',
                    'latitude': 41.8,
                    'longitude': -87.7,
                    'parts': ['1 × Damper'],
                  },
                  {
                    'team': 'KENNI REPAIR TEAM',
                    'id': 'j-3',
                    'number': 'J-3',
                    'customer': 'Omar',
                    'parts': <String>[],
                  },
                ],
              }),
              200,
              headers: {'content-type': 'application/json'},
            );
          }
          return http.Response(
            '{"data":null}',
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
      );
      tester.view.physicalSize = const Size(1280, 800);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(
        MaterialApp(
          theme: EzBiziTheme.light(),
          home: Scaffold(body: RepairTeamsTab(api: api)),
        ),
      );
      await tester.pumpAndSettle();

      expect(
        find.byKey(const ValueKey('repair-team:KENNI REPAIR TEAM')),
        findsOneWidget,
      );
      expect(find.textContaining('J-3 · Omar'), findsOneWidget);
      // Two of three jobs have a place; the hover card names the parts.
      expect(
        find.byKey(const ValueKey('repair-team-pin:j-1:KENNI REPAIR TEAM')),
        findsOneWidget,
      );
      expect(
        find.byKey(const ValueKey('repair-team-pin:j-2:CONTRACTOR: OMER')),
        findsOneWidget,
      );
      final pin = tester.widget<Tooltip>(
        find.byKey(const ValueKey('repair-team-pin:j-1:KENNI REPAIR TEAM')),
      );
      expect(pin.message, contains('Parts: 1 × Damper'));
      expect(pin.message, contains('Rebuild'));

      await tester.tap(
        find.byKey(const ValueKey('repair-team:KENNI REPAIR TEAM')),
      );
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('repair-team-pin:j-2:CONTRACTOR: OMER')),
        findsNothing,
      );
      expect(find.textContaining('J-2 · Ann'), findsNothing);
    },
  );
}
