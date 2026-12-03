import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/screens/eztech/take_payment.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

class _FakeTerminal implements PaymentTerminal {
  final calls = <String>[];
  Object? fail;

  @override
  Future<void> collect({
    required PayMethod method,
    required String locationId,
    required Future<String> Function() fetchToken,
    required String clientSecret,
  }) async {
    calls.add('${method.name} $locationId $clientSecret ${await fetchToken()}');
    if (fail != null) throw fail!;
  }
}

/// EzTech Take payment (12-03): job → amount → Tap to Pay, Money's endpoints.
void main() {
  Future<(List<String>, _FakeTerminal)> pump(WidgetTester tester) async {
    final hits = <String>[];
    final terminal = _FakeTerminal();
    final api = ApiClient(
      client: MockClient((r) async {
        final p = r.url.path.replaceFirst('/api/v1', '');
        hits.add('${r.method} $p ${r.method == 'POST' ? r.body : ''}'.trim());
        Map<String, Object?> data = {};
        if (p == '/jobs') {
          return _json({
            'data': [
              {
                'id': 'j1',
                'number': '4821',
                'title': 'Sweep',
                'customer': {'name': 'Lena Park'},
              },
            ],
          });
        }
        if (p == '/ezpay/terminal/connection-token') {
          data = {'secret': 'pst_test_1', 'location_id': 'tml_1'};
        } else if (p == '/jobs/j1/terminal-payment') {
          data = {
            'client_secret': 'pi_1_secret',
            'payment_intent_id': 'pi_1',
            'amount_minor': 2500,
            'currency': 'usd',
            'location_id': 'tml_1',
          };
        } else if (p == '/jobs/j1/terminal-payment/pi_1') {
          data = {
            'status': 'succeeded',
            'amount_minor': 2500,
            'invoice_balance_minor': 0,
          };
        }
        return _json({'data': data});
      }),
    );
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: TakePaymentPage(api: api, terminal: terminal),
        ),
      ),
    );
    await tester.enterText(find.byKey(const ValueKey('pay-search')), '4821');
    await tester.testTextInput.receiveAction(TextInputAction.search);
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 50)),
    );
    await tester.pump();
    await tester.tap(find.byKey(const ValueKey('pay-job-j1')));
    await tester.pump();
    return (hits, terminal);
  }

  testWidgets('the balance is taken by Tap to Pay and shows Paid', (
    tester,
  ) async {
    final (hits, terminal) = await pump(tester);
    await tester.tap(find.byKey(const ValueKey('pay-tap')));
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 100)),
    );
    await tester.pump();

    expect(terminal.calls, ['tapToPay tml_1 pi_1_secret pst_test_1']);
    // No amount typed: the server takes the invoice balance.
    expect(hits, contains('POST /jobs/j1/terminal-payment {}'));
    expect(find.text('Paid \$25.00. Balance left: \$0.00.'), findsOneWidget);
  });

  testWidgets('a failed tap cancels the intent and says why', (tester) async {
    final (hits, terminal) = await pump(tester);
    terminal.fail = StateError('Card declined');
    await tester.enterText(find.byKey(const ValueKey('pay-amount')), '10.50');
    await tester.tap(find.byKey(const ValueKey('pay-reader')));
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 100)),
    );
    await tester.pump();

    expect(
      hits,
      contains('POST /jobs/j1/terminal-payment {"amount_minor":1050}'),
    );
    expect(hits, contains('POST /jobs/j1/terminal-payment/pi_1/cancel {}'));
    expect(find.byKey(const ValueKey('pay-error')), findsOneWidget);
  });
}

http.Response _json(Object body) => http.Response(
  jsonEncode(body),
  200,
  headers: {'content-type': 'application/json'},
);
