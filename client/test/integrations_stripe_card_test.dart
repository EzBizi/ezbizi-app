import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/settings/ezpay_screen.dart';
import 'package:ezbizi_client/screens/settings/integrations_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Card and bank payments moved to Settings › EzPay (Jose, 2026-12-03). The
/// Stripe card on Integrations is a pointer to it, and each brand or branch
/// connects from EzPay › My account through the same onboarding call.
void main() {
  testWidgets('the Integrations card is a pointer that opens EzPay', (
    tester,
  ) async {
    var opened = 0;
    await _pump(tester, posted: [], onOpenEzPay: () => opened++);

    expect(find.byKey(const ValueKey('provider:stripe')), findsOneWidget);
    expect(
      find.byKey(const ValueKey('integrations-category:payments')),
      findsOneWidget,
    );
    await tester.tap(find.byKey(const ValueKey('provider:stripe')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('stripe-pane')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('stripe-open-ezpay')));
    expect(opened, 1);
  });

  testWidgets(
    'EzPay › My account: one row per brand and branch, with Connect',
    (tester) async {
      final posted = <Object?>[];
      await _pump(tester, posted: posted, ezpay: true);
      await tester.tap(find.text('My account'));
      await tester.pumpAndSettle();

      expect(_text(tester, 'ezpay-state:co-a1'), 'Not connected');
      expect(
        _text(tester, 'ezpay-state:co-star'),
        'Taking payments, paying out',
      );
      expect(_text(tester, 'ezpay-state:co-ace'), 'Stripe still needs details');
      expect(find.byKey(const ValueKey('ezpay-connect:co-star')), findsNothing);
      expect(
        find.descendant(
          of: find.byKey(const ValueKey('ezpay-connect:co-ace')),
          matching: find.text('Finish setup'),
        ),
        findsOneWidget,
      );

      await tester.tap(find.byKey(const ValueKey('ezpay-connect:co-a1')));
      await tester.pumpAndSettle();
      expect(posted.single, {'company_id': 'co-a1'});
      expect(find.text('Stripe refused: test'), findsOneWidget);

      // A branch connects its own account, into its own bank.
      await tester.tap(find.byKey(const ValueKey('ezpay-connect:fr-ct')));
      await tester.pumpAndSettle();
      expect(posted.last, {'company_id': 'co-a1', 'franchise_id': 'fr-ct'});
    },
  );

  testWidgets(
    'EzPay › Payments refunds a payment in full through its invoice',
    (tester) async {
      final posted = <Object?>[];
      await _pump(tester, posted: posted, ezpay: true);
      expect(
        find.text('\$125.00'),
        findsWidgets,
        reason: 'the payment on Overview',
      );
      await tester.tap(find.text('Payments'));
      await tester.pumpAndSettle();
      final refund = find.byKey(const ValueKey('ezpay-refund:txn_1'));
      await tester.ensureVisible(refund);
      await tester.pumpAndSettle();
      await tester.tap(refund);
      await tester.pumpAndSettle();
      expect(posted, isEmpty, reason: 'one press only asks');
      final yes = find.byKey(const ValueKey('ezpay-refund-yes:txn_1'));
      await tester.ensureVisible(yes);
      await tester.pumpAndSettle();
      await tester.tap(yes);
      await tester.pumpAndSettle();
      expect(posted.last, {
        'path': '/api/v1/invoices/inv-7/payments/pay-7/refund',
        'amount': '125.00',
      });
    },
  );

  testWidgets('EzPay › Disputes: search, then answer one in place', (
    tester,
  ) async {
    final posted = <Object?>[];
    await _pump(tester, posted: posted, ezpay: true);
    await tester.tap(find.text('Disputes · 1'));
    await tester.pumpAndSettle();
    expect(find.text('INV-00007'), findsOneWidget);
    expect(find.text('INV-00008'), findsOneWidget);

    await tester.enterText(
      find.byKey(const ValueKey('ezpay-disputes-search')),
      'INV-00008',
    );
    await tester.pumpAndSettle();
    expect(find.text('INV-00007'), findsNothing);
    await tester.enterText(
      find.byKey(const ValueKey('ezpay-disputes-search')),
      '',
    );
    await tester.pumpAndSettle();

    final respond = find.byKey(const ValueKey('ezpay-respond:dp_1'));
    await tester.ensureVisible(respond);
    await tester.tap(respond);
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('ezpay-answer-note')),
      'Swept on Nov 20.',
    );
    final send = find.byKey(const ValueKey('ezpay-answer-send'));
    await tester.ensureVisible(send);
    await tester.tap(send);
    await tester.pumpAndSettle();
    expect(posted.last, {
      'path': '/api/v1/ezpay/disputes/dp_1/respond',
      'payee': 'co-star',
      'note': 'Swept on Nov 20.',
    });
    expect(find.byKey(const ValueKey('ezpay-answer')), findsNothing);
  });

  testWidgets('EzPay › My account writes its settings at the view scope', (
    tester,
  ) async {
    final posted = <Object?>[];
    await _pump(tester, posted: posted, ezpay: true);
    await tester.tap(find.text('My account'));
    await tester.pumpAndSettle();

    final ach = find.byKey(const ValueKey('ezpay-set:ezpay.ach'));
    await tester.ensureVisible(ach);
    await tester.tap(ach);
    await tester.pumpAndSettle();
    expect(posted.last, {
      'path': '/api/v1/settings/ezpay.ach',
      'scope_type': 'organization',
      'scope_id': 'org-1',
      'value': false,
    });

    final fee = find.byKey(const ValueKey('ezpay-set:ezpay.card_fee_percent'));
    await tester.ensureVisible(fee);
    await tester.enterText(fee, '3');
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await tester.pumpAndSettle();
    expect(posted.last, {
      'path': '/api/v1/settings/ezpay.card_fee_percent',
      'scope_type': 'organization',
      'scope_id': 'org-1',
      'value': 3,
    });
  });

  testWidgets('EzPay › Cards forgets a saved card; Readers lists its readers', (
    tester,
  ) async {
    final posted = <Object?>[];
    await _pump(tester, posted: posted, ezpay: true);
    await tester.tap(find.text('Cards'));
    await tester.pumpAndSettle();
    expect(find.text('Visa ••4242'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('ezpay-forget:pm_1')));
    await tester.pumpAndSettle();
    expect(posted, isEmpty, reason: 'one press only asks');
    await tester.tap(find.byKey(const ValueKey('ezpay-forget-yes:pm_1')));
    await tester.pumpAndSettle();
    expect(posted.last, {
      'path': '/api/v1/ezpay/cards/pm_1',
      'method': 'DELETE',
      'payee': 'co-star',
    });

    await tester.tap(find.text('Readers'));
    await tester.pumpAndSettle();
    expect(find.text('Van 4'), findsOneWidget);
    expect(
      tester
          .widget<ButtonStyleButton>(
            find.byKey(const ValueKey('ezpay-reader-add')),
          )
          .onPressed,
      isNull,
      reason: 'a reader belongs to one account: pick it first',
    );
  });

  testWidgets(
    'EzPay Overview: no Pay out offer at \$0, and an empty month says so',
    (tester) async {
      await _pump(tester, posted: [], ezpay: true, noPayments: true);
      expect(find.byKey(const ValueKey('ezpay-recent-empty')), findsOneWidget);
      expect(find.textContaining('Pay out'), findsNothing);
    },
  );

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
  bool ezpay = false,
  bool noPayments = false,
  VoidCallback? onOpenEzPay,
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
      if (path.endsWith('/ezpay/summary')) {
        return _json({
          'data': {
            'available': 12500,
            'pending': 0,
            'week': 12500,
            'week_count': 1,
          },
        });
      }
      if (path.endsWith('/ezpay/transactions') && noPayments) {
        return _json({'data': []});
      }
      if (path.endsWith('/ezpay/transactions')) {
        return _json({
          'data': [
            {
              'id': 'txn_1',
              'type': 'Payment',
              'date': 'Dec 2, 10:00 AM',
              'customer': 'Pat Customer',
              'invoice': 'INV-00007',
              'invoice_id': 'inv-7',
              'payment_id': 'pay-7',
              'account': 'Chimney Star',
              'method': 'card',
              'method_label': 'Visa ••4242',
              'amount': 12500,
              'fee': 393,
              'net': 12107,
              'status': 'succeeded',
              'payout': 'Dec 4',
            },
          ],
        });
      }
      if (path.endsWith('/ezpay/payouts')) return _json({'data': []});
      if (path.endsWith('/ezpay/cards')) {
        return _json({
          'data': [
            {
              'id': 'pm_1',
              'payee': 'co-star',
              'account': 'Chimney Star',
              'customer': 'Pat Customer',
              'brand': 'Visa',
              'last4': '4242',
              'expires': '04/29',
            },
          ],
        });
      }
      if (path.endsWith('/ezpay/readers')) {
        return _json({
          'data': [
            {
              'id': 'tmr_1',
              'payee': 'co-star',
              'account': 'Chimney Star',
              'reader': 'Van 4',
              'device': 'stripe m2',
              'status': 'Online',
              'last': 'Dec 2, 10:00 AM',
            },
          ],
        });
      }
      if (request.method == 'DELETE') {
        posted.add({
          'path': path,
          'method': 'DELETE',
          ...request.url.queryParameters,
        });
        return _json({
          'data': {'removed': true},
        });
      }
      if (path.endsWith('/ezpay/disputes')) {
        Map<String, Object> d(String id, String inv, String status) => {
          'id': id,
          'payee': 'co-star',
          'account': 'Chimney Star',
          'opened': 'Dec 1',
          'customer': 'Pat Customer',
          'job': inv,
          'reason': 'Fraudulent',
          'amount': 12500,
          'status': status,
          'respond_by': 'Dec 10',
        };
        return _json({
          'data': [
            d('dp_1', 'INV-00007', 'needs_response'),
            d('dp_2', 'INV-00008', 'won'),
          ],
        });
      }
      if (path.endsWith('/respond')) {
        posted.add({'path': path, ...(jsonDecode(request.body) as Map)});
        return _json({
          'data': {
            'sent': ['uncategorized_text'],
          },
        });
      }
      if (path.endsWith('/settings')) {
        return _json({
          'data': [
            {'key': 'ezpay.ach', 'value': true},
            {'key': 'ezpay.card_fee_percent', 'value': 0},
            {'key': 'ezpay.tips', 'value': false},
          ],
        });
      }
      if (path.contains('/settings/') && request.method == 'PATCH') {
        posted.add({
          'path': path,
          ...request.url.queryParameters,
          ...(jsonDecode(request.body) as Map),
        });
        return _json({'data': {}});
      }
      if (path.endsWith('/refund')) {
        posted.add({'path': path, ...(jsonDecode(request.body) as Map)});
        return _json({'data': {}});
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
        body: ezpay
            ? EzPayScreen(api: api, session: session)
            : IntegrationsScreen(
                api: api,
                session: session,
                onOpenEzPay: onOpenEzPay,
              ),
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
