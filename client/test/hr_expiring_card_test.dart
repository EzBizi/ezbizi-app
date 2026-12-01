import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/deep_links.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/core/timestamps.dart';
import 'package:ezbizi_client/screens/hr/hr_expiring_card.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// HR dashboard › Expiring soon (BambooHR #3).
void main() {
  testWidgets('lists what expires and what lapsed, switches the window, and '
      'a row opens the record', (tester) async {
    final asked = <String?>[];
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: HrExpiringCard(
            formats: DisplayFormats.fallback,
            api: ApiClient(
              client: MockClient((r) async {
                asked.add(r.url.queryParameters['days']);
                final wide = r.url.queryParameters['days'] == '90';
                return http.Response(
                  jsonEncode({
                    'data': [
                      {
                        'user_id': 'u-2',
                        'name': 'Bea Okafor',
                        'certification': 'CSIA',
                        'state': 'lapsed',
                        'date': '2026-11-28',
                        'days_left': -3,
                      },
                      {
                        'user_id': 'u-3',
                        'name': 'Cal Reyes',
                        'certification': 'Driver licence',
                        'state': 'expiring',
                        'date': '2026-12-11',
                        'days_left': 10,
                      },
                      if (wide)
                        {
                          'user_id': 'u-4',
                          'name': 'Dee Park',
                          'certification': 'OSHA 10',
                          'state': 'expiring',
                          'date': '2027-02-20',
                          'days_left': 81,
                        },
                    ],
                  }),
                  200,
                  headers: const {'content-type': 'application/json'},
                );
              }),
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(asked, ['30']);
    expect(find.text('Expiring soon · 2'), findsOneWidget);
    expect(find.text('Lapsed 3 d ago'), findsOneWidget);
    expect(find.text('In 10 d'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('hr-expiring-90')));
    await tester.pumpAndSettle();
    expect(asked.last, '90');
    expect(find.text('Expiring soon · 3'), findsOneWidget);

    await tester.tap(find.text('Cal Reyes'));
    expect(DeepLinks.pending.value?.module, 'hr');
    expect(DeepLinks.pending.value?.type, 'person');
    expect(DeepLinks.pending.value?.id, 'u-3');
    DeepLinks.pending.value = null;
  });
}
