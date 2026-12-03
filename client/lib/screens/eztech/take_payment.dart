import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:mek_stripe_terminal/mek_stripe_terminal.dart';
import 'package:permission_handler/permission_handler.dart';

import '../../core/api_client.dart';

/// EzTech › Take payment (Jose 12-03, EzPay with Tap to Pay; Workiz Pay
/// parity): pick the job, the amount (blank = the invoice balance), then
/// Tap to Pay on this phone or the branch's Bluetooth reader. Money's server
/// makes the token and the PaymentIntent on the branch's payee and records the
/// payment on the invoice; this only drives the Stripe Terminal SDK.
class TakePaymentPage extends StatefulWidget {
  const TakePaymentPage({super.key, required this.api, this.terminal});

  final ApiClient api;

  /// Tests hand in a fake; the app uses the SDK.
  final PaymentTerminal? terminal;

  @override
  State<TakePaymentPage> createState() => _TakePaymentPageState();
}

enum PayMethod { tapToPay, reader }

/// The SDK steps, behind one seam so the screen can be tested.
abstract class PaymentTerminal {
  /// Connects (Tap to Pay or a Bluetooth reader) for the payee whose token
  /// [fetchToken] returns, then collects and confirms [clientSecret].
  Future<void> collect({
    required PayMethod method,
    required String locationId,
    required Future<String> Function() fetchToken,
    required String clientSecret,
  });
}

class StripePaymentTerminal implements PaymentTerminal {
  // ponytail: simulated outside release builds; real readers in release
  // (prod runs the live key, Money 12-03). Flip per build if staging needs real taps.
  static const _simulated = !kReleaseMode;

  @override
  Future<void> collect({
    required PayMethod method,
    required String locationId,
    required Future<String> Function() fetchToken,
    required String clientSecret,
  }) async {
    if (Terminal.isInitialized) {
      // A different job may be another branch's Stripe account.
      await Terminal.instance.clearCachedCredentials();
    } else {
      await Terminal.init(fetchToken: () => _token!());
    }
    _token = fetchToken;
    // Stripe Terminal refuses to start without location, and a reader without Bluetooth.
    // ponytail: Android only; on iPhone the SDK asks itself, and Field tracking already asked for location.
    if (defaultTargetPlatform == TargetPlatform.android) {
      await [
        Permission.locationWhenInUse,
        if (method == PayMethod.reader) ...[
          Permission.bluetoothScan,
          Permission.bluetoothConnect,
        ],
      ].request();
    }
    final t = Terminal.instance;
    if (await t.getConnectedReader() != null) await t.disconnectReader();

    final readers = await t
        .discoverReaders(
          method == PayMethod.tapToPay
              ? const TapToPayDiscoveryConfiguration(isSimulated: _simulated)
              : const BluetoothDiscoveryConfiguration(
                  isSimulated: _simulated,
                  timeout: Duration(seconds: 20),
                ),
        )
        .firstWhere((r) => r.isNotEmpty)
        .timeout(const Duration(seconds: 30));
    // ponytail: the first reader found; filter by EzPay › Readers serials if a branch keeps several M2s.
    await t.connectReader(
      readers.first,
      configuration: method == PayMethod.tapToPay
          ? TapToPayConnectionConfiguration(
              locationId: locationId,
              readerDelegate: _QuietTap(),
            )
          : BluetoothConnectionConfiguration(
              locationId: locationId,
              readerDelegate: _Quiet(),
            ),
    );
    final intent = await t.retrievePaymentIntent(clientSecret);
    await t.processPaymentIntent(intent);
  }

  static Future<String> Function()? _token;
}

class _QuietTap extends TapToPayReaderDelegate {
  @override
  void onStartInstallingUpdate(
    ReaderSoftwareUpdate update,
    Cancellable cancelUpdate,
  ) {}
  @override
  void onReportReaderSoftwareUpdateProgress(double progress) {}
  @override
  void onFinishInstallingUpdate(
    ReaderSoftwareUpdate? update,
    TerminalException? exception,
  ) {}
  @override
  void onRequestReaderDisplayMessage(ReaderDisplayMessage message) {}
  @override
  void onRequestReaderInput(List<ReaderInputOption> options) {}
}

class _Quiet extends MobileReaderDelegate {
  @override
  void onReportAvailableUpdate(ReaderSoftwareUpdate update) {}
  @override
  void onStartInstallingUpdate(
    ReaderSoftwareUpdate update,
    Cancellable cancelUpdate,
  ) {}
  @override
  void onReportReaderSoftwareUpdateProgress(double progress) {}
  @override
  void onFinishInstallingUpdate(
    ReaderSoftwareUpdate? update,
    TerminalException? exception,
  ) {}
  @override
  void onRequestReaderDisplayMessage(ReaderDisplayMessage message) {}
  @override
  void onRequestReaderInput(List<ReaderInputOption> options) {}
}

class _TakePaymentPageState extends State<TakePaymentPage> {
  final _search = TextEditingController();
  final _amount = TextEditingController();
  List<Map<String, dynamic>> _jobs = [];
  Map<String, dynamic>? _job;
  String? _status, _error;
  bool _busy = false;

  late final PaymentTerminal _terminal =
      widget.terminal ?? StripePaymentTerminal();

  @override
  void dispose() {
    _search.dispose();
    _amount.dispose();
    super.dispose();
  }

