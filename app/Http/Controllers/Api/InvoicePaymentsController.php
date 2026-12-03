<?php

namespace App\Http\Controllers\Api;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Automations\EventEmitter;
use App\Support\Invoices\InvoiceChannels;
use App\Support\Invoices\Invoicing;
use App\Support\Payments\StripeGateway;
use App\Support\Scoping\ViewScope;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invoices paid online (Payments, Jose 2026-11-06): each company connects its
 * own Stripe account (Standard), the invoice's Pay link opens a Checkout
 * Session on that account for what is still due, and Stripe's signed webhook
 * writes the invoice_payments row through Invoicing::recordPayment, so a card
 * payment is the same row, audit and `invoice.paid` as one typed in by hand.
 *
 * Nothing but the webhook marks money paid: the Pay link and the return pages
 * are public and anybody can open them.
 */
final class InvoicePaymentsController extends Controller
{
    private const PAGES = [
        'paid' => ['Thank you', 'Your payment went through. You can close this page.'],
        'cancelled' => ['Payment not made', 'Nothing was charged. Use the same link again whenever you are ready.'],
        'nothing-due' => ['Nothing to pay', 'This invoice has nothing left to pay online.'],
        'onboarding-return' => ['Back to EzBizi', 'Stripe has what you entered. Go back to EzBizi › Settings › EzPay to see whether anything is still needed.'],
        'onboarding-refresh' => ['This setup link has expired', 'Go back to EzBizi › Settings › EzPay and press Connect again for a fresh one.'],
    ];

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly TenantContext $tenant,
        private readonly Invoicing $invoicing,
        private readonly AuditLogger $audit,
    ) {}

    // ── Signed in: Settings › Invoicing ───────────────────────

    /** GET /invoices/payments-account?company_id=[&franchise_id=] */
    public function account(Request $request): JsonResponse
    {
        [$company, $franchise] = $this->place($request, 'view');
        $account = PaymentAccount::ownedBy($company->id, $franchise?->id);

        if ($account !== null && $this->stripe->configured()) {
            try {
                $account->absorb($this->stripe->retrieveAccount($account->stripe_account_id));
                $account->save();
            } catch (RuntimeException) {
                // The stored flags are the last thing Stripe told us.
            }
        }

        return response()->json(['data' => ['configured' => $this->stripe->configured()]
            + ($account?->present() ?? ['company_id' => $company->id, 'franchise_id' => $franchise?->id, 'stripe_account_id' => null])]);
    }

    /**
     * GET /invoices/payments-accounts: every payee in the current view, for
     * Settings › Integrations' Stripe card: each company (brand), then each of
     * its branches when it has more than one (Jose, 2026-12-02: "One per
     * branch"), with its Stripe account. Flags as the webhooks last wrote
     * them; connecting goes through onboarding() below, the one path there is.
     */
    public function accounts(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('invoices.view'), Response::HTTP_FORBIDDEN, 'Your role cannot see invoices.');
        $scope = ViewScope::forUser($user);
        $accounts = PaymentAccount::query()->get()->keyBy(fn (PaymentAccount $a) => $a->company_id.'|'.$a->franchise_id);
        $branches = Franchise::query()->orderBy('name')->get()->groupBy('company_id');
        $row = fn (Company $c, ?Franchise $f) => ['company_id' => $c->id, 'franchise_id' => $f?->id,
            'name' => $f === null ? $c->name : $c->name.' · '.$f->name]
            + ($accounts->get($c->id.'|'.$f?->id)?->present() ?? ['stripe_account_id' => null]);

        $payees = [];
        foreach (Company::query()->orderBy('name')->get() as $company) {
            if (! $scope->coversCompany($company->id)) {
                continue;
            }
            $payees[] = $row($company, null);
            $own = $branches->get($company->id, collect());
            foreach ($own->count() > 1 ? $own : [] as $branch) {
                if ($scope->coversFranchise($branch->id)) {
                    $payees[] = $row($company, $branch);
                }
            }
        }

        return response()->json(['data' => [
            'configured' => $this->stripe->configured(),
            'may_connect' => $user->hasPermission('invoices.approve'),
            'payees' => $payees,
        ]]);
    }

    /** POST /invoices/payments-account/onboarding — start, or resume, Stripe's hosted setup. */
    public function onboarding(Request $request): JsonResponse
    {
        $user = $request->user();
        [$company, $franchise] = $this->place($request, 'approve');
        $account = PaymentAccount::ownedBy($company->id, $franchise?->id);
        $base = rtrim((string) config('app.url'), '/').'/api/v1/payments/pages/';

        try {
            if ($account === null) {
                $place = array_filter(['company_id' => $company->id, 'franchise_id' => $franchise?->id]);
                $account = PaymentAccount::query()->create($place + [
                    'stripe_account_id' => $this->stripe->createConnectedAccount(
                        // The business's own address (its invoicing mailbox), never the clicking user's (Bar 01a23d39).
                        ['organization_id' => $user->organization_id] + $place, app(InvoiceChannels::class)->mailbox($company)?->address,
                        trim($company->name.' '.($franchise?->name ?? ''))),
                ]);
                $this->audit->log('payment_account.created', $account, metadata: $place, actor: $user);
            }
            $url = $this->stripe->accountLink($account->stripe_account_id, $base.'onboarding-refresh', $base.'onboarding-return');
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['company_id' => $e->getMessage()]);
        }

        return response()->json(['data' => ['url' => $url] + $account->present()]);
    }

    // ── Public: the customer ──────────────────────────────────

    /**
     * The invoice's Pay link (signed). With nothing to choose it goes straight
     * to Stripe Checkout for what is due; when the business offers a tip, a
     * bank transfer or pay-over-time, or charges a card fee, EzPay's own page
     * asks first and its form posts back here (Jose, 2026-12-03).
     */
    public function pay(Request $request, string $invoice)
    {
        $found = $this->tenant->runWithoutTenant(fn () => Invoice::query()->with('payments', 'company', 'franchise')->find($invoice));
        abort_if($found === null, Response::HTTP_NOT_FOUND);
        $organization = $this->tenant->runWithoutTenant(fn () => Organization::query()->find($found->organization_id));

        return $this->tenant->run($organization, function () use ($found, $request) {
            $account = PaymentAccount::payeeFor($found->company_id, $found->franchise_id);
            $due = $found->dueCents();
            if (! in_array($found->status, ['approved', 'sent'], true) || $due <= 0 || ! $account?->charges_enabled) {
                return $this->page('nothing-due');
            }
            $offer = $this->offer($found);
            // Card and bank alone need no page: Checkout offers both. A tip, a card fee or pay-over-time do.
            $asks = $offer['tips'] !== [] || $offer['later'] || $offer['card_fee_percent'] > 0;
            if ($asks && ! $request->isMethod('post')) {
                return response()->view('payments.pay', [
                    'business' => $found->franchise?->name ? $found->company?->name.' · '.$found->franchise->name : $found->company?->name,
                    'number' => $found->number, 'due' => $due, 'offer' => $offer, 'action' => $request->fullUrl(),
                ]);
            }
            $choice = $request->validate([
                'method' => ['nullable', 'in:card,bank,later'],
                'tip' => ['nullable', 'numeric', 'min:0', 'max:100000', 'decimal:0,2'],
            ]);
            $method = $choice['method'] ?? 'card';
            if (($method === 'bank' && ! $offer['ach']) || ($method === 'later' && ! $offer['later'])) {
                $method = 'card';
            }
            $tip = $offer['tips'] !== [] ? (int) round(((float) ($choice['tip'] ?? 0)) * 100) : 0;
            // The fee is on the card payment, never the bank one, and never on a tip.
            $cardFee = $method === 'card' ? (int) round($due * $offer['card_fee_percent'] / 100) : 0;

            $base = rtrim((string) config('app.url'), '/').'/api/v1/payments/pages/';
            $fee = (int) round($due * (float) config('services.stripe.application_fee_percent') / 100);
            $meta = ['invoice_id' => $found->id, 'organization_id' => $found->organization_id, 'tip_cents' => $tip, 'card_fee_cents' => $cardFee];
            $currency = strtolower((string) ($found->currency ?: 'usd'));
            $line = fn (string $name, int $cents) => ['quantity' => 1, 'price_data' => ['currency' => $currency, 'unit_amount' => $cents, 'product_data' => ['name' => $name]]];
            $email = array_values((array) $found->bill_to_emails)[0] ?? null;
            // The customer's Stripe customer on this account: Checkout shows their saved cards and offers to save one.
            $customer = null;
            if ($found->bill_to_type === 'customer' && $found->bill_to_id && in_array($method, ['card', 'later'], true)) {
                try {
                    $customer = $this->stripe->customerFor($account->stripe_account_id, (string) $found->bill_to_id, $found->bill_to_name, $email);
                } catch (RuntimeException $e) {
                    report($e);
                }
            }
            try {
                $session = $this->stripe->createCheckoutSession($account->stripe_account_id, [
                    'mode' => 'payment',
                    // API 2026-09-30.endive refuses `payment_method_types`, and
                    // Managed Payments (Stripe as seller, needs tax codes) is on
                    // by default; both measured in the sandbox 2026-12-01.
                    'allowed_payment_method_types' => match ($method) {
                        'bank' => ['us_bank_account'],
                        'later' => ['affirm', 'klarna'],
                        // Asked on EzPay's page: the card it chose. Not asked: card, and bank when offered.
                        default => $asks ? ['card'] : array_values(array_filter(['card', $offer['ach'] ? 'us_bank_account' : null])),
                    },
                    'managed_payments' => ['enabled' => false],
                    'line_items' => array_values(array_filter([
                        $line('Invoice '.$found->number, $due),
                        $tip > 0 ? $line('Tip', $tip) : null,
                        $cardFee > 0 ? $line('Card fee ('.rtrim(rtrim(number_format($offer['card_fee_percent'], 2), '0'), '.').'%)', $cardFee) : null,
                    ])),
                    'payment_intent_data' => array_filter([
                        'application_fee_amount' => $fee ?: null,
                        'metadata' => $meta,
                        'receipt_email' => $offer['receipts'] && $email ? $email : null,
                        'statement_descriptor_suffix' => $method === 'card' && $offer['suffix'] !== '' ? $offer['suffix'] : null,
                    ]),
                    // Stripe reads a null as a value: only sent when there is a customer.
                    ...($customer ? ['customer' => $customer, 'saved_payment_method_options' => ['payment_method_save' => 'enabled']] : []),
                    'metadata' => $meta,
                    // The customer pays "with EzPay"; Stripe's terms want it named too (Jose, 2026-12-03).
                    'custom_text' => ['submit' => ['message' => 'Pay with EzPay · powered by Stripe']],
                    'success_url' => $base.'paid?invoice='.$found->id,
                    'cancel_url' => $base.'cancelled',
                ], 'invoice:'.$found->id.':'.$due.':'.$method.':'.$tip.':'.now()->format('Y-m-d'));
            } catch (RuntimeException $e) {
                report($e);

                return $this->page('cancelled');
            }

            return redirect()->away($session['url']);
        });
    }

    /**
     * What this invoice's business offers on the Pay link: its EzPay settings
     * at the branch, else the company, else the organization.
     *
     * @return array{tips: list<int>, ach: bool, later: bool, card_fee_percent: float, suffix: string, receipts: bool}
     */
    private function offer(Invoice $invoice): array
    {
        $settings = app(SettingsResolver::class);
        $scope = $invoice->franchise ?? $invoice->company;
        $get = fn (string $key) => $settings->get($key, $scope);
        $tips = $get('ezpay.tips') ? array_values(array_filter(array_map('intval', explode(',', (string) $get('ezpay.tip_choices'))),
            fn (int $p) => $p > 0 && $p <= 50)) : [];

        return [
            'tips' => $tips,
            'ach' => (bool) $get('ezpay.ach'),
            'later' => (bool) $get('ezpay.pay_over_time'),
            // The law forbids a card fee where the branch is (CT, MA, PR).
            'card_fee_percent' => self::feeBanned($invoice) ? 0.0 : min(3.0, max(0.0, (float) $get('ezpay.card_fee_percent'))),
            'suffix' => mb_substr(trim(preg_replace('/[^A-Za-z0-9 .\-]/', '', (string) $get('ezpay.statement_suffix'))), 0, 10),
            'receipts' => (bool) $get('ezpay.receipts'),
        ];
    }

    /** Connecticut, Massachusetts and Puerto Rico forbid a card fee: read from the branch's (or company's) name and address. */
    public static function feeBanned(Invoice $invoice): bool
    {
        $where = implode(' ', array_filter([$invoice->franchise?->name, $invoice->franchise?->address, $invoice->company?->name]));

        return (bool) preg_match('/\b(Connecticut|Massachusetts|Puerto Rico)\b|\b(CT|MA|PR),?\s+\d{5}\b/i', $where);
    }

    /** Where Stripe sends a browser back to. It marks nothing. */
    public function pages(string $page)
    {
        abort_unless(isset(self::PAGES[$page]), Response::HTTP_NOT_FOUND);

        return $this->page($page);
    }

    // ── Public: Stripe ────────────────────────────────────────

    /**
     * The signature is the authentication. Idempotent in the database: the
     * (provider, provider_reference) pair is unique, so a redelivery finds its
     * row and answers 200 (anything else makes Stripe retry for three days).
     */
    public function webhook(Request $request)
    {
        try {
            $event = $this->stripe->constructEvent($request->getContent(), (string) $request->header('Stripe-Signature', ''));
        } catch (RuntimeException) {
            return response('', 400);
        }
        $object = $event['data']['object'] ?? [];
        $accountId = (string) ($event['account'] ?? '');

        match ($event['type'] ?? '') {
            'account.updated' => $this->accountUpdated($object),
            'v2.core.account[requirements].updated',
            'v2.core.account[configuration.merchant].capability_status_updated' => $this->accountChanged((string) ($event['related_object']['id'] ?? '')),
            // ACH completes the session unpaid and is paid when it settles.
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => ($object['payment_status'] ?? null) === 'paid'
                ? $this->sessionPaid($accountId, $object) : null,
            'charge.refunded' => $this->chargeRefunded($accountId, $object),
            'charge.dispute.created' => $this->disputeOpened($accountId, $object),
            // EzTech's Tap to Pay and readers (TerminalPaymentsController); Checkout's own are recorded above.
            'payment_intent.succeeded' => isset($object['metadata']['job_id']) ? $this->recordIntent($accountId, $object) : null,
            default => null,
        };

        return response('', 200);
    }

    /**
     * A customer disputed a charge: `invoice.disputed` on the invoice it paid,
     * so an automation can tell the office (Settings › EzPay › Disputes).
     */
    private function disputeOpened(string $accountId, array $dispute): void
    {
        $intent = (string) ($dispute['payment_intent'] ?? '');
        $paid = $intent === '' ? null : $this->tenant->runWithoutTenant(fn () => InvoicePayment::query()->with('invoice')
            ->where('provider', 'stripe')->where('kind', 'charge')->where('provider_reference', $intent)->first());
        if ($paid?->invoice === null) {
            return;
        }
        $this->inTenantOf($paid->invoice->organization_id, function () use ($paid, $accountId, $dispute) {
            // Only the account that took the payment speaks for it.
            if (PaymentAccount::payeeFor($paid->invoice->company_id, $paid->invoice->franchise_id)?->stripe_account_id !== $accountId) {
                return;
            }
            app(EventEmitter::class)->emit('invoice.disputed', $paid->invoice, [
                'number' => $paid->invoice->number,
                'amount' => round(((int) ($dispute['amount'] ?? 0)) / 100, 2),
                'reason' => str_replace('_', ' ', (string) ($dispute['reason'] ?? '')),
                'respond_by' => isset($dispute['evidence_details']['due_by']) ? date('Y-m-d', (int) $dispute['evidence_details']['due_by']) : null,
            ]);
        });
    }

    /** A v2 thin event names the account but carries no data: read its flags from Stripe. */
    private function accountChanged(string $accountId): void
    {
        $known = $accountId !== '' && $this->tenant->runWithoutTenant(fn () => PaymentAccount::query()->where('stripe_account_id', $accountId)->exists());
        if ($known) {
            $this->accountUpdated(['id' => $accountId] + $this->stripe->retrieveAccount($accountId));
        }
    }

    private function accountUpdated(array $account): void
    {
        $row = $this->tenant->runWithoutTenant(fn () => PaymentAccount::query()->where('stripe_account_id', (string) ($account['id'] ?? ''))->first());
        if ($row !== null) {
            $this->inTenantOf($row->organization_id, function () use ($row, $account) {
                $row->absorb($account);
                $row->save();
            });
        }
    }

    private function sessionPaid(string $accountId, array $session): void
    {
        $intent = (string) ($session['payment_intent'] ?? '');
        $invoice = $this->invoiceOn($accountId, (string) ($session['metadata']['invoice_id'] ?? ''));
        if ($invoice === null || $intent === '') {
            return;
        }

        $this->inTenantOf($invoice->organization_id, function () use ($invoice, $accountId, $intent, $session) {
            $details = $this->stripe->paymentDetails($accountId, $intent);
            $tip = (int) ($session['metadata']['tip_cents'] ?? 0);
            $cardFee = (int) ($session['metadata']['card_fee_cents'] ?? 0);
            // The law allows the card fee on credit cards only: a debit or prepaid card gets it back.
            $giveBack = $cardFee > 0 && in_array($details['funding'] ?? null, ['debit', 'prepaid'], true) ? $cardFee : 0;
            $this->once($invoice, $intent, [
                'kind' => 'charge', 'amount_cents' => max(0, (int) ($session['amount_total'] ?? 0) - $tip - $cardFee), 'tip_cents' => $tip,
                'method' => $details['method'], 'fee_cents' => $details['fee_cents'],
                'card_fee_cents' => $cardFee, 'card_fee_refunded_cents' => $giveBack,
            ]);
            if ($giveBack > 0) {
                // Recorded before it is sent, so the charge.refunded it causes is not read as the customer's refund.
                try {
                    $this->stripe->refund($accountId, $intent, $giveBack, 'card-fee-back:'.$intent);
                    $this->audit->log('ezpay.card_fee_returned', $invoice, metadata: ['cents' => $giveBack, 'funding' => $details['funding']]);
                } catch (RuntimeException $e) {
                    report($e);
                }
            }
        });
    }

    /**
     * A succeeded in-person PaymentIntent on its invoice, once per intent:
     * the same row, audit and invoice.paid as a Checkout payment.
     */
    public function recordIntent(string $accountId, array $intent): void
    {
        $id = (string) ($intent['id'] ?? '');
        $invoice = $this->invoiceOn($accountId, (string) ($intent['metadata']['invoice_id'] ?? ''));
        if ($invoice === null || $id === '') {
            return;
        }
        $this->inTenantOf($invoice->organization_id, function () use ($invoice, $accountId, $id, $intent) {
            $details = $this->stripe->paymentDetails($accountId, $id);
            $this->once($invoice, $id, array_filter([
                'kind' => 'charge', 'amount_cents' => (int) ($intent['amount_received'] ?? 0), 'method' => 'card',
                'fee_cents' => $details['fee_cents'], 'collected_by_user_id' => $intent['metadata']['user_id'] ?? null,
            ], fn ($v) => $v !== null));
        });
    }

    /** A refund made in the Stripe Dashboard. */
    private function chargeRefunded(string $accountId, array $charge): void
    {
        $intent = (string) ($charge['payment_intent'] ?? '');
        $paid = $intent === '' ? null : $this->tenant->runWithoutTenant(fn () => InvoicePayment::query()
            ->where('provider', 'stripe')->where('kind', 'charge')->where('provider_reference', $intent)->first());
        $invoice = $paid ? $this->invoiceOn($accountId, $paid->invoice_id) : null;
        if ($invoice !== null) {
            $this->inTenantOf($invoice->organization_id, fn () => $this->recordRefunds($invoice, $paid, $charge, null));
        }
    }

    /**
     * A refund made from the invoice (InvoicesController::refund checks the
     * role and the view): sent to Stripe, then recorded exactly as the
     * charge.refunded that follows would record it, so that event finds
     * nothing left to do.
     */
    public function refundOnline(Invoice $invoice, InvoicePayment $paid, int $cents, User $user): void
    {
        // ponytail: the payee today; a charge taken before its branch connected
        // its own account is refunded from the Stripe Dashboard instead.
        $account = PaymentAccount::payeeFor($invoice->company_id, $invoice->franchise_id);
        if ($paid->provider !== 'stripe' || $paid->kind !== 'charge' || $account === null) {
            throw ValidationException::withMessages(['payment' => 'Only a payment taken online is refunded through Stripe. Record any other refund with Record payment › Refund.']);
        }
        $left = self::refundableCents($paid, $invoice->payments);
        if ($cents > $left) {
            throw ValidationException::withMessages(['amount' => 'At most $'.number_format($left / 100, 2).' of this payment is left to refund.']);
        }
        try {
            $charge = $this->stripe->refund($account->stripe_account_id, (string) $paid->provider_reference, $cents,
                'refund:'.$paid->id.':'.($paid->amount_cents - $left).':'.$cents);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }
        $this->recordRefunds($invoice, $paid, $charge, $user);
    }

    /** What is still refundable on a Stripe charge, given the invoice's payments. */
    public static function refundableCents(InvoicePayment $paid, iterable $payments): int
    {
        if ($paid->provider !== 'stripe' || $paid->kind !== 'charge') {
            return 0;
        }
        $refunded = collect($payments)->filter(fn (InvoicePayment $p) => $p->provider === 'stripe' && $p->kind === 'refund'
            && $p->reference === $paid->provider_reference)->sum('amount_cents');

        return max(0, $paid->amount_cents - (int) $refunded);
    }

    /** Stripe reports the charge's running total refunded; record the part not yet recorded. */
    private function recordRefunds(Invoice $invoice, InvoicePayment $paid, array $charge, ?User $user): void
    {
        // A card fee given back to a debit card is not the customer's refund of the invoice.
        $total = (int) ($charge['amount_refunded'] ?? 0) - (int) $paid->card_fee_refunded_cents;
        $recorded = (int) InvoicePayment::query()->where('provider', 'stripe')->where('kind', 'refund')
            ->where('reference', $paid->provider_reference)->sum('amount_cents');
        if ($total > $recorded) {
            $this->once($invoice, $charge['id'].':'.$total, [
                'kind' => 'refund', 'amount_cents' => $total - $recorded, 'method' => $paid->method, 'reference' => $paid->provider_reference,
            ], $user);
        }
    }

    /**
     * The invoice named by Stripe, if the account that sent the event is its
     * company's or one of that company's branches': a payee that changed
     * after the charge still matches, another tenant's account never does.
     */
    private function invoiceOn(string $accountId, string $invoiceId): ?Invoice
    {
        return $this->tenant->runWithoutTenant(function () use ($accountId, $invoiceId) {
            $invoice = $invoiceId === '' ? null : Invoice::query()->find($invoiceId);

            return $invoice !== null && PaymentAccount::query()->where('company_id', $invoice->company_id)
                ->where('stripe_account_id', $accountId)->exists() ? $invoice : null;
        });
    }

    /** One invoice_payments row per Stripe reference, under the invoice's lock. */
    private function once(Invoice $invoice, string $reference, array $row, ?User $user = null): void
    {
        try {
            DB::transaction(function () use ($invoice, $reference, $row, $user) {
                $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->first();
                if (InvoicePayment::query()->where('provider', 'stripe')->where('provider_reference', $reference)->exists()) {
                    return;
                }
                if (! in_array($locked->status, ['approved', 'sent', 'paid'], true)) {
                    // Money arrived for a voided invoice: keep the trail, Stripe has the money.
                    $this->audit->log('invoice.payment_unrecorded', $locked, metadata: ['provider_reference' => $reference, 'amount_cents' => $row['amount_cents'], 'status' => $locked->status]);

                    return;
                }
                $this->invoicing->recordPayment($user, $locked, $row + [
                    'paid_on' => today()->toDateString(), 'provider' => 'stripe', 'provider_reference' => $reference,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent redelivery won the race; its row stands.
        }
    }

    private function company(Request $request, string $action): Company
    {
        $user = $request->user();
        abort_unless($user->hasPermission("invoices.{$action}"), Response::HTTP_FORBIDDEN, $action === 'view'
            ? 'Your role cannot see invoices.' : 'Your role cannot connect payments for this company.');
        $id = (string) $request->validate(['company_id' => ['required', 'uuid']])['company_id'];
        abort_unless(ViewScope::forUser($user)->coversCompany($id), Response::HTTP_NOT_FOUND);

        return Company::query()->findOrFail($id);
    }

    /** @return array{0: Company, 1: ?Franchise} the company, and the branch when one is named */
    private function place(Request $request, string $action): array
    {
        $company = $this->company($request, $action);
        $franchiseId = $request->validate(['franchise_id' => ['nullable', 'uuid']])['franchise_id'] ?? null;
        if ($franchiseId === null) {
            return [$company, null];
        }
        $franchise = Franchise::query()->where('company_id', $company->id)->find($franchiseId);
        abort_unless($franchise !== null && ViewScope::forUser($request->user())->coversFranchise($franchise->id), Response::HTTP_NOT_FOUND);

        return [$company, $franchise];
    }

    private function inTenantOf(?string $organizationId, callable $fn): void
    {
        $organization = $organizationId ? $this->tenant->runWithoutTenant(fn () => Organization::query()->find($organizationId)) : null;
        if ($organization !== null) {
            $this->tenant->run($organization, $fn);
        }
    }

    private function page(string $page)
    {
        [$title, $message] = self::PAGES[$page];

        return response()->view('payments.page', compact('title', 'message') + ['business' => null, 'amount' => null,
            'ezpay' => ! str_starts_with($page, 'onboarding')])
            ->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }
}
