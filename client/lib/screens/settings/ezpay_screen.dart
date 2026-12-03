import 'package:flutter/material.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/api_client.dart';
import '../../core/files.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../widgets/open_destination.dart';
import '../../widgets/search_picker.dart';
import '../../widgets/tab_bar_like.dart';

/// Settings › EzPay: card and bank payments, each company or branch paid into
/// its own bank through its own Stripe account (Jose, 2026-12-03: "Move Stripe
/// Integration into its own tab on Settings called EzPay ... Look at WorkizPay
/// for inspiration"). Laid out like Workiz Pay: a dashboard, then the money
/// (transactions, payouts, disputes), then who is paid and how.
///
/// Everything Stripe lives here; Integrations keeps a pointer row.
class EzPayScreen extends StatefulWidget {
  const EzPayScreen({super.key, required this.api, required this.session});

  final ApiClient api;
  final Session session;

  @override
  State<EzPayScreen> createState() => _EzPayScreenState();
}

/// Stripe's standard US pricing, which each connected account pays to Stripe
/// directly (Standard accounts: EzBizi adds no fee).
const _rates = {
  'card': '2.9% + 30¢',
  'ach': '0.8%, at most \$5',
  'wallets': '2.9% + 30¢',
  'bnpl': 'Affirm 6% + 30¢ · Klarna 5.99% + 30¢',
  'tap': '2.7% + 5¢',
  'instant':
      '1.5% of the payout', // ponytail: Stripe's posted US rate; re-read per account when built
};

String _money(num? cents) {
  final c = (cents ?? 0).round();
  final s = (c.abs() / 100).toStringAsFixed(2);
  final whole = s
      .split('.')[0]
      .replaceAllMapped(RegExp(r'\B(?=(\d{3})+$)'), (_) => ',');
  return '${c < 0 ? '−' : ''}\$$whole.${s.split('.')[1]}';
}

class _EzPayScreenState extends State<EzPayScreen> {
  bool _loading = true;
  bool _busy = false;
  Map<String, dynamic> _accounts = const {};
  Map<String, dynamic> _summary = const {};
  List<Map> _transactions = const [];
  List<Map> _payouts = const [];
  List<Map> _disputes = const [];
  List<Map> _cards = const [];
  List<Map> _readers = const [];
  Map<String, dynamic> _settings = const {};
  int _tab = 0;

  /// The tabs and parts built so far; each later build adds its key
  /// (disputes, settings, instant, readers, cards).
  // ponytail: one set, not a feature-flag system; it empties as the builds land.
  static const _built = {
    'overview',
    'payouts',
    'payments',
    'disputes',
    'account',
    'settings',
    'instant',
    'cards',
    'readers',
  };

  /// Workiz Pay's tab order; [_built] says which are drawn.
  static const _order = [
    'overview',
    'payouts',
    'payments',
    'cards',
    'disputes',
    'account',
    'readers',
  ];

  /// Open a tab by its key.
  void _go(String key) => setState(
    () => _tab = _order.where(_built.contains).toList().indexOf(key),
  );

  /// Payments since this day (Y-m-d); null is the start of this month.
  String? _from;
  String _range = 'This month';

  /// Which account the money tabs show: null is every account in view.
  String? _payee;
  String _search = '';
  String _status = 'all';

  List<Map> get _payees =>
      ((_accounts['payees'] as List?) ?? const []).cast<Map>();

  static String _key(Map p) => '${p['franchise_id'] ?? p['company_id']}';

  static bool _live(Map p) =>
      p['charges_enabled'] == true && p['payouts_enabled'] == true;

