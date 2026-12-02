import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/settings/integrations_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Stripe on Integrations (desk for Jose, 2026-12-02: "im guessing you added
/// it as well on Integrations tab?"): one row per brand, connecting through
/// the same onboarding call Financials › Invoices › Settings makes.
void main() {
  testWidgets('a Stripe card under Payments, one row per brand', (
    tester,
  ) async {
    final posted = <Object?>[];
    await _pump(tester, posted: posted);

    expect(find.byKey(const ValueKey('provider:stripe')), findsOneWidget);
    expect(
      find.byKey(const ValueKey('integrations-category:payments')),
      findsOneWidget,
    );

    await tester.tap(find.byKey(const ValueKey('provider:stripe')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('stripe-pane')), findsOneWidget);
    expect(_text(tester, 'stripe-state:co-a1'), 'Not connected');
    expect(
      _text(tester, 'stripe-state:co-star'),
      'Taking card and bank payments; payouts on.',
    );
    expect(
      _text(tester, 'stripe-state:co-ace'),
      'Stripe still needs details before it can take payments.',
    );
    expect(find.byKey(const ValueKey('stripe-connect:co-star')), findsNothing);
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('stripe-connect:co-ace')),
        matching: find.text('Finish setup'),
      ),
      findsOneWidget,
    );

    await tester.tap(find.byKey(const ValueKey('stripe-connect:co-a1')));
    await tester.pumpAndSettle();
    expect(posted.single, {'company_id': 'co-a1'});
    expect(find.text('Stripe refused: test'), findsOneWidget);

    // A branch connects its own account, into its own bank.
    expect(_text(tester, 'stripe-state:fr-ct'), 'Not connected');
    await tester.tap(find.byKey(const ValueKey('stripe-connect:fr-ct')));
    await tester.pumpAndSettle();
    expect(posted.last, {'company_id': 'co-a1', 'franchise_id': 'fr-ct'});
  });

  testWidgets('without the approve tick: states, no Connect', (tester) async {
    await _pump(tester, posted: [], mayConnect: false);
    await tester.tap(find.byKey(const ValueKey('provider:stripe')));
    await tester.pumpAndSettle();
    expect(_text(tester, 'stripe-state:co-a1'), 'Not connected');
    expect(find.byKey(const ValueKey('stripe-connect:co-a1')), findsNothing);
  });

  testWidgets('no card when payments are not set up on the server', (
    tester,
  ) async {
    await _pump(tester, posted: [], configured: false);
    expect(find.byKey(const ValueKey('provider:stripe')), findsNothing);
  });
}

String? _text(WidgetTester tester, String key) =>
    tester.widget<Text>(find.byKey(ValueKey(key))).data;

Future<void> _pump(
  WidgetTester tester, {
  required List<Object?> posted,
  bool configured = true,
  bool mayConnect = true,
}) async {
  tester.view.physicalSize = const Size(1280, 2400);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);

  final api = ApiClient(
    client: MockClient((request) async {
      final path = request.url.path;

      if (path.endsWith('/me')) return _json({'data': _me});
      if (path.endsWith('/social/connections')) return _json({'data': []});
      if (path.endsWith('/social/providers')) return _json({'data': []});
      if (path.endsWith('/invoices/payments-accounts')) {
        return _json({
          'data': {
            'configured': configured,
            'may_connect': mayConnect,
            'payees': [
              {
                'company_id': 'co-a1',
                'name': 'A-1 Chimney',
                'stripe_account_id': null,
              },
              {
                'company_id': 'co-a1',
                'franchise_id': 'fr-ct',
                'name': 'A-1 Chimney · Connecticut',
                'stripe_account_id': null,
              },
              {
                'company_id': 'co-ace',
                'name': 'Ace Fireplace',
                'stripe_account_id': 'acct_ace',
                'charges_enabled': false,
                'payouts_enabled': false,
                'details_submitted': false,
              },
              {
                'company_id': 'co-star',
                'name': 'Chimney Star',
                'stripe_account_id': 'acct_star',
                'charges_enabled': true,
                'payouts_enabled': true,
                'details_submitted': true,
              },
            ],
          },
        });
      }
      if (path.endsWith('/invoices/payments-account/onboarding')) {
        posted.add(jsonDecode(request.body));
        return _json({
          'message': 'Stripe refused: test',
          'errors': {
            'company_id': ['Stripe refused: test'],
          },
        }, 422);
      }

      return _json({'message': 'Nothing stubbed for $path.'}, 500);
    }),
  );

  final session = Session(api);
  await tester.runAsync(() => session.adopt('tok'));

  await tester.pumpWidget(
    MaterialApp(
      theme: EzBiziTheme.light(),
      home: Scaffold(
        body: IntegrationsScreen(api: api, session: session),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

final Map<String, dynamic> _me = {
  'id': 'u-1',
  'name': 'Jose Demasi',
  'email': 'jose@triplex.example',
  'role': {'name': 'Administrator'},
  'has_avatar': false,
  'preferences': <String, dynamic>{},
  'permissions': ['marketing.view', 'invoices.view', 'invoices.approve'],
  'modules': <Map<String, dynamic>>[],
  'companies': [
    {'id': 'co-a1', 'name': 'A-1 Chimney'},
  ],
  'franchises': <Map<String, dynamic>>[],
  'organization': {
    'id': 'org-1',
    'name': 'Triplex Group',
    'franchise_label': 'Franchise',
    'is_read_only': false,
  },
  'scope': {
    'type': 'organization',
    'id': 'org-1',
    'label': 'Triplex Group',
    'path': ['Triplex Group'],
  },
};

http.Response _json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: const {'content-type': 'application/json'},
);
