import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/customer_messages_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  testWidgets(
    'a new preset saves as an org rule with its preset key, and an existing one patches',
    (tester) async {
      tester.view.physicalSize = const Size(1600, 1400);
      tester.view.devicePixelRatio = 1.0;
      addTearDown(tester.view.reset);

      final sent = <String, Map<String, dynamic>>{};
      final api = ApiClient(
        client: MockClient((req) async {
          final path = req.url.path;
          if (req.method != 'GET') {
            sent['${req.method} $path'] =
                jsonDecode(req.body) as Map<String, dynamic>;
          }
          final data = switch (path) {
            '/api/v1/automations' when req.method == 'GET' => [
              {
                'id': 'r1',
                'preset': 'booking_confirmation',
                'is_active': true,
                'name': 'x',
              },
              {
                'id': 'r9',
                'preset': null,
                'is_active': true,
                'name': 'Other rule',
              },
            ],
            '/api/v1/phone/numbers' => [
              {
                'id': 'n1',
                'label': 'Main',
                'e164': '+12035550222',
                'sms_outbound_allowed': true,
              },
            ],
            '/api/v1/automations/r1' => {
              'id': 'r1',
              'conditions': {'all': []},
              'delay_minutes': null,
              'actions': [
                {
                  'type': 'sms.send',
                  'number_id': 'n1',
                  'to': 'customer:',
                  'body': 'Our own words',
                },
              ],
            },
            _ => {'id': 'new'},
          };
          return http.Response(
            jsonEncode({'data': data}),
            req.method == 'POST' ? 201 : 200,
          );
        }),
      );

      await tester.pumpWidget(
        MaterialApp(
          theme: EzBiziTheme.light(),
          home: Scaffold(body: CustomerMessagesScreen(api: api)),
        ),
      );
      await tester.pumpAndSettle();

      // Six ready-made messages; only the booking confirmation exists and is on.
      for (final k in [
        'booking_confirmation',
        'appointment_reminder',
        'on_the_way',
        'job_completed',
        'review_request',
        'invoice_reminder',
      ]) {
        expect(find.byKey(ValueKey('customer-message-$k')), findsOneWidget);
      }
      expect(
        tester
            .widget<Switch>(
              find.byKey(
                const ValueKey('customer-message-switch-booking_confirmation'),
              ),
            )
            .value,
        isTrue,
      );
      expect(
        tester
            .widget<Switch>(
              find.byKey(
                const ValueKey('customer-message-switch-invoice_reminder'),
              ),
            )
            .value,
        isFalse,
      );
      expect(
        find.text('Our own words'),
        findsOneWidget,
        reason: 'the saved wording, not the template',
      );

      await tester.tap(find.byKey(const ValueKey('customer-message-save')));
      await tester.pumpAndSettle();
      expect(
        sent['PATCH /api/v1/automations/r1']?['actions'][0]['body'],
        'Our own words',
      );
      expect(sent['PATCH /api/v1/automations/r1']?['is_active'], isTrue);

      await tester.tap(
        find.byKey(const ValueKey('customer-message-invoice_reminder')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('customer-message-save')));
      await tester.pumpAndSettle();
      final post = sent['POST /api/v1/automations']!;
      expect(post['preset'], 'invoice_reminder');
      expect(post['trigger_key'], 'invoice.overdue');
      expect(post['scope_type'], isNull);
      expect(post['actions'][0]['type'], 'email.send');
      expect(post['actions'][0]['to_field'], 'customer:');
    },
  );
}
