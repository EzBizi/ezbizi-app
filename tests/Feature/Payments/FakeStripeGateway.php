<?php

namespace Tests\Feature\Payments;

use App\Support\Payments\StripeGateway;

/**
 * The network half of StripeGateway, recorded instead of sent. Webhook
 * verification is inherited unchanged: tests sign with the configured secret.
 */
class FakeStripeGateway extends StripeGateway
{
    public array $accountsCreated = [];

    /** @var array<int, ?string> the contact email each create was given */
    public array $accountEmails = [];

    public array $sessions = [];

    public array $flags = ['charges_enabled' => false, 'payouts_enabled' => false, 'details_submitted' => false];

    public array $details = ['method' => 'card', 'fee_cents' => 393, 'funding' => 'credit'];

    public function configured(): bool
    {
        return true;
    }

    public function createConnectedAccount(array $metadata, ?string $email, string $displayName): string
    {
        $this->accountsCreated[] = $metadata;
        $this->accountEmails[] = $email;

        return 'acct_fake'.count($this->accountsCreated);
    }

    public function accountLink(string $accountId, string $refreshUrl, string $returnUrl): string
    {
        return "https://connect.stripe.test/setup/{$accountId}";
    }

    public function retrieveAccount(string $accountId): array
    {
        return $this->flags;
    }

    public function createCheckoutSession(string $accountId, array $params, string $idempotencyKey): array
    {
        $id = 'cs_test_'.(count($this->sessions) + 1);
        $this->sessions[] = compact('accountId', 'params', 'idempotencyKey');

        return ['id' => $id, 'url' => "https://checkout.stripe.test/{$id}"];
    }

    public function paymentDetails(string $accountId, string $paymentIntentId): array
    {
        return $this->details;
    }

    /** Running total refunded per PaymentIntent, as Stripe keeps it on the charge. */
    public array $refunded = [];

    public function refund(string $accountId, string $paymentIntentId, int $cents, string $idempotencyKey): array
    {
        $this->refunded[$paymentIntentId] = ($this->refunded[$paymentIntentId] ?? 0) + $cents;

        return ['id' => 'ch_'.$paymentIntentId, 'payment_intent' => $paymentIntentId, 'amount_refunded' => $this->refunded[$paymentIntentId]];
    }

    // ── EzPay reads, per account id ──

    /** @var array<string, array{available: int, pending: int, instant_available: int}> */
    public array $balances = [];

    /** @var array<string, list<array>> */
    public array $payoutLists = [];

    /** @var array<string, list<array>> */
    public array $transactions = [];

    /** @var array<string, list<array>> */
    public array $disputeLists = [];

    /** Accounts every read was asked about, in order. */
    public array $read = [];

    public function balance(string $accountId): array
    {
        $this->read[] = $accountId;

        return $this->balances[$accountId] ?? ['available' => 0, 'pending' => 0, 'instant_available' => 0];
    }

    public function payouts(string $accountId, int $limit = 25): array
    {
        return $this->payoutLists[$accountId] ?? [];
    }

    public function balanceTransactions(string $accountId, int $since, int $limit = 100): array
    {
        return array_values(array_filter($this->transactions[$accountId] ?? [], fn ($t) => $t['created'] >= $since));
    }

    public function disputes(string $accountId, int $limit = 50): array
    {
        return $this->disputeLists[$accountId] ?? [];
    }

    /** @var list<array{account: string, filename: string, bytes: int}> */
    public array $uploads = [];

    /** @var array<string, array> dispute id => evidence submitted */
    public array $evidence = [];

    /** @var list<string> */
    public array $closed = [];

    public function uploadEvidence(string $accountId, string $filename, string $contents): string
    {
        $this->uploads[] = ['account' => $accountId, 'filename' => $filename, 'bytes' => strlen($contents)];

        return 'file_'.count($this->uploads);
    }

    public function submitEvidence(string $accountId, string $disputeId, array $evidence): void
    {
        $this->evidence[$disputeId] = $evidence;
    }

    /** @var list<array{account: string, cents: int}> */
    public array $instant = [];

    public function instantPayout(string $accountId, int $cents, string $idempotencyKey): array
    {
        $this->instant[] = ['account' => $accountId, 'cents' => $cents];

        return ['id' => 'po_instant_'.count($this->instant), 'amount' => $cents, 'arrival_date' => time(), 'status' => 'pending', 'method' => 'instant', 'destination' => null];
    }

    public function closeDispute(string $accountId, string $disputeId): void
    {
        $this->closed[] = $disputeId;
    }

    public array $readerLists = [];

    public array $registered = [];

    public array $deletedReaders = [];

    /** @var array<string, string> ezbizi customer id => stripe customer id */
    public array $customers = [];

    public array $cardLists = [];

    public array $removedCards = [];

    public function readers(string $accountId): array
    {
        return $this->readerLists[$accountId] ?? [];
    }

    public function registerReader(string $accountId, string $code, string $label, string $place, array $address): array
    {
        $this->registered[] = compact('accountId', 'code', 'label', 'place', 'address');

        return ['id' => 'tmr_'.count($this->registered), 'label' => $label, 'device' => 'stripe_m2'];
    }

    public function deleteReader(string $accountId, string $readerId): void
    {
        $this->deletedReaders[] = [$accountId, $readerId];
    }

    public function customerFor(string $accountId, string $ezbiziId, ?string $name, ?string $email): string
    {
        return $this->customers[$ezbiziId] ??= 'cus_'.count($this->customers);
    }

    public function savedCards(string $accountId): array
    {
        return $this->cardLists[$accountId] ?? [];
    }

    public function removeCard(string $accountId, string $paymentMethodId): void
    {
        $this->removedCards[] = [$accountId, $paymentMethodId];
    }

    public array $locations = [];

    public array $tokens = [];

    public array $intents = [];

    public array $cancelled = [];

    public function terminalLocation(string $accountId, string $place, ?array $address): ?string
    {
        return $this->locations[$accountId] ?? ($address === null ? null : $this->locations[$accountId] = 'tml_'.count($this->locations));
    }

    public function connectionToken(string $accountId, string $location): string
    {
        $this->tokens[] = [$accountId, $location];

        return 'pst_test_'.count($this->tokens);
    }

    public function createTerminalIntent(string $accountId, array $params, string $idempotencyKey): array
    {
        $id = 'pi_tap_'.(count($this->intents) + 1);
        $this->intents[$id] = ['account' => $accountId, 'status' => 'requires_payment_method', 'amount_received' => 0] + $params;

        return ['id' => $id, 'client_secret' => $id.'_secret'];
    }

    public function retrieveIntent(string $accountId, string $intentId): array
    {
        $i = $this->intents[$intentId] ?? throw new \RuntimeException('Stripe refused: No such payment_intent');

        return ['id' => $intentId, 'status' => $i['status'], 'amount' => $i['amount'], 'amount_received' => $i['amount_received'],
            'currency' => $i['currency'], 'metadata' => $i['metadata']];
    }

    public function cancelIntent(string $accountId, string $intentId): void
    {
        $this->cancelled[] = $intentId;
    }
}
