<?php

namespace App\Http\Controllers\Api;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\InvoicePayment;
use App\Models\PaymentAccount;
use App\Support\Audit\AuditLogger;
use App\Support\Payments\StripeGateway;
use App\Support\Scoping\ViewScope;
use App\Support\Time\ViewTimezone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settings › EzPay (Jose, 2026-12-03): each company's or branch's money, read
 * live from its own Stripe account, laid out like Workiz Pay.
 *
 * Nothing here is mirrored: Stripe is the ledger for balances, payouts and
 * fees, and an EzBizi copy would only be a second answer that can disagree.
 * The invoice a charge paid comes from invoice_payments (provider_reference
 * is the PaymentIntent).
 */
final class EzPayController extends Controller
{
    public function __construct(private StripeGateway $stripe) {}

    /** GET /ezpay/summary — the Overview tiles, summed over the accounts in view. */
    public function summary(Request $request): JsonResponse
    {
        $tz = ViewTimezone::forUser($request->user());
        $weekStart = Carbon::now($tz)->startOfWeek(Carbon::SUNDAY);
        $monthStart = Carbon::now($tz)->startOfMonth();
        $out = ['available' => 0, 'pending' => 0, 'instant_available' => 0, 'next_payout' => 0, 'next_payout_on' => null, 'bank' => null,
            'week' => 0, 'week_count' => 0, 'month' => 0, 'month_count' => 0, 'refunds_month' => 0, 'disputes_open' => 0];
        $next = null;
        $failed = [];

        foreach ($this->live($request) as [$account, $name]) {
            try {
                $balance = $this->stripe->balance($account->stripe_account_id);
                foreach ($balance as $key => $cents) {
                    $out[$key] += $cents;
                }
                foreach ($this->stripe->payouts($account->stripe_account_id, 10) as $p) {
                    $out['bank'] ??= $p['destination'];
                    if (in_array($p['status'], ['pending', 'in_transit'], true) && ($next === null || $p['arrival_date'] < $next['arrival_date'])) {
                        $next = $p;
                    }
                }
                foreach ($this->stripe->balanceTransactions($account->stripe_account_id, min($weekStart, $monthStart)->getTimestamp()) as $t) {
                    $charge = in_array($t['type'], ['charge', 'payment'], true);
                    $inMonth = $t['created'] >= $monthStart->getTimestamp();
                    if ($charge && $inMonth) {
                        $out['month'] += $t['amount'];
                        $out['month_count']++;
                    }
                    if ($charge && $t['created'] >= $weekStart->getTimestamp()) {
                        $out['week'] += $t['amount'];
                        $out['week_count']++;
                    }
                    $out['refunds_month'] += (int) (str_contains($t['type'], 'refund') && $inMonth);
                }
                $out['disputes_open'] += count(array_filter($this->stripe->disputes($account->stripe_account_id, 20),
                    fn ($d) => in_array($d['status'], ['needs_response', 'warning_needs_response'], true)));
            } catch (RuntimeException) {
                $failed[] = $name;
            }
        }

        if ($next !== null) {
            $out['next_payout'] = $next['amount'];
            $out['next_payout_on'] = Carbon::createFromTimestamp($next['arrival_date'], $tz)->format('D, M j');
        }
        $out['as_of'] = $failed === [] ? null : 'Stripe did not answer for '.implode(', ', $failed).'; their figures are missing.';
        // Expense cards and readers come with their own builds.
        $out += ['expenses_month' => null, 'cards' => [], 'readers' => [], 'instant_limit' => null];

        return response()->json(['data' => $out]);
    }

