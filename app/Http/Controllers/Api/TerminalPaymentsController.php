<?php

namespace App\Http\Controllers\Api;

use App\Models\Invoice;
use App\Models\Job;
use App\Models\PaymentAccount;
use App\Support\Payments\StripeGateway;
use App\Support\Settings\SettingsResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * EzTech › Take payment (Field, approved by the desk 2026-12-04): Tap to Pay
 * and the Stripe M2 on a technician's phone, money into the payee of the
 * job's branch, recorded on the job's invoice through EzPay's own path.
 *
 * Who may: the person can change the job (JobPolicy::update) and handle job
 * money (`jobs.financials`, "See and change job money").
 */
final class TerminalPaymentsController extends Controller
{
    public function __construct(private StripeGateway $stripe) {}

    /** POST /ezpay/terminal/connection-token {job_id} — the SDK asks again on every refresh. */
    public function connectionToken(Request $request): JsonResponse
    {
        $job = Job::query()->with('franchise')->findOrFail($request->validate(['job_id' => ['required', 'uuid']])['job_id']);
        $account = $this->payee($request, $job);
        $location = $this->location($account, $job);
        try {
            $secret = $this->stripe->connectionToken($account->stripe_account_id, $location);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['job_id' => $e->getMessage()]);
        }

        return response()->json(['data' => ['secret' => $secret, 'location_id' => $location]]);
    }

    /** POST /jobs/{job}/terminal-payment {amount_minor?} — a card_present PaymentIntent for the invoice's balance. */
    public function create(Request $request, Job $job): JsonResponse
    {
        $account = $this->payee($request, $job);
        $invoice = $this->invoice($job);
        $due = $invoice->dueCents();
        $amount = (int) ($request->validate(['amount_minor' => ['nullable', 'integer', 'min:1']])['amount_minor'] ?? $due);
        if ($due <= 0 || $amount > $due) {
            throw ValidationException::withMessages(['amount_minor' => $due <= 0
                ? 'This job\'s invoice has nothing left to pay.'
                : 'At most $'.number_format($due / 100, 2).' is left to pay on this job.']);
        }
        $location = $this->location($account, $job);
        $email = array_values((array) $invoice->bill_to_emails)[0] ?? null;
        $receipts = (bool) app(SettingsResolver::class)->get('ezpay.receipts', $job->franchise ?? $invoice->company);
        $fee = (int) round($amount * (float) config('services.stripe.application_fee_percent') / 100);
        try {
            $intent = $this->stripe->createTerminalIntent($account->stripe_account_id, array_filter([
                'amount' => $amount,
                'currency' => strtolower((string) ($invoice->currency ?: 'usd')),
                'metadata' => ['invoice_id' => $invoice->id, 'job_id' => $job->id, 'user_id' => (string) $request->user()->id,
                    'organization_id' => $invoice->organization_id],
                // The same receipt an online payment gets.
                'receipt_email' => $receipts && $email ? $email : null,
                'application_fee_amount' => $fee ?: null,
            ]), 'tap:'.$invoice->id.':'.$amount.':'.$request->user()->id.':'.now()->format('Y-m-d-H-i'));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['amount_minor' => $e->getMessage()]);
        }

        return response()->json(['data' => [
            'client_secret' => $intent['client_secret'], 'payment_intent_id' => $intent['id'], 'amount_minor' => $amount,
            'currency' => strtolower((string) ($invoice->currency ?: 'usd')), 'location_id' => $location,
        ]], Response::HTTP_CREATED);
    }

    /**
     * GET /jobs/{job}/terminal-payment/{intent} — where the tap stands, and
     * the invoice's balance. A succeeded intent is recorded here at once (the
     * webhook then finds it done), so the app can show Paid without waiting.
     */
    public function show(Request $request, Job $job, string $intent): JsonResponse
    {
        [$account, $found] = $this->intent($request, $job, $intent);
        if ($found['status'] === 'succeeded') {
            app(InvoicePaymentsController::class)->recordIntent($account->stripe_account_id, $found);
        }
        $invoice = Invoice::query()->with('payments')->findOrFail($found['metadata']['invoice_id']);

        return response()->json(['data' => [
            'status' => $found['status'], 'amount_minor' => $found['amount'],
            'invoice_balance_minor' => $invoice->dueCents(), 'invoice_status' => $invoice->status,
        ]]);
    }

    /** POST /jobs/{job}/terminal-payment/{intent}/cancel — the technician cancelled the tap. */
    public function cancel(Request $request, Job $job, string $intent): JsonResponse
    {
        [$account, $found] = $this->intent($request, $job, $intent);
        if (! in_array($found['status'], ['succeeded', 'canceled'], true)) {
            try {
                $this->stripe->cancelIntent($account->stripe_account_id, $intent);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['payment_intent' => $e->getMessage()]);
            }
        }

        return response()->json(['data' => ['status' => $found['status'] === 'succeeded' ? 'succeeded' : 'canceled']]);
    }

    /** The payee of the job's branch, after checking the person may take money on this job. */
    private function payee(Request $request, Job $job): PaymentAccount
    {
        $this->authorize('update', $job);
        abort_unless($request->user()->hasPermission('jobs.financials'), Response::HTTP_FORBIDDEN, 'Your role cannot take payments on jobs.');
        $account = PaymentAccount::payeeFor($job->franchise?->company_id, $job->franchise_id);
        if (! $account?->charges_enabled) {
            throw ValidationException::withMessages(['job_id' => 'This branch is not taking card payments yet: connect it in Settings › EzPay.']);
        }

        return $account;
    }

    /** The job's invoice that can still be paid (approved or sent). */
    private function invoice(Job $job): Invoice
    {
        $invoice = Invoice::query()->with('payments', 'company')->where('source_type', 'job')->where('source_id', $job->id)
            ->whereIn('status', ['approved', 'sent', 'paid'])->latest('created_at')->first();
        if ($invoice === null) {
            throw ValidationException::withMessages(['job_id' => 'This job has no approved invoice to pay yet.']);
        }

        return $invoice;
    }

    /** The payee's Terminal location, made once from the branch's address and kept. */
    private function location(PaymentAccount $account, Job $job): string
    {
        if ($account->terminal_location_id) {
            return $account->terminal_location_id;
        }
        $place = $job->franchise ? (string) $job->franchise->name : 'EzBizi';
        try {
            $location = $this->stripe->terminalLocation($account->stripe_account_id, $place, self::address((string) $job->franchise?->address));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['job_id' => $e->getMessage()]);
        }
        if ($location === null) {
            throw ValidationException::withMessages(['job_id' => 'Stripe needs the branch\'s street address for card readers: add it to the branch, or add a reader in Settings › EzPay › Readers.']);
        }
        $account->forceFill(['terminal_location_id' => $location])->save();

        return $location;
    }

    /** "1 Main St, Stamford, CT 06901" as Stripe's address, or null. */
    public static function address(string $text): ?array
    {
        if (! preg_match('/^\s*(.+?),\s*([^,]+?),\s*([A-Za-z]{2})\s+(\d{5})(?:-\d{4})?\b/', $text, $m)) {
            return null;
        }

        return ['line1' => $m[1], 'city' => $m[2], 'state' => strtoupper($m[3]), 'postal_code' => $m[4]];
    }

    /** The intent, only when it was made for this job, on its payee. */
    private function intent(Request $request, Job $job, string $intent): array
    {
        $account = $this->payee($request, $job);
        try {
            $found = $this->stripe->retrieveIntent($account->stripe_account_id, $intent);
        } catch (RuntimeException) {
            abort(Response::HTTP_NOT_FOUND);
        }
        abort_unless(($found['metadata']['job_id'] ?? null) === $job->id, Response::HTTP_NOT_FOUND);

        return [$account, $found];
    }
}