  static String _state(Map p) => p['stripe_account_id'] == null
      ? 'Not connected'
      : p['details_submitted'] != true
      ? 'Stripe still needs details'
      : p['charges_enabled'] != true
      ? 'Waiting for Stripe to switch on payments'
      : p['payouts_enabled'] != true
      ? 'Taking payments; payouts not on yet'
      : 'Taking payments, paying out';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final only = {'payee': ?_payee};
    final r = await Future.wait([
      widget.api.get('/invoices/payments-accounts'),
      widget.api.get('/ezpay/summary', only),
      widget.api.get('/ezpay/transactions', {...only, 'from': ?_from}),
      widget.api.get('/ezpay/payouts', only),
      widget.api.get('/ezpay/disputes', only),
      widget.api.get('/ezpay/cards', only),
      widget.api.get('/ezpay/readers', only),
      widget.api.get('/settings', _settingsScope),
    ]);
    if (!mounted) return;
    Map<String, dynamic> data(int i) => r[i].ok && r[i].body['data'] is Map
        ? (r[i].body['data'] as Map).cast<String, dynamic>()
        : const {};
    List<Map> rows(int i) => r[i].ok && r[i].body['data'] is List
        ? (r[i].body['data'] as List).cast<Map>()
        : const [];
    setState(() {
      _loading = false;
      _accounts = data(0);
      _summary = data(1);
      _transactions = rows(2);
      _payouts = rows(3);
      _disputes = rows(4);
      _cards = rows(5);
      _readers = rows(6);
      for (final c in _typedFields.values) {
        c.dispose();
      }
      _typedFields.clear();
      _settings = {
        for (final row in rows(7))
          if ('${row['key']}'.startsWith('ezpay.')) '${row['key']}': row,
      };
    });
  }

  Future<void> _connect(Map payee) async {
    setState(() => _busy = true);
    final r = await widget.api.post('/invoices/payments-account/onboarding', {
      'company_id': payee['company_id'],
      'franchise_id': ?payee['franchise_id'],
    });
    if (!mounted) return;
    setState(() => _busy = false);
    final data = r.ok ? r.body['data'] : null;
    final url = data is Map ? data['url'] as String? : null;
    if (url == null) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.reason)));
      return;
    }
    await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
  }

  /// Where My account's settings are read and written: the picked account's
  /// branch or company, else this view's own scope (the defaults).
  Map<String, String> get _settingsScope {
    final me = widget.session.me!;
    final p = _payee == null
        ? null
        : _payees.where((x) => _key(x) == _payee).firstOrNull;
    if (p == null) {
      return {
        'scope_type': me.scope.type,
        'scope_id': me.scope.id ?? me.organization.id,
      };
    }
    return p['franchise_id'] != null
        ? {'scope_type': 'franchise', 'scope_id': '${p['franchise_id']}'}
        : {'scope_type': 'company', 'scope_id': '${p['company_id']}'};
  }

  final Map<String, TextEditingController> _typedFields = {};

  TextEditingController _typed(String key) => _typedFields.putIfAbsent(
    key,
    () => TextEditingController(text: '${_settings[key]?['value'] ?? ''}'),
  );

  void _saveTyped(String key) {
    final typed = _typedFields[key]?.text.trim() ?? '';
    if (typed == '${_settings[key]?['value'] ?? ''}') return;
    _setSetting(
      key,
      key == 'ezpay.card_fee_percent' ? (num.tryParse(typed) ?? 0) : typed,
    );
  }

  Future<void> _setSetting(String key, Object value) async {
    final r = await widget.api.patch('/settings/$key', {
      'value': value,
    }, _settingsScope);
    if (!mounted) return;
    if (!r.ok) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(r.reason)));
      _typedFields[key]?.text = '${_settings[key]?['value'] ?? ''}';
      return;
    }
    setState(
      () => _settings = {
        ..._settings,
        key: {...?_settings[key] as Map?, 'value': value},
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_accounts['configured'] != true) {
      return const Center(
        child: Text('EzPay is not switched on for this server.'),
      );
    }
    final faces = <(String, IconData, Widget Function())>[
      // Workiz Pay's seven tabs, in its order (Jose, 2026-12-03), as each is built.
      for (final f in <(String, String, IconData, Widget Function())>[
        (
          'overview',
          'Overview',
          Icons.dashboard_outlined,
          () => _overview(context),
        ),
        (
          'payouts',
          'Payouts',
          Icons.account_balance_wallet_outlined,
          () => _payoutsTab(context),
        ),
        (
          'payments',
          'Payments',
          Icons.receipt_long_outlined,
          () => _transactionsTab(context),
        ),
        (
          'cards',
          'Cards',
          Icons.credit_card_outlined,
          () => _cardsTab(context),
        ),
        (
          'disputes',
          'Disputes · ${_disputes.where((d) => d['status'] == 'needs_response').length}',
          Icons.gavel_outlined,
          () => _disputesTab(context),
        ),
        (
          'account',
          'My account',
          Icons.manage_accounts_outlined,
          () => _accountTab(context),
        ),
        (
          'readers',
          'Readers',
          Icons.contactless_outlined,
          () => _readersTab(context),
        ),
      ])
        if (_built.contains(f.$1)) (f.$2, f.$3, f.$4),
    ];
    if (_tab >= faces.length) _tab = 0;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(20, 18, 20, 10),
          child: _header(context),
        ),
        TabBarLike(
          labels: [for (final f in faces) (f.$1, f.$2)],
          selected: _tab,
          onSelected: (i) => setState(() => _tab = i),
        ),
        const Divider(height: 1),
        Expanded(child: faces[_tab].$3()),
      ],
    );
  }

  // ── Header: the mark, the account picker, the state ───────────

  Widget _header(BuildContext context) {
    final t = Theme.of(context);
    final live = _payees.where(_live).length;
    // A Wrap, so a phone puts the account picker under the wordmark.
    return Wrap(
      spacing: 12,
      runSpacing: 10,
      alignment: WrapAlignment.spaceBetween,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            SvgPicture.asset(
              t.brightness == Brightness.dark
                  ? 'assets/logo/ezpay-wordmark-h-dark.svg'
                  : 'assets/logo/ezpay-wordmark-h-light.svg',
              height: 34,
              semanticsLabel: 'EzPay',
            ),
            const SizedBox(height: 2),
            Text(
              'Card and bank payments, paid into each company\'s or branch\'s own bank.',
              style: t.textTheme.bodySmall,
            ),
          ],
        ),
        const SizedBox.shrink(),
        SizedBox(
          width: 280,
          child: SearchPickerField<String>(
            key: const ValueKey('ezpay-account'),
            // '' is every account in view.
            value: _payee ?? '',
            label: 'Account',
            isDense: true,
            options: [
              const SearchOption(value: '', label: 'All accounts'),
              for (final p in _payees)
                if (p['stripe_account_id'] != null)
                  SearchOption(value: _key(p), label: '${p['name']}'),
            ],
            onChanged: (v) {
              setState(() => _payee = (v == null || v.isEmpty) ? null : v);
              _load();
            },
          ),
        ),
        const SizedBox(width: 12),
        Chip(
          avatar: Icon(
            live > 0 ? Icons.check_circle : Icons.info_outline,
            size: 18,
            color: t.brightness == Brightness.dark
                ? EzBiziTheme.ezPayTeal
                : EzBiziTheme.ezPayTealOnLight,
          ),
          label: Text(
            live > 0
                ? '$live of ${_payees.length} taking payments'
                : 'Not taking payments yet',
          ),
        ),
        const SizedBox(width: 12),
        Text(
          'powered by Stripe',
          style: t.textTheme.labelSmall?.copyWith(color: t.colorScheme.outline),
        ),
      ],
    );
  }

  /// A line under the tabs saying where the figures come from.
  Widget _asOf(BuildContext context) {
    final note = _summary['as_of'];
    if (note == null) return const SizedBox.shrink();
    final t = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Text(
        '$note',
        style: t.textTheme.labelMedium?.copyWith(color: t.colorScheme.tertiary),
      ),
    );
  }

  /// Accounts that still need something, with the button that fixes it.
  Widget _needs(BuildContext context) {
    final t = Theme.of(context);
    final waiting = [
      for (final p in _payees)
        if (p['stripe_account_id'] != null && !_live(p)) p,
    ];
    if (waiting.isEmpty) return const SizedBox.shrink();
    return Card(
      color: t.colorScheme.errorContainer.withValues(alpha: 0.35),
      margin: const EdgeInsets.only(bottom: 16),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          children: [
            for (final p in waiting)
              Row(
                children: [
                  Icon(Icons.warning_amber_rounded, color: t.colorScheme.error),
                  const SizedBox(width: 10),
                  Expanded(child: Text('${p['name']}: ${_state(p)}.')),
                  FilledButton.tonal(
                    onPressed: _busy ? null : () => _connect(p),
                    child: const Text('Finish setup'),
                  ),
                ],
              ),
          ],
        ),
      ),
    );
  }

  /// The Payments tab's date ranges, each the first day it reads from.
  static String _ymd(DateTime d) =>
      '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
  static final Map<String, String? Function(DateTime)> _ranges = {
    'Today': (n) => _ymd(n),
    'Last 7 days': (n) => _ymd(n.subtract(const Duration(days: 6))),
    'Last 30 days': (n) => _ymd(n.subtract(const Duration(days: 29))),
    'This month': (_) => null,
    'Last 3 months': (n) => _ymd(DateTime(n.year, n.month - 2, 1)),
    'This year': (n) => _ymd(DateTime(n.year, 1, 1)),
  };

  /// Refund a payment in full through its invoice, as Financials does; a
  /// part refund is made from the invoice.
  /// The payment whose Refund was pressed once: its row asks to confirm in
  /// place (no modal; theme_conventions_test).
  String? _confirmRefund;

  Future<void> _refund(Map x) async {
    setState(() {
      _busy = true;
      _confirmRefund = null;
    });
    final r = await widget.api.post(
      '/invoices/${x['invoice_id']}/payments/${x['payment_id']}/refund',
      {'amount': (((x['amount'] as num?) ?? 0) / 100).toStringAsFixed(2)},
    );
    if (!mounted) return;
    setState(() => _busy = false);
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(r.ok ? 'Refunded.' : r.reason)));
    if (r.ok) _load();
  }

  // ── Overview: the dashboard ───────────────────────────────────

  Widget _overview(BuildContext context) {
    final s = _summary;
    final t = Theme.of(context);
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        _needs(context),
        _asOf(context),
        Wrap(
          spacing: 16,
          runSpacing: 16,
          children: [
            _tile(
              context,
              'Balance',
              _money(s['available']),
              [
                'Available ${_money(s['available'])}',
                'On the way ${_money(s['pending'])}',
              ],
              action: ('Payouts', () => _go('payouts')),
            ),
            _tile(
              context,
              'Next payout',
              _money(s['next_payout']),
              [
                '${s['next_payout_on'] ?? '—'}',
                'to ${s['bank'] ?? 'each account\'s bank'}',
              ],
              action: ('All payouts', () => _go('payouts')),
            ),
            _tile(
              context,
              'Payments this week',
              _money(s['week']),
              [
                '${s['week_count'] ?? 0} payments',
                'This month ${_money(s['month'])} · ${s['month_count'] ?? 0}',
              ],
              action: ('All payments', () => _go('payments')),
            ),
            _tile(
              context,
              'Disputes',
              '${s['disputes_open'] ?? 0}',
              [
                'need a response',
                '${s['refunds_month'] ?? 0} refunds this month',
              ],
              action: _built.contains('disputes')
                  ? ('Disputes', () => _go('disputes'))
                  : null,
            ),
          ],
        ),
        const SizedBox(height: 20),
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Expanded(
              flex: 3,
              child: Card(
                margin: EdgeInsets.zero,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('Recent payments', style: t.textTheme.titleSmall),
                      const SizedBox(height: 6),
                      if (_transactions.isEmpty)
                        Text(
                          'No payments yet this month.',
                          key: const ValueKey('ezpay-recent-empty'),
                          style: t.textTheme.bodySmall,
                        ),
                      for (final x in _transactions.take(6))
                        ListTile(
                          dense: true,
                          contentPadding: EdgeInsets.zero,
                          leading: _methodIcon('${x['method']}'),
                          title: Text('${x['customer']}'),
                          subtitle: Text(
                            '${x['date']} · ${x['invoice']} · ${x['account']}',
                          ),
                          trailing: Column(
                            mainAxisAlignment: MainAxisAlignment.center,
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              Text(
                                _money(x['amount'] as num?),
                                style: t.textTheme.titleSmall,
                              ),
                              _statusChip(context, '${x['status']}'),
                            ],
                          ),
                        ),
                    ],
                  ),
                ),
              ),
            ),
            const SizedBox(width: 16),
            Expanded(
              flex: 2,
              child: Column(
                children: [
                  // Offered only when there is money to send now.
                  if (_built.contains('instant') &&
                      ((_summary['instant_available'] as num?) ?? 0) > 0) ...[
                    _instantOffer(context),
                    const SizedBox(height: 16),
                  ],
                  _checklist(context),
                ],
              ),
            ),
          ],
        ),
      ],
    );
  }

  Widget _tile(
    BuildContext context,
    String title,
    String big,
    List<String> lines, {
    (String, VoidCallback)? action,
  }) {
    final t = Theme.of(context);
    return ConstrainedBox(
      constraints: const BoxConstraints.tightFor(
        width: 254,
      ).copyWith(minHeight: 178),
      child: Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(title.toUpperCase(), style: t.textTheme.labelSmall),
              const SizedBox(height: 8),
              Text(big, style: t.textTheme.headlineSmall),
              for (final l in lines) Text(l, style: t.textTheme.bodySmall),
              const SizedBox(height: 8),
              if (action != null)
                TextButton(
                  style: TextButton.styleFrom(padding: EdgeInsets.zero),
                  onPressed: action.$2,
                  child: Text(action.$1),
                ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _instantOffer(BuildContext context) {
    final t = Theme.of(context);
    return SizedBox(
      width: double.infinity,
      child: Card(
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          side: BorderSide(color: t.colorScheme.primary),
          borderRadius: BorderRadius.circular(12),
        ),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('Instant payouts', style: t.textTheme.titleSmall),
              Text(
                'In the bank within 30 minutes, any day, for ${_rates['instant']}.',
                style: t.textTheme.bodySmall,
              ),
              const SizedBox(height: 8),
              FilledButton.icon(
                onPressed: () => _go('payouts'),
                icon: const Icon(Icons.bolt, size: 18),
                label: Text('Pay out ${_money(_summary['instant_available'])}'),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _checklist(BuildContext context) {
    final t = Theme.of(context);
    final anyLive = _payees.any(_live);
    bool on(String key) => _settings[key]?['value'] == true;
    Widget step(bool done, String label, [String? note]) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        children: [
          Icon(
            done ? Icons.check_circle : Icons.radio_button_unchecked,
            size: 18,
            color: done ? t.colorScheme.primary : t.colorScheme.outline,
          ),
          const SizedBox(width: 8),
          Expanded(child: Text(label)),
          if (note != null) Text(note, style: t.textTheme.bodySmall),
        ],
      ),
    );
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('Set up EzPay', style: t.textTheme.titleSmall),
            const SizedBox(height: 8),
            step(anyLive, 'Connect a company or branch to its bank'),
            step(true, 'Accept bank transfers (ACH)'),
            step(true, 'Apple Pay and Google Pay'),
            step(true, 'Pay link on every invoice'),
            if (_built.contains('settings')) ...[
              step(on('ezpay.pay_over_time'), 'Pay over time (Affirm, Klarna)'),
              step(on('ezpay.tips'), 'Let customers tip'),
              step(on('ezpay.surcharge'), 'Card fee to the customer'),
            ],
            step(false, 'Tap to Pay on phones', 'coming'),
          ],
        ),
      ),
    );
  }

  // ── Transactions ──────────────────────────────────────────────

  Widget _transactionsTab(BuildContext context) {
    final t = Theme.of(context);
    final q = _search.toLowerCase();
    final rows = [
      for (final x in _transactions)
        if ((_status == 'all' || x['status'] == _status) &&
            (q.isEmpty ||
                '${x['customer']} ${x['invoice']} ${x['id']}'
                    .toLowerCase()
                    .contains(q)))
          x,
    ];
    num sum(String k) => rows.fold<num>(0, (a, x) => a + ((x[k] as num?) ?? 0));
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        _asOf(context),
        Wrap(
          spacing: 12,
          runSpacing: 8,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            SizedBox(
              width: 300,
              child: TextField(
                key: const ValueKey('ezpay-search'),
                decoration: const InputDecoration(
                  prefixIcon: Icon(Icons.search),
                  hintText: 'Customer, invoice or payment id',
                  isDense: true,
                  border: OutlineInputBorder(),
                ),
                onChanged: (v) => setState(() => _search = v),
              ),
            ),
            SegmentedButton<String>(
              segments: const [
                ButtonSegment(value: 'all', label: Text('All')),
                ButtonSegment(value: 'succeeded', label: Text('Paid')),
                ButtonSegment(value: 'pending', label: Text('Processing')),
                ButtonSegment(value: 'refunded', label: Text('Refunded')),
                ButtonSegment(value: 'failed', label: Text('Failed')),
              ],
              selected: {_status},
              onSelectionChanged: (v) => setState(() => _status = v.first),
            ),
            SizedBox(
              width: 190,
              child: SearchPickerField<String>(
                key: const ValueKey('ezpay-range'),
                value: _range,
                isDense: true,
                options: [
                  for (final d in _ranges.keys)
                    SearchOption(value: d, label: d),
                ],
                onChanged: (d) {
                  if (d == null) return;
                  setState(() {
                    _range = d;
                    _from = _ranges[d]!(DateTime.now());
                  });
                  _load();
                },
              ),
            ),
          ],
        ),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: DataTable(
              headingTextStyle: t.textTheme.labelMedium,
              columns: const [
                DataColumn(label: Text('Date')),
                DataColumn(label: Text('Type')),
                DataColumn(label: Text('Customer')),
                DataColumn(label: Text('Invoice')),
                DataColumn(label: Text('Account')),
                DataColumn(label: Text('Method')),
                DataColumn(label: Text('Amount'), numeric: true),
                DataColumn(label: Text('Fee'), numeric: true),
                DataColumn(label: Text('Net'), numeric: true),
                DataColumn(label: Text('Status')),
                DataColumn(label: Text('Payout')),
                DataColumn(label: Text('')),
              ],
              rows: [
                for (final x in rows)
                  DataRow(
                    cells: [
                      DataCell(Text('${x['date']}')),
                      DataCell(Text('${x['type'] ?? 'Payment'}')),
                      DataCell(Text('${x['customer']}')),
                      DataCell(Text('${x['invoice']}')),
                      DataCell(Text('${x['account']}')),
                      DataCell(
                        Row(
                          children: [
                            _methodIcon('${x['method']}'),
                            const SizedBox(width: 6),
                            Text('${x['method_label']}'),
                          ],
                        ),
                      ),
                      DataCell(Text(_money(x['amount'] as num?))),
                      DataCell(Text(_money(-((x['fee'] as num?) ?? 0)))),
                      DataCell(Text(_money(x['net'] as num?))),
                      DataCell(_statusChip(context, '${x['status']}')),
                      DataCell(Text('${x['payout'] ?? '—'}')),
                      DataCell(
                        x['status'] != 'succeeded' || x['payment_id'] == null
                            ? const SizedBox.shrink()
                            : _confirmRefund == x['id']
                            ? Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Text(
                                    'Refund ${_money(x['amount'] as num?)}?',
                                  ),
                                  TextButton(
                                    key: ValueKey(
                                      'ezpay-refund-yes:${x['id']}',
                                    ),
                                    onPressed: _busy ? null : () => _refund(x),
                                    child: const Text('Yes, refund'),
                                  ),
                                  TextButton(
                                    onPressed: () =>
                                        setState(() => _confirmRefund = null),
                                    child: const Text('No'),
                                  ),
                                ],
                              )
                            : TextButton(
                                key: ValueKey('ezpay-refund:${x['id']}'),
                                onPressed: _busy
                                    ? null
                                    : () => setState(
                                        () => _confirmRefund = '${x['id']}',
                                      ),
                                child: const Text('Refund'),
                              ),
                      ),
                    ],
                  ),
                DataRow(
                  cells: [
                    DataCell(
                      Text(
                        '${rows.length} payments',
                        style: t.textTheme.labelLarge,
                      ),
                    ),
                    for (var i = 0; i < 5; i++)
                      const DataCell(SizedBox.shrink()),
                    DataCell(
                      Text(
                        _money(sum('amount')),
                        style: t.textTheme.labelLarge,
                      ),
                    ),
                    DataCell(
                      Text(_money(-sum('fee')), style: t.textTheme.labelLarge),
                    ),
                    DataCell(
                      Text(_money(sum('net')), style: t.textTheme.labelLarge),
                    ),
                    for (var i = 0; i < 3; i++)
                      const DataCell(SizedBox.shrink()),
                  ],
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  // ── Payouts ───────────────────────────────────────────────────

  Widget _payoutsTab(BuildContext context) {
    final t = Theme.of(context);
    final s = _summary;
    Widget line(String a, String b, {Color? color}) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        children: [
          Expanded(
            child: Text(a, style: TextStyle(color: color)),
          ),
          Text(b, style: t.textTheme.titleSmall?.copyWith(color: color)),
        ],
      ),
    );
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        _asOf(context),
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            SizedBox(
              width: 360,
              child: Card(
                margin: EdgeInsets.zero,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('TOTAL BALANCE', style: t.textTheme.labelSmall),
                      Text(
                        _money(
                          ((s['available'] as num?) ?? 0) +
                              ((s['pending'] as num?) ?? 0),
                        ),
                        style: t.textTheme.headlineMedium,
                      ),
                      const SizedBox(height: 8),
                      line('On the way to the bank', _money(s['pending'])),
                      line('Available now', _money(s['available'])),
                      line(
                        'Available for instant payout',
                        _money(s['instant_available']),
                        color: t.colorScheme.primary,
                      ),
                      if (_built.contains('instant')) ...[
                        const SizedBox(height: 12),
                        if (_payee == null)
                          Text(
                            'Pick an account at the top to pay its balance out now.',
                            style: t.textTheme.bodySmall,
                          )
                        else if (!_confirmInstant)
                          FilledButton.icon(
                            key: const ValueKey('ezpay-instant'),
                            onPressed:
                                ((s['instant_available'] as num?) ?? 0) > 0 &&
                                    !_busy
                                ? () => setState(() => _confirmInstant = true)
                                : null,
                            icon: const Icon(Icons.bolt),
                            label: Text(
                              'Pay out ${_money(s['instant_available'])} now',
                            ),
                          )
                        else
                          Wrap(
                            spacing: 8,
                            crossAxisAlignment: WrapCrossAlignment.center,
                            children: [
                              Text(
                                'Send ${_money(s['instant_available'])}, less ${_rates['instant']}?',
                              ),
                              FilledButton(
                                key: const ValueKey('ezpay-instant-yes'),
                                onPressed: _busy ? null : _instantPayout,
                                child: const Text('Yes, pay out'),
                              ),
                              TextButton(
                                onPressed: () =>
                                    setState(() => _confirmInstant = false),
                                child: const Text('No'),
                              ),
                            ],
                          ),
                        const SizedBox(height: 4),
                        Text(
                          'Within 30 minutes to a debit card · ${_rates['instant']}',
                          style: t.textTheme.bodySmall,
                        ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
            const SizedBox(width: 16),
            Expanded(
              child: Card(
                margin: EdgeInsets.zero,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('Standard payouts', style: t.textTheme.titleSmall),
                      Text(
                        'Daily, 2 business days after a card payment; bank transfers about 4.',
                        style: t.textTheme.bodySmall,
                      ),
                      const SizedBox(height: 8),
                      line('Bank', '${s['bank'] ?? '—'}'),
                      line('Schedule', 'Daily'),
                      line(
                        'Next payout',
                        '${_money(s['next_payout'])} · ${s['next_payout_on'] ?? '—'}',
                      ),
                      const SizedBox(height: 8),
                      Text(
                        'Change the bank or schedule in the account\'s Stripe Dashboard.',
                        style: t.textTheme.bodySmall,
                      ),
                      TextButton.icon(
                        style: TextButton.styleFrom(padding: EdgeInsets.zero),
                        onPressed: () => launchUrl(
                          Uri.parse(
                            'https://dashboard.stripe.com/settings/payouts',
                          ),
                          mode: LaunchMode.externalApplication,
                        ),
                        icon: const Icon(Icons.open_in_new, size: 16),
                        label: const Text('Open Stripe Dashboard'),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ],
        ),
        const SizedBox(height: 20),
        Text('All payouts', style: t.textTheme.titleMedium),
        const SizedBox(height: 8),
        Card(
          margin: EdgeInsets.zero,
          child: SizedBox(
            width: double.infinity,
            child: DataTable(
              headingTextStyle: t.textTheme.labelMedium,
              columns: const [
                DataColumn(label: Text('Arrives')),
                DataColumn(label: Text('Account')),
                DataColumn(label: Text('Type')),
                DataColumn(label: Text('Amount'), numeric: true),
                DataColumn(label: Text('Status')),
                DataColumn(label: Text('Bank')),
              ],
              rows: [
                for (final p in _payouts)
                  DataRow(
                    cells: [
                      DataCell(Text('${p['arrives']}')),
                      DataCell(Text('${p['account']}')),
                      DataCell(Text('${p['type']}')),
                      DataCell(Text(_money(p['amount'] as num?))),
                      DataCell(_statusChip(context, '${p['status']}')),
                      DataCell(Text('${p['bank']}')),
                    ],
                  ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  // ── Disputes ──────────────────────────────────────────────────

  String _disputeSearch = '';
  String _disputeView = 'all';

  /// The dispute being answered, its note and the one file going with it.
  Map? _answering;
  final _note = TextEditingController();
  PickedBytes? _evidenceFile;
  bool _confirmAccept = false;

  @override
  void dispose() {
    _note.dispose();
    for (final c in [..._typedFields.values, ..._readerForm.values]) {
      c.dispose();
    }
    super.dispose();
  }

  Widget _disputesTab(BuildContext context) {
    final t = Theme.of(context);
    final q = _disputeSearch.toLowerCase();
    final rows = [
      for (final d in _disputes)
        if ((_disputeView == 'all' ||
                (_disputeView == 'needs' && d['status'] == 'needs_response') ||
                d['status'] == _disputeView) &&
            (q.isEmpty ||
                '${d['customer']} ${d['job']} ${d['reason']} ${_money(d['amount'] as num?)}'
                    .toLowerCase()
                    .contains(q)))
          d,
    ];
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        _asOf(context),
        Wrap(
          spacing: 12,
          runSpacing: 8,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            SizedBox(
              width: 300,
              child: TextField(
                key: const ValueKey('ezpay-disputes-search'),
                decoration: const InputDecoration(
                  prefixIcon: Icon(Icons.search),
                  hintText: 'Customer, invoice or amount',
                  isDense: true,
                  border: OutlineInputBorder(),
                ),
                onChanged: (v) => setState(() => _disputeSearch = v),
              ),
            ),
            SegmentedButton<String>(
              segments: const [
                ButtonSegment(value: 'needs', label: Text('Needs response')),
                ButtonSegment(value: 'all', label: Text('All')),
                ButtonSegment(value: 'won', label: Text('Won')),
                ButtonSegment(value: 'lost', label: Text('Lost')),
              ],
              selected: {_disputeView},
              onSelectionChanged: (v) => setState(() => _disputeView = v.first),
            ),
            // The `invoice.disputed` trigger lives in Automations.
            OutlinedButton.icon(
              key: const ValueKey('ezpay-dispute-automation'),
              onPressed: () => OpenDestination.of(context)?.call('automations'),
              icon: const Icon(Icons.bolt_outlined, size: 18),
              label: const Text('Add automation'),
            ),
          ],
        ),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: DataTable(
              headingTextStyle: t.textTheme.labelMedium,
              columns: const [
                DataColumn(label: Text('Opened')),
                DataColumn(label: Text('Customer')),
                DataColumn(label: Text('Invoice')),
                DataColumn(label: Text('Account')),
                DataColumn(label: Text('Reason')),
                DataColumn(label: Text('Amount'), numeric: true),
                DataColumn(label: Text('Status')),
                DataColumn(label: Text('Respond by')),
                DataColumn(label: Text('')),
              ],
              rows: [
                for (final d in rows)
                  DataRow(
                    cells: [
                      DataCell(Text('${d['opened']}')),
                      DataCell(Text('${d['customer']}')),
                      DataCell(Text('${d['job']}')),
                      DataCell(Text('${d['account']}')),
                      DataCell(Text('${d['reason']}')),
                      DataCell(Text(_money(d['amount'] as num?))),
                      DataCell(_statusChip(context, '${d['status']}')),
                      DataCell(Text('${d['respond_by'] ?? '—'}')),
                      DataCell(
                        d['status'] == 'needs_response'
                            ? FilledButton.tonal(
                                key: ValueKey('ezpay-respond:${d['id']}'),
                                onPressed: () => setState(() {
                                  _answering = d;
                                  _note.clear();
                                  _evidenceFile = null;
                                  _confirmAccept = false;
                                }),
                                child: const Text('Respond'),
                              )
                            : const SizedBox.shrink(),
                      ),
                    ],
                  ),
              ],
            ),
          ),
        ),
        if (rows.isEmpty)
          Padding(
            padding: const EdgeInsets.all(16),
            child: Text(
              _disputes.isEmpty ? 'No disputes. Good.' : 'None match.',
              style: t.textTheme.bodySmall,
            ),
          ),
        if (_answering case final d?) ...[
          const SizedBox(height: 16),
          _answer(context, d),
        ],
        const SizedBox(height: 12),
        Text(
          'Respond sends Stripe the invoice as the receipt, the customer\'s name and email, '
          'what was done and when, your note and one file (photos, a signed estimate). '
          'A new dispute raises "Payment disputed" in Automations.',
          style: t.textTheme.bodySmall,
        ),
      ],
    );
  }

  /// The answer to one dispute, in place under the list (no modal).
  Widget _answer(BuildContext context, Map d) {
    final t = Theme.of(context);
    return Card(
      key: const ValueKey('ezpay-answer'),
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '${d['customer']} disputed ${_money(d['amount'] as num?)} (${d['job']}): ${d['reason']}',
              style: t.textTheme.titleSmall,
            ),
            const SizedBox(height: 8),
            TextField(
              key: const ValueKey('ezpay-answer-note'),
              controller: _note,
              minLines: 3,
              maxLines: 8,
              decoration: const InputDecoration(
                labelText: 'What happened (Stripe shows this to the bank)',
                border: OutlineInputBorder(),
              ),
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                OutlinedButton.icon(
                  key: const ValueKey('ezpay-answer-file'),
                  onPressed: () async {
                    final f = await Files.pickBytes(
                      accept: '.pdf,.jpg,.jpeg,.png',
                    );
                    if (f != null && mounted) setState(() => _evidenceFile = f);
                  },
                  icon: const Icon(Icons.attach_file, size: 18),
                  label: Text(_evidenceFile?.name ?? 'Attach a file'),
                ),
                FilledButton(
                  key: const ValueKey('ezpay-answer-send'),
                  onPressed: _busy ? null : () => _sendAnswer(d),
                  child: const Text('Send to Stripe'),
                ),
                if (!_confirmAccept)
                  TextButton(
                    key: const ValueKey('ezpay-accept'),
                    onPressed: () => setState(() => _confirmAccept = true),
                    child: const Text('Accept the dispute'),
                  )
                else ...[
                  Text('The customer keeps ${_money(d['amount'] as num?)}.'),
                  TextButton(
                    key: const ValueKey('ezpay-accept-yes'),
                    onPressed: _busy ? null : () => _acceptDispute(d),
                    child: const Text('Yes, accept'),
                  ),
                  TextButton(
                    onPressed: () => setState(() => _confirmAccept = false),
                    child: const Text('No'),
                  ),
                ],
                TextButton(
                  onPressed: () => setState(() => _answering = null),
                  child: const Text('Close'),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  bool _confirmInstant = false;

  Future<void> _instantPayout() async {
    setState(() {
      _busy = true;
      _confirmInstant = false;
    });
    final r = await widget.api.post('/ezpay/payouts/instant', {
      'payee': _payee,
    });
    _done(r, 'On its way: usually within 30 minutes.');
  }

  Future<void> _sendAnswer(Map d) async {
    setState(() => _busy = true);
    final path = '/ezpay/disputes/${d['id']}/respond';
    final fields = {'payee': '${d['payee']}', 'note': _note.text.trim()};
    final f = _evidenceFile;
    final r = f == null
        ? await widget.api.post(path, fields)
        : await widget.api.postFile(
            path,
            'file',
            f.name,
            f.bytes,
            fields: fields,
          );
    _done(r, 'Sent to Stripe. It decides within about 75 days.');
  }

  Future<void> _acceptDispute(Map d) async {
    setState(() => _busy = true);
    final r = await widget.api.post('/ezpay/disputes/${d['id']}/accept', {
      'payee': '${d['payee']}',
    });
    _done(r, 'Accepted.');
  }

  void _done(ApiResponse r, String ok) {
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (r.ok) _answering = null;
    });
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(r.ok ? ok : r.reason)));
    if (r.ok) _load();
  }

  // ── My account: who is paid, how customers pay, fees ─────────

  Widget _accountTab(BuildContext context) {
    final t = Theme.of(context);
    final may = _accounts['may_connect'] == true;
    Map? row(String key) => _settings[key] as Map?;
    Widget section(String title, String sub, List<Widget> children) => Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(title, style: t.textTheme.titleMedium),
          Text(sub, style: t.textTheme.bodySmall),
          const SizedBox(height: 4),
          ...children,
          const Divider(height: 28),
        ],
      ),
    );
    Widget value(String label, String v, {bool edit = true}) => ListTile(
      dense: true,
      contentPadding: EdgeInsets.zero,
      title: Text(label),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(v, style: t.textTheme.titleSmall),
          if (edit)
            IconButton(
              onPressed: () {},
              icon: const Icon(Icons.edit_outlined, size: 18),
            ),
        ],
      ),
    );
    Widget toggle(String key, String fallback, [String? sub]) => SwitchListTile(
      dense: true,
      contentPadding: EdgeInsets.zero,
      title: Text('${row(key)?['label'] ?? fallback}'),
      subtitle: sub == null ? null : Text(sub),
      value: row(key)?['value'] == true,
      onChanged: (v) => _setSetting(key, v),
    );
    // A typed value, saved on Enter or when the field loses focus.
    Widget text(String key, String label, String hint) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: SizedBox(
        width: 360,
        child: Focus(
          onFocusChange: (has) {
            if (!has) _saveTyped(key);
          },
          child: TextField(
            key: ValueKey('ezpay-set:$key'),
            controller: _typed(key),
            decoration: InputDecoration(
              labelText: label,
              helperText: hint,
              isDense: true,
              border: const OutlineInputBorder(),
            ),
            onSubmitted: (_) => _saveTyped(key),
          ),
        ),
      ),
    );
    Widget method(
      IconData icon,
      String label,
      String note,
      String rate,
      Widget trailing,
    ) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(
        children: [
          Icon(icon),
          const SizedBox(width: 14),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(label),
                Text(note, style: t.textTheme.bodySmall),
              ],
            ),
          ),
          SizedBox(
            width: 330,
            child: Text(rate, style: t.textTheme.titleSmall),
          ),
          SizedBox(
            width: 90,
            child: Align(alignment: Alignment.centerRight, child: trailing),
          ),
        ],
      ),
    );
    Widget onSwitch(String key, {bool fallback = true}) => Switch(
      key: ValueKey('ezpay-set:$key'),
      value: row(key)?['value'] as bool? ?? fallback,
      onChanged: (v) => _setSetting(key, v),
    );
    Widget coming() => Text(
      'Coming',
      style: t.textTheme.labelMedium?.copyWith(color: t.colorScheme.outline),
    );

    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        section(
          'Accounts',
          'Each brand, and each branch that is paid into its own bank. A branch without its own account is paid into its brand\'s.',
          [
            for (final p in _payees)
              Padding(
                padding: EdgeInsets.only(
                  left: p['franchise_id'] == null ? 0 : 24,
                  top: 3,
                  bottom: 3,
                ),
                child: Row(
                  children: [
                    Icon(
                      _live(p) ? Icons.check_circle : Icons.circle_outlined,
                      size: 16,
                      color: _live(p)
                          ? t.colorScheme.primary
                          : t.colorScheme.outline,
                    ),
                    const SizedBox(width: 10),
                    Expanded(child: Text('${p['name'] ?? ''}')),
                    SizedBox(
                      width: 280,
                      child: Text(
                        _state(p),
                        key: ValueKey('ezpay-state:${_key(p)}'),
                        style: t.textTheme.bodySmall,
                      ),
                    ),
                    SizedBox(
                      width: 130,
                      child: may && !_live(p)
                          ? FilledButton.tonal(
                              key: ValueKey('ezpay-connect:${_key(p)}'),
                              onPressed: _busy ? null : () => _connect(p),
                              child: Text(
                                p['stripe_account_id'] == null
                                    ? 'Connect'
                                    : 'Finish setup',
                              ),
                            )
                          : const SizedBox.shrink(),
                    ),
                  ],
                ),
              ),
          ],
        ),
        if (_built.contains('settings')) ...[
          Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: Text(
              _payee == null
                  ? 'Settings below are the defaults for every company and branch. Pick an account at the top to change one alone.'
                  : 'Settings below are this account\'s own.',
              key: const ValueKey('ezpay-settings-scope'),
              style: t.textTheme.labelMedium?.copyWith(
                color: t.colorScheme.tertiary,
              ),
            ),
          ),
          section(
            'Payment settings',
            'What customers can pay with on the Pay link, and Stripe\'s rate for each.',
            [
              method(
                Icons.credit_card,
                'Cards',
                'Visa, Mastercard, Amex, Discover; Apple Pay and Google Pay come with them',
                _rates['card']!,
                Text('Always on', style: t.textTheme.labelMedium),
              ),
              method(
                Icons.account_balance,
                'Bank transfer (ACH)',
                'Clears in about 4 business days',
                _rates['ach']!,
                onSwitch('ezpay.ach'),
              ),
              method(
                Icons.calendar_month_outlined,
                'Pay over time',
                'Affirm and Klarna: the customer pays in instalments, you are paid in full. Turn them on in Stripe too.',
                _rates['bnpl']!,
                onSwitch('ezpay.pay_over_time', fallback: false),
              ),
            ],
          ),
          section(
            'Card fee to the customer',
            'Covers the card processing fee. Bank transfers never carry it.',
            [
              text(
                'ezpay.card_fee_percent',
                'Card fee (%)',
                '0 is off; at most 3',
              ),
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: t.colorScheme.tertiaryContainer.withValues(alpha: 0.4),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: const Text(
                  'The law: at most 3%, credit cards only (never debit or prepaid), shown to the customer before '
                  'they pay, and not allowed in Connecticut, Massachusetts or Puerto Rico. EzPay skips it for '
                  'branches in those states and gives it straight back when the card turns out to be debit or prepaid.',
                ),
              ),
            ],
          ),
          section('Tips', 'The Pay link offers a tip for the technician.', [
            toggle('ezpay.tips', 'Customers can leave a tip'),
            text(
              'ezpay.tip_choices',
              'Suggested tips (%)',
              'For example 10,15,20',
            ),
          ]),
          section(
            'On the customer\'s statement and receipt',
            'Card statements show the business name, then this.',
            [
              text(
                'ezpay.statement_suffix',
                'After the business name',
                'Up to 10 letters, for example NY',
              ),
              toggle('ezpay.receipts', 'Email the customer a receipt'),
            ],
          ),
          section(
            'Notifications',
            'An email, text or task for each payment is an automation.',
            [
              Align(
                alignment: Alignment.centerLeft,
                child: OutlinedButton.icon(
                  key: const ValueKey('ezpay-notify-automation'),
                  onPressed: () =>
                      OpenDestination.of(context)?.call('automations'),
                  icon: const Icon(Icons.bolt_outlined, size: 18),
                  label: const Text('Automations › Invoice paid'),
                ),
              ),
            ],
          ),
          section(
            'Tap to Pay',
            'Technicians take cards on their phone in the EzTech app, no reader.',
            [
              method(
                Icons.android,
                'Tap to Pay on Android',
                'NFC phones with Android 11 or later',
                _rates['tap']!,
                coming(),
              ),
              method(
                Icons.phone_iphone,
                'Tap to Pay on iPhone',
                'iPhone XS or later; waiting on Apple\'s approval',
                _rates['tap']!,
                coming(),
              ),
            ],
          ),
        ],
        if (_built.contains('instant'))
          section(
            'Instant payouts',
            'In the bank within 30 minutes, any day.',
            [
              value('Fee', _rates['instant']!, edit: false),
              value(
                'Daily limit',
                '${_summary['instant_limit'] ?? 'Set by Stripe per account'}',
                edit: false,
              ),
            ],
          ),
        section(
          'Standard payouts',
          'Daily, 2 business days after a card payment; bank transfers about 4.',
          [
            value('Bank', '${_summary['bank'] ?? '—'}', edit: false),
            Align(
              alignment: Alignment.centerLeft,
              child: TextButton.icon(
                // Standard accounts: the bank lives in the business's own Stripe Dashboard.
                onPressed: () => launchUrl(
                  Uri.parse('https://dashboard.stripe.com/settings/payouts'),
                  mode: LaunchMode.externalApplication,
                ),
                icon: const Icon(Icons.open_in_new, size: 16),
                label: const Text('Change the bank in Stripe'),
              ),
            ),
          ],
        ),
        section(
          'Transaction details and fees',
          'Stripe\'s standard US pricing, paid by each account to Stripe. EzBizi adds nothing.',
          [
            value('Charged currency', 'USD', edit: false),
            value('Card typed in or online', _rates['card']!, edit: false),
            value(
              'Card in person (Tap to Pay, reader)',
              _rates['tap']!,
              edit: false,
            ),
            value('Bank transfer (ACH)', _rates['ach']!, edit: false),
            value('Instant payout', _rates['instant']!, edit: false),
            value('Dispute', '\$15, refunded if you win', edit: false),
          ],
        ),
      ],
    );
  }

  // ── Cards: customers' saved cards ─────────────────────────────

  String _cardSearch = '';
  String? _confirmForget;

  Widget _cardsTab(BuildContext context) {
    final t = Theme.of(context);
    final q = _cardSearch.toLowerCase();
    final rows = [
      for (final c in _cards)
        if (q.isEmpty ||
            '${c['customer']} ${c['brand']} ${c['last4']} ${c['account']}'
                .toLowerCase()
                .contains(q))
          c,
    ];
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        Text(
          'Cards customers saved when they paid. Their next Pay link offers them; nothing is charged without the customer.',
          style: t.textTheme.bodySmall,
        ),
        const SizedBox(height: 12),
        SizedBox(
          width: 300,
          child: TextField(
            key: const ValueKey('ezpay-cards-search'),
            decoration: const InputDecoration(
              prefixIcon: Icon(Icons.search),
              hintText: 'Customer or last 4 digits',
              isDense: true,
              border: OutlineInputBorder(),
            ),
            onChanged: (v) => setState(() => _cardSearch = v),
          ),
        ),
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: DataTable(
              headingTextStyle: t.textTheme.labelMedium,
              columns: const [
                DataColumn(label: Text('Customer')),
                DataColumn(label: Text('Card')),
                DataColumn(label: Text('Expires')),
                DataColumn(label: Text('Account')),
                DataColumn(label: Text('')),
              ],
              rows: [
                for (final c in rows)
                  DataRow(
                    cells: [
                      DataCell(Text('${c['customer'] ?? '—'}')),
                      DataCell(Text('${c['brand']} ••${c['last4']}')),
                      DataCell(Text('${c['expires']}')),
                      DataCell(Text('${c['account']}')),
                      DataCell(
                        _confirmForget == c['id']
                            ? Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  TextButton(
                                    key: ValueKey(
                                      'ezpay-forget-yes:${c['id']}',
                                    ),
                                    onPressed: _busy ? null : () => _forget(c),
                                    child: const Text('Yes, forget it'),
                                  ),
                                  TextButton(
                                    onPressed: () =>
                                        setState(() => _confirmForget = null),
                                    child: const Text('No'),
                                  ),
                                ],
                              )
                            : TextButton(
                                key: ValueKey('ezpay-forget:${c['id']}'),
                                onPressed: () => setState(
                                  () => _confirmForget = '${c['id']}',
                                ),
                                child: const Text('Forget'),
                              ),
                      ),
                    ],
                  ),
              ],
            ),
          ),
        ),
        if (rows.isEmpty)
          Padding(
            padding: const EdgeInsets.all(16),
            child: Text(
              _cards.isEmpty
                  ? 'No saved cards yet. Customers can save one on the Pay link.'
                  : 'None match.',
              style: t.textTheme.bodySmall,
            ),
          ),
        const Divider(height: 32),
        Text('Expense cards', style: t.textTheme.titleMedium),
        Text(
          'Company cards for your team (Workiz\'s Expense card) need Stripe Issuing, which Stripe has to switch on '
          'for accounts that keep their own Stripe Dashboard. Not asked for yet.',
          style: t.textTheme.bodySmall,
        ),
      ],
    );
  }

  Future<void> _forget(Map c) async {
    setState(() {
      _busy = true;
      _confirmForget = null;
    });
    final r = await widget.api.delete('/ezpay/cards/${c['id']}', {
      'payee': '${c['payee']}',
    });
    _done(r, 'Forgotten.');
  }

  // ── Readers: Stripe card readers and Tap to Pay ───────────────

  bool _adding = false;
  final Map<String, TextEditingController> _readerForm = {
    for (final k in ['code', 'label', 'line1', 'city', 'state', 'postal_code'])
      k: TextEditingController(),
  };
  String _readerSearch = '';
  String? _confirmRemoveReader;

  Widget _readersTab(BuildContext context) {
    final t = Theme.of(context);
    final q = _readerSearch.toLowerCase();
    final rows = [
      for (final r in _readers)
        if (q.isEmpty ||
            '${r['reader']} ${r['account']} ${r['device']}'
                .toLowerCase()
                .contains(q))
          r,
    ];
    Widget field(String key, String label, {double width = 200}) => SizedBox(
      width: width,
      child: TextField(
        key: ValueKey('ezpay-reader-$key'),
        controller: _readerForm[key],
        decoration: InputDecoration(
          labelText: label,
          isDense: true,
          border: const OutlineInputBorder(),
        ),
      ),
    );
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        Text('Take cards in person', style: t.textTheme.titleLarge),
        Text(
          'A reader is registered to one company or branch, so what it takes is paid into that account, at ${_rates['tap']}.',
          style: t.textTheme.bodySmall,
        ),
        const SizedBox(height: 16),
        Wrap(
          spacing: 16,
          runSpacing: 16,
          children: [
            _offerCard(
              context,
              Icons.point_of_sale_outlined,
              'Stripe card reader',
              'from \$59',
              const [
                'Chip, swipe and contactless',
                'Order it in the account\'s Stripe Dashboard › Terminal',
                'Then add it here with the code on its screen',
              ],
              'Order from Stripe',
              () => launchUrl(
                Uri.parse('https://dashboard.stripe.com/terminal/shop'),
                mode: LaunchMode.externalApplication,
              ),
            ),
            _offerCard(
              context,
              Icons.contactless_outlined,
              'Tap to Pay on phones',
              'Free',
              const [
                'The technician\'s phone is the reader',
                'Coming to the EzTech app: Android first',
                'iPhone after Apple approves EzTech',
              ],
              null,
              null,
            ),
          ],
        ),
        const SizedBox(height: 20),
        Wrap(
          spacing: 12,
          runSpacing: 8,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            Text('Readers', style: t.textTheme.titleMedium),
            SizedBox(
              width: 260,
              child: TextField(
                key: const ValueKey('ezpay-readers-search'),
                decoration: const InputDecoration(
                  prefixIcon: Icon(Icons.search),
                  hintText: 'Reader or account',
                  isDense: true,
                  border: OutlineInputBorder(),
                ),
                onChanged: (v) => setState(() => _readerSearch = v),
              ),
            ),
            if (!_adding)
              FilledButton.icon(
                key: const ValueKey('ezpay-reader-add'),
                onPressed: _payee == null
                    ? null
                    : () => setState(() => _adding = true),
                icon: const Icon(Icons.add, size: 18),
                label: Text(
                  _payee == null
                      ? 'Pick an account to add a reader'
                      : 'Add a reader',
                ),
              ),
          ],
        ),
        if (_adding) ...[
          const SizedBox(height: 12),
          Card(
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Wrap(
                spacing: 12,
                runSpacing: 12,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  field('code', 'Code on the reader\'s screen', width: 240),
                  field('label', 'Name, for example Van 4'),
                  field('line1', 'Street', width: 260),
                  field('city', 'City'),
                  field('state', 'State (2 letters)', width: 140),
                  field('postal_code', 'ZIP', width: 120),
                  FilledButton(
                    key: const ValueKey('ezpay-reader-save'),
                    onPressed: _busy ? null : _registerReader,
                    child: const Text('Add'),
                  ),
                  TextButton(
                    onPressed: () => setState(() => _adding = false),
                    child: const Text('Cancel'),
                  ),
                ],
              ),
            ),
          ),
        ],
        const SizedBox(height: 12),
        Card(
          margin: EdgeInsets.zero,
          child: SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: DataTable(
              headingTextStyle: t.textTheme.labelMedium,
              columns: const [
                DataColumn(label: Text('Reader')),
                DataColumn(label: Text('Kind')),
                DataColumn(label: Text('Account')),
                DataColumn(label: Text('Last seen')),
                DataColumn(label: Text('Status')),
                DataColumn(label: Text('')),
              ],
              rows: [
                for (final r in rows)
                  DataRow(
                    cells: [
                      DataCell(Text('${r['reader']}')),
                      DataCell(Text('${r['device']}')),
                      DataCell(Text('${r['account']}')),
                      DataCell(Text('${r['last']}')),
                      DataCell(Text('${r['status']}')),
                      DataCell(
                        _confirmRemoveReader == r['id']
                            ? Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  TextButton(
                                    key: ValueKey(
                                      'ezpay-reader-remove-yes:${r['id']}',
                                    ),
                                    onPressed: _busy
                                        ? null
                                        : () => _removeReader(r),
                                    child: const Text('Yes, remove'),
                                  ),
                                  TextButton(
                                    onPressed: () => setState(
                                      () => _confirmRemoveReader = null,
                                    ),
                                    child: const Text('No'),
                                  ),
                                ],
                              )
                            : TextButton(
                                key: ValueKey('ezpay-reader-remove:${r['id']}'),
                                onPressed: () => setState(
                                  () => _confirmRemoveReader = '${r['id']}',
                                ),
                                child: const Text('Remove'),
                              ),
                      ),
                    ],
                  ),
              ],
            ),
          ),
        ),
        if (rows.isEmpty)
          Padding(
            padding: const EdgeInsets.all(16),
            child: Text(
              _readers.isEmpty ? 'No readers yet.' : 'None match.',
              style: t.textTheme.bodySmall,
            ),
          ),
      ],
    );
  }

  Widget _offerCard(
    BuildContext context,
    IconData icon,
    String title,
    String price,
    List<String> points,
    String? action,
    VoidCallback? onAction,
  ) {
    final t = Theme.of(context);
    return SizedBox(
      width: 420,
      child: Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Icon(icon, size: 32, color: t.colorScheme.primary),
                  const SizedBox(width: 12),
                  Expanded(child: Text(title, style: t.textTheme.titleMedium)),
                  Text(price, style: t.textTheme.titleLarge),
                ],
              ),
              const SizedBox(height: 10),
              for (final p in points)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 2),
                  child: Row(
                    children: [
                      Icon(Icons.check, size: 16, color: t.colorScheme.primary),
                      const SizedBox(width: 8),
                      Expanded(child: Text(p)),
                    ],
                  ),
                ),
              if (action != null) ...[
                const SizedBox(height: 12),
                OutlinedButton(onPressed: onAction, child: Text(action)),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Future<void> _registerReader() async {
    setState(() => _busy = true);
    final r = await widget.api.post('/ezpay/readers', {
      'payee': _payee,
      for (final e in _readerForm.entries) e.key: e.value.text.trim(),
    });
    if (r.ok) {
      _adding = false;
      for (final c in _readerForm.values) {
        c.clear();
      }
    }
    _done(r, 'Reader added.');
  }

  Future<void> _removeReader(Map r) async {
    setState(() {
      _busy = true;
      _confirmRemoveReader = null;
    });
    final res = await widget.api.delete('/ezpay/readers/${r['id']}', {
      'payee': '${r['payee']}',
    });
    _done(res, 'Removed.');
  }

  // ── Small pieces ──────────────────────────────────────────────

  Widget _methodIcon(String method) => Icon(switch (method) {
    'ach' => Icons.account_balance,
    'wallet' => Icons.phone_iphone,
    'bnpl' => Icons.calendar_month_outlined,
    _ => Icons.credit_card,
  }, size: 20);

  Widget _statusChip(BuildContext context, String status) {
    final t = Theme.of(context);
    final (label, color) = switch (status) {
      'succeeded' || 'paid' => ('Paid', t.colorScheme.primary),
      'pending' || 'in_transit' => ('Processing', t.colorScheme.tertiary),
      'refunded' => ('Refunded', t.colorScheme.outline),
      'needs_response' => ('Needs response', t.colorScheme.error),
      'won' => ('Won', t.colorScheme.primary),
      'lost' ||
      'failed' => (status == 'lost' ? 'Lost' : 'Failed', t.colorScheme.error),
      _ => (status, t.colorScheme.outline),
    };
    return Text(label, style: t.textTheme.labelMedium?.copyWith(color: color));
  }
}