    /** GET /ezpay/transactions?from=Y-m-d — payments and refunds, newest first. */
    public function transactions(Request $request): JsonResponse
    {
        $tz = ViewTimezone::forUser($request->user());
        $from = $request->validate(['from' => ['nullable', 'date_format:Y-m-d']])['from'] ?? null;
        $since = ($from ? Carbon::parse($from, $tz) : Carbon::now($tz)->startOfMonth())->getTimestamp();

        $rows = [];
        foreach ($this->live($request) as [$account, $name]) {
            try {
                foreach ($this->stripe->balanceTransactions($account->stripe_account_id, $since) as $t) {
                    $rows[] = $t + ['account' => $name];
                }
            } catch (RuntimeException) {
                continue;
            }
        }

        // Which invoice each charge paid, and the payment row a refund goes through.
        $paid = $this->paidBy(array_column($rows, 'payment_intent'));

        usort($rows, fn ($a, $b) => $b['created'] <=> $a['created']);

        return response()->json(['data' => array_map(function (array $t) use ($paid, $tz) {
            $payment = $t['payment_intent'] ? $paid->get($t['payment_intent']) : null;
            $refund = str_contains($t['type'], 'refund');

            return [
                'id' => $t['id'],
                'type' => $refund ? 'Refund' : ($t['type'] === 'adjustment' ? 'Dispute' : 'Payment'),
                'date' => Carbon::createFromTimestamp($t['created'], $tz)->format('M j, g:i A'),
                'customer' => $payment?->invoice?->bill_to_name ?? $t['name'] ?? '—',
                'invoice' => $payment?->invoice?->number ?? '—',
                'invoice_id' => $payment?->invoice_id,
                'payment_id' => $payment?->id,
                'account' => $t['account'],
                'method' => $t['method'],
                'method_label' => $t['method_label'],
                'amount' => $t['amount'],
                'fee' => $t['fee'],
                'net' => $t['net'],
                'status' => $refund || $t['refunded'] ? 'refunded' : ($t['charge_status'] ?? 'succeeded'),
                'payout' => $t['status'] === 'available' ? 'Paid out' : Carbon::createFromTimestamp($t['available_on'], $tz)->format('M j'),
            ];
        }, $rows)]);
    }

    /** GET /ezpay/payouts — every account's latest payouts, newest first. */
    public function payouts(Request $request): JsonResponse
    {
        $tz = ViewTimezone::forUser($request->user());
        $rows = [];
        foreach ($this->live($request) as [$account, $name]) {
            try {
                foreach ($this->stripe->payouts($account->stripe_account_id) as $p) {
                    $rows[] = $p + ['account' => $name];
                }
            } catch (RuntimeException) {
                continue;
            }
        }
        usort($rows, fn ($a, $b) => $b['arrival_date'] <=> $a['arrival_date']);

        return response()->json(['data' => array_map(fn (array $p) => [
            'id' => $p['id'],
            'arrives' => Carbon::createFromTimestamp($p['arrival_date'], $tz)->format('M j').($p['status'] === 'paid' ? '' : ' (expected)'),
            'account' => $p['account'],
            'type' => $p['method'] === 'instant' ? 'Instant' : 'Standard',
            'amount' => $p['amount'],
            'status' => $p['status'],
            'bank' => $p['destination'] ?? '—',
        ], $rows)]);
    }