  Future<void> _find() async {
    final r = await widget.api.get('/jobs', {'search': _search.text.trim()});
    if (!mounted) return;
    setState(() {
      _error = r.ok ? null : r.reason;
      _jobs = (r.data as List? ?? const [])
          .whereType<Map<String, dynamic>>()
          .take(20)
          .toList();
    });
  }

  int? get _amountMinor {
    final t = _amount.text.trim().replaceAll(',', '').replaceAll(r'$', '');
    if (t.isEmpty) return null;
    final v = double.tryParse(t);
    return v == null ? -1 : (v * 100).round();
  }

  Future<void> _pay(PayMethod method) async {
    final job = _job!;
    final id = '${job['id']}';
    final amount = _amountMinor;
    if (amount != null && amount <= 0) {
      setState(
        () => _error = 'Type an amount, or leave it empty for the balance.',
      );
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
      _status = 'Getting ready…';
    });

    final token = await widget.api.post('/ezpay/terminal/connection-token', {
      'job_id': id,
    });
    final intent = token.ok
        ? await widget.api.post('/jobs/$id/terminal-payment', {
            'amount_minor': ?amount,
          })
        : token;
    if (!mounted) return;
    if (!intent.ok) {
      setState(() {
        _busy = false;
        _status = null;
        _error = intent.reason;
      });
      return;
    }
    final pi = intent.data as Map<String, dynamic>;
    setState(
      () => _status = method == PayMethod.tapToPay
          ? 'Hold the card to the back of the phone…'
          : 'Insert, tap or swipe the card on the reader…',
    );

    try {
      await _terminal.collect(
        method: method,
        locationId: '${pi['location_id']}',
        clientSecret: '${pi['client_secret']}',
        fetchToken: () async {
          final r = await widget.api.post('/ezpay/terminal/connection-token', {
            'job_id': id,
          });
          if (!r.ok) throw StateError(r.reason);
          return '${(r.data as Map)['secret']}';
        },
      );
    } catch (e) {
      unawaited(
        widget.api.post(
          '/jobs/$id/terminal-payment/${pi['payment_intent_id']}/cancel',
          {},
        ),
      );
      if (!mounted) return;
      setState(() {
        _busy = false;
        _status = null;
        _error = e is TerminalException ? e.message : '$e';
      });
      return;
    }

    final done = await widget.api.get(
      '/jobs/$id/terminal-payment/${pi['payment_intent_id']}',
    );
    if (!mounted) return;
    final d = (done.data as Map?) ?? const {};
    setState(() {
      _busy = false;
      _status = d['status'] == 'succeeded'
          ? 'Paid ${_money(d['amount_minor'])}. Balance left: ${_money(d['invoice_balance_minor'])}.'
          : 'Payment status: ${d['status'] ?? 'unknown'}.';
    });
  }

  static String _money(Object? minor) =>
      '\$${((minor as num? ?? 0) / 100).toStringAsFixed(2)}';

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final job = _job;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (job == null) ...[
          TextField(
            key: const ValueKey('pay-search'),
            controller: _search,
            textInputAction: TextInputAction.search,
            onSubmitted: (_) => _find(),
            decoration: InputDecoration(
              labelText: 'Job number or customer',
              border: const OutlineInputBorder(),
              suffixIcon: IconButton(
                icon: const Icon(Icons.search),
                onPressed: _find,
              ),
            ),
          ),
          for (final j in _jobs)
            ListTile(
              key: ValueKey('pay-job-${j['id']}'),
              title: Text('${j['number'] ?? ''} · ${j['title'] ?? ''}'),
              subtitle: Text('${(j['customer'] as Map?)?['name'] ?? ''}'),
              onTap: () => setState(() => _job = j),
            ),
        ] else ...[
          ListTile(
            contentPadding: EdgeInsets.zero,
            title: Text(
              '${job['number'] ?? ''} · ${job['title'] ?? ''}',
              style: t.titleMedium,
            ),
            subtitle: Text('${(job['customer'] as Map?)?['name'] ?? ''}'),
            trailing: TextButton(
              onPressed: _busy
                  ? null
                  : () => setState(() {
                      _job = null;
                      _status = null;
                      _error = null;
                    }),
              child: const Text('Change'),
            ),
          ),
          const SizedBox(height: 8),
          TextField(
            key: const ValueKey('pay-amount'),
            controller: _amount,
            enabled: !_busy,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            decoration: const InputDecoration(
              labelText: 'Amount',
              prefixText: r'$ ',
              helperText: 'Leave empty for the invoice balance.',
              border: OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 16),
          FilledButton.icon(
            key: const ValueKey('pay-tap'),
            onPressed: _busy ? null : () => _pay(PayMethod.tapToPay),
            icon: const Icon(Icons.contactless_outlined),
            label: const Text('Tap to Pay on this phone'),
          ),
          const SizedBox(height: 8),
          OutlinedButton.icon(
            key: const ValueKey('pay-reader'),
            onPressed: _busy ? null : () => _pay(PayMethod.reader),
            icon: const Icon(Icons.bluetooth),
            label: const Text('Card reader'),
          ),
        ],
        if (_status != null) ...[
          const SizedBox(height: 16),
          Text(
            _status!,
            key: const ValueKey('pay-status'),
            style: t.titleMedium,
          ),
        ],
        if (_error != null) ...[
          const SizedBox(height: 16),
          Text(
            _error!,
            key: const ValueKey('pay-error'),
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          ),
        ],
      ],
    );
  }
}