    /**
     * POST /ezpay/payouts/instant — pay one account's instant-available
     * balance out now (Stripe Instant Payouts). Moving money is approving.
     */
    public function instant(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('invoices.approve'), Response::HTTP_FORBIDDEN, 'Your role cannot pay money out.');
        $request->validate(['payee' => ['required', 'uuid'], 'amount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2']]);
        $account = $this->live($request)->first()[0] ?? null;
        abort_if($account === null, Response::HTTP_NOT_FOUND);
        try {
            $available = $this->stripe->balance($account->stripe_account_id)['instant_available'];
            $cents = $request->filled('amount') ? (int) round((float) $request->input('amount') * 100) : $available;
            if ($cents <= 0 || $cents > $available) {
                throw ValidationException::withMessages(['amount' => 'At most $'.number_format($available / 100, 2).' can be paid out instantly now.']);
            }
            $payout = $this->stripe->instantPayout($account->stripe_account_id, $cents, 'instant:'.$account->id.':'.$cents.':'.now()->format('Y-m-d-H-i'));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }
        app(AuditLogger::class)->log('ezpay.instant_payout', $account, metadata: ['payout' => $payout['id'], 'cents' => $cents], actor: $request->user());

        return response()->json(['data' => $payout]);
    }

    // ── Readers (Stripe Terminal) ─────────────────────────────

    /** GET /ezpay/readers — every account's card readers. */
    public function readers(Request $request): JsonResponse
    {
        $tz = ViewTimezone::forUser($request->user());

        return response()->json(['data' => $this->eachLive($request, fn (PaymentAccount $a, string $name) => array_map(fn (array $r) => [
            'id' => $r['id'], 'serial' => $r['serial'] ?? '', 'payee' => $a->franchise_id ?? $a->company_id, 'account' => $name, 'reader' => $r['label'],
            'device' => str_replace('_', ' ', $r['device']), 'status' => $r['status'] === 'online' ? 'Online' : 'Offline',
            'last' => $r['last_seen'] ? Carbon::createFromTimestamp($r['last_seen'], $tz)->format('M j, g:i A') : '—',
        ], $this->stripe->readers($a->stripe_account_id)))]);
    }

    /** POST /ezpay/readers — register a reader by the code on its screen, at the account's address. */
    public function registerReader(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('invoices.approve'), Response::HTTP_FORBIDDEN, 'Your role cannot add card readers.');
        $input = $request->validate([
            'payee' => ['required', 'uuid'], 'code' => ['required', 'string', 'max:60'], 'label' => ['required', 'string', 'max:60'],
            'line1' => ['required', 'string', 'max:120'], 'city' => ['required', 'string', 'max:60'],
            'state' => ['required', 'string', 'size:2'], 'postal_code' => ['required', 'string', 'max:10'],
        ]);
        [$account, $name] = $this->live($request)->first() ?? [null, null];
        abort_if($account === null, Response::HTTP_NOT_FOUND);
        try {
            $reader = $this->stripe->registerReader($account->stripe_account_id, $input['code'], $input['label'], $name,
                ['line1' => $input['line1'], 'city' => $input['city'], 'state' => strtoupper($input['state']), 'postal_code' => $input['postal_code']]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }
        app(AuditLogger::class)->log('ezpay.reader_added', $account, metadata: ['reader' => $reader['id'], 'label' => $input['label']], actor: $request->user());

        return response()->json(['data' => $reader], Response::HTTP_CREATED);
    }

    /** DELETE /ezpay/readers/{reader}?payee= — take a reader off the account. */
    public function removeReader(Request $request, string $reader): JsonResponse
    {
        abort_unless($request->user()->hasPermission('invoices.approve'), Response::HTTP_FORBIDDEN, 'Your role cannot remove card readers.');
        $request->validate(['payee' => ['required', 'uuid']]);
        $account = $this->live($request)->first()[0] ?? null;
        abort_if($account === null || ! collect($this->stripe->readers($account->stripe_account_id))->contains('id', $reader), Response::HTTP_NOT_FOUND);
        $this->stripe->deleteReader($account->stripe_account_id, $reader);
        app(AuditLogger::class)->log('ezpay.reader_removed', $account, metadata: ['reader' => $reader], actor: $request->user());

        return response()->json(['data' => ['removed' => true]]);
    }

    // ── Cards: customers' saved cards ─────────────────────────

    /** GET /ezpay/cards — cards customers saved when paying, per account. */
    public function cards(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->eachLive($request, fn (PaymentAccount $a, string $name) => array_map(fn (array $c) => $c + [
            'payee' => $a->franchise_id ?? $a->company_id, 'account' => $name,
        ], $this->stripe->savedCards($a->stripe_account_id)))]);
    }

    /** DELETE /ezpay/cards/{card}?payee= — forget a saved card (the customer asked). */
    public function removeCard(Request $request, string $card): JsonResponse
    {
        abort_unless($request->user()->hasPermission('invoices.edit'), Response::HTTP_FORBIDDEN, 'Your role cannot remove saved cards.');
        $request->validate(['payee' => ['required', 'uuid']]);
        $account = $this->live($request)->first()[0] ?? null;
        abort_if($account === null || ! collect($this->stripe->savedCards($account->stripe_account_id))->contains('id', $card), Response::HTTP_NOT_FOUND);
        $this->stripe->removeCard($account->stripe_account_id, $card);
        app(AuditLogger::class)->log('ezpay.card_removed', $account, metadata: ['card' => $card], actor: $request->user());

        return response()->json(['data' => ['removed' => true]]);
    }

    /** One Stripe read per live account, flattened; an account Stripe does not answer for is skipped. */
    private function eachLive(Request $request, callable $read): array
    {
        $rows = [];
        foreach ($this->live($request) as [$account, $name]) {
            try {
                array_push($rows, ...$read($account, $name));
            } catch (RuntimeException) {
                continue;
            }
        }

        return $rows;
    }

    /** GET /ezpay/disputes — every account's disputes, newest first, with the invoice each is about. */
    public function disputes(Request $request): JsonResponse
    {
        $tz = ViewTimezone::forUser($request->user());
        $rows = [];
        foreach ($this->live($request) as [$account, $name]) {
            try {
                foreach ($this->stripe->disputes($account->stripe_account_id) as $d) {
                    $rows[] = $d + ['account' => $name, 'payee' => $account->franchise_id ?? $account->company_id];
                }
            } catch (RuntimeException) {
                continue;
            }
        }
        $paid = $this->paidBy(array_column($rows, 'payment_intent'));
        usort($rows, fn ($a, $b) => $b['created'] <=> $a['created']);

        return response()->json(['data' => array_map(function (array $d) use ($paid, $tz) {
            $payment = $d['payment_intent'] ? $paid->get($d['payment_intent']) : null;

            return [
                'id' => $d['id'],
                'payee' => $d['payee'],
                'account' => $d['account'],
                'opened' => Carbon::createFromTimestamp($d['created'], $tz)->format('M j'),
                'customer' => $payment?->invoice?->bill_to_name ?? '—',
                'job' => $payment?->invoice?->number ?? '—',
                'reason' => ucfirst(str_replace('_', ' ', $d['reason'])),
                'amount' => $d['amount'],
                // Stripe's warning_* are inquiries before a chargeback; they want an answer too.
                'status' => match ($d['status']) {
                    'needs_response', 'warning_needs_response' => 'needs_response',
                    'under_review', 'warning_under_review' => 'under_review',
                    'won', 'warning_closed' => 'won',
                    default => $d['status'],
                },
                'respond_by' => $d['due_by'] ? Carbon::createFromTimestamp($d['due_by'], $tz)->format('M j') : null,
            ];
        }, $rows)]);
    }

    /**
     * POST /ezpay/disputes/{dispute}/respond — send Stripe the invoice's
     * evidence, with a note and one file from the office, and submit it.
     */
    public function respond(Request $request, string $dispute): JsonResponse
    {
        $input = $request->validate([
            'payee' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:5000'],
            'file' => ['nullable', 'file', 'max:4096', 'mimes:pdf,jpg,jpeg,png'],
        ]);
        [$account, $found] = $this->dispute($request, $dispute);
        $invoice = $found['payment_intent'] ? $this->paidBy([$found['payment_intent']])->first()?->invoice : null;
        $id = $account->stripe_account_id;

        try {
            $evidence = array_filter([
                'customer_name' => $invoice?->bill_to_name,
                'customer_email_address' => $invoice ? (array_values((array) $invoice->bill_to_emails)[0] ?? null) : null,
                'product_description' => $invoice ? trim('Invoice '.$invoice->number.'. '.($invoice->summary ?? '')) : null,
                'service_date' => $invoice?->issued_on?->format('Y-m-d'),
                // The invoice itself, as the receipt.
                'receipt' => $invoice?->pdf_path ? $this->stripe->uploadEvidence($id, $invoice->number.'.pdf',
                    (string) Storage::disk($invoice->pdf_disk)->get($invoice->pdf_path)) : null,
                'uncategorized_file' => isset($input['file'])
                    ? $this->stripe->uploadEvidence($id, $input['file']->getClientOriginalName(), (string) $input['file']->get()) : null,
                'uncategorized_text' => $input['note'] ?? null,
            ]);
            $this->stripe->submitEvidence($id, $dispute, $evidence);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['dispute' => $e->getMessage()]);
        }
        app(AuditLogger::class)->log('ezpay.dispute.responded', $account, metadata: ['dispute' => $dispute, 'sent' => array_keys($evidence)], actor: $request->user());

        return response()->json(['data' => ['sent' => array_keys($evidence)]]);
    }

    /** POST /ezpay/disputes/{dispute}/accept — the customer keeps the money. */
    public function accept(Request $request, string $dispute): JsonResponse
    {
        $request->validate(['payee' => ['required', 'uuid']]);
        [$account] = $this->dispute($request, $dispute);
        try {
            $this->stripe->closeDispute($account->stripe_account_id, $dispute);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['dispute' => $e->getMessage()]);
        }
        app(AuditLogger::class)->log('ezpay.dispute.accepted', $account, metadata: ['dispute' => $dispute], actor: $request->user());

        return response()->json(['data' => ['accepted' => true]]);
    }

    /**
     * The account (in view) a dispute is on, and the dispute as Stripe has it;
     * 404 when the dispute is not that account's. Answering is editing invoices.
     *
     * @return array{0: PaymentAccount, 1: array}
     */
    private function dispute(Request $request, string $dispute): array
    {
        abort_unless($request->user()->hasPermission('invoices.edit'), Response::HTTP_FORBIDDEN, 'Your role cannot answer disputes.');
        $account = $this->live($request)->first()[0] ?? null;
        abort_if($account === null, Response::HTTP_NOT_FOUND);
        $found = collect($this->stripe->disputes($account->stripe_account_id, 100))->firstWhere('id', $dispute);
        abort_if($found === null, Response::HTTP_NOT_FOUND);

        return [$account, $found];
    }

    /** Stripe charges by PaymentIntent id, with the invoice each paid. */
    private function paidBy(array $intents): Collection
    {
        return InvoicePayment::query()->with('invoice')->where('provider', 'stripe')->where('kind', 'charge')
            ->whereIn('provider_reference', array_values(array_filter($intents)))->get()->keyBy('provider_reference');
    }

    /**
     * The Stripe accounts in this person's view that can take payments, with
     * their names, narrowed to `?payee=` (a branch's or company's id).
     *
     * @return Collection<int, array{0: PaymentAccount, 1: string}>
     */
    private function live(Request $request): Collection
    {
        $user = $request->user();
        abort_unless($user->hasPermission('invoices.view'), Response::HTTP_FORBIDDEN, 'Your role cannot see payments.');
        if (! $this->stripe->configured()) {
            return collect();
        }
        $scope = ViewScope::forUser($user);
        $payee = $request->input('payee');
        $companies = Company::query()->pluck('name', 'id');
        $branches = Franchise::query()->pluck('name', 'id');

        return PaymentAccount::query()->whereNotNull('stripe_account_id')->where('charges_enabled', true)->get()
            ->filter(fn (PaymentAccount $a) => $a->franchise_id !== null ? $scope->coversFranchise($a->franchise_id) : $scope->coversCompany($a->company_id))
            ->filter(fn (PaymentAccount $a) => $payee === null || $payee === ($a->franchise_id ?? $a->company_id))
            ->map(fn (PaymentAccount $a) => [$a, $a->franchise_id !== null ? (string) $branches->get($a->franchise_id) : (string) $companies->get($a->company_id)])
            ->values();
    }
}
