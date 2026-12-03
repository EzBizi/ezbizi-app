<?php

namespace App\Support\Payments;

use RuntimeException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Stripe\WebhookSignature;
use Throwable;

/**
 * Every Stripe call EzBizi makes, and nothing else.
 *
 * Resolved from the container so tests swap a fake for the network calls.
 * Webhook verification is NOT faked: it is pure HMAC, and a test that signs
 * with the configured secret proves the real check.
 *
 * Returns plain arrays so nothing above this class holds an SDK object.
 */
class StripeGateway
{
    private ?StripeClient $client = null;

    public function configured(): bool
    {
        return (string) config('services.stripe.secret') !== '';
    }

    /**
     * A new connected account for one company; returns its `acct_` id.
     *
     * Accounts v2, because the platform refuses v1 `POST /v1/accounts`
     * outright (measured in the sandbox 2026-10-13: "We recommend building
     * your integration using Accounts v2"). Everything after creation (links,
     * status, Checkout on the account) still answers on v1 for a v2 account.
     *
     * `full` is Standard (Jose, 2026-11-06: "Stripe (Standard, $0)"): Stripe
     * collects fees and carries losses, the business gets the full Dashboard.
     * `express` makes EzBizi the losses collector, which Stripe refuses until
     * the platform accepts that liability in its Connect settings.
     */
    public function createConnectedAccount(array $metadata, ?string $email, string $displayName): string
    {
        $express = config('services.stripe.connect_dashboard', 'full') === 'express';

        return $this->call(fn () => $this->client()->v2->core->accounts->create(array_filter([
            'contact_email' => $email,
            'display_name' => $displayName,
            'dashboard' => $express ? 'express' : 'full',
            'identity' => ['country' => 'us'],
            'defaults' => ['responsibilities' => $express
                ? ['fees_collector' => 'application', 'losses_collector' => 'application']
                : ['fees_collector' => 'stripe', 'losses_collector' => 'stripe']],
            'configuration' => ['merchant' => ['capabilities' => [
                'card_payments' => ['requested' => true],
                'ach_debit_payments' => ['requested' => true],
            ]]],
            'metadata' => $metadata,
        ]))->id);
    }

    /** A one-time onboarding (or resume) link Stripe hosts. */
    public function accountLink(string $accountId, string $refreshUrl, string $returnUrl): string
    {
        return $this->call(fn () => $this->client()->accountLinks->create([
            'account' => $accountId,
            'refresh_url' => $refreshUrl,
            'return_url' => $returnUrl,
            'type' => 'account_onboarding',
        ])->url);
    }

    /** @return array{charges_enabled: bool, payouts_enabled: bool, details_submitted: bool} */
    public function retrieveAccount(string $accountId): array
    {
        return $this->call(function () use ($accountId) {
            $account = $this->client()->accounts->retrieve($accountId);

            return [
                'charges_enabled' => (bool) $account->charges_enabled,
                'payouts_enabled' => (bool) $account->payouts_enabled,
                'details_submitted' => (bool) $account->details_submitted,
            ];
        });
    }

    /**
     * A Checkout Session as a DIRECT charge on the connected account: the
     * business is the merchant of record, EzBizi takes `application_fee_amount`.
     *
     * @return array{id: string, url: string}
     */
    public function createCheckoutSession(string $accountId, array $params, string $idempotencyKey): array
    {
        return $this->call(function () use ($accountId, $params, $idempotencyKey) {
            $session = $this->client()->checkout->sessions->create($params, [
                'stripe_account' => $accountId,
                'idempotency_key' => $idempotencyKey,
            ]);

            return ['id' => (string) $session->id, 'url' => (string) $session->url];
        });
    }

    /**
     * What a paid PaymentIntent cost and how it was paid, for the
     * invoice_payments row. `fee_cents` is Stripe's processing fee plus any
     * application fee, from the charge's balance transaction (0 until one
     * exists).
     *
     * @return array{method: string, fee_cents: int, funding: ?string}
     */
    public function paymentDetails(string $accountId, string $paymentIntentId): array
    {
        return $this->call(function () use ($accountId, $paymentIntentId) {
            $intent = $this->client()->paymentIntents->retrieve($paymentIntentId,
                ['expand' => ['latest_charge.balance_transaction']], ['stripe_account' => $accountId]);
            $charge = $intent->latest_charge;

            return [
                'method' => ($charge->payment_method_details->type ?? 'card') === 'us_bank_account' ? 'transfer' : 'card',
                'fee_cents' => (int) ($charge->balance_transaction->fee ?? 0),
                // credit, debit or prepaid: the card fee is allowed on credit only.
                'funding' => isset($charge->payment_method_details->card) ? (string) $charge->payment_method_details->card->funding : null,
            ];
        });
    }

    /**
     * Refund part or all of a PaymentIntent on the connected account, EzBizi's
     * application fee back in proportion when the charge carried one (Stripe
     * refuses `refund_application_fee` on a charge without one; sandbox
     * 2026-12-01). Returns the charge as it stands after, whose running
     * `amount_refunded` is what charge.refunded also carries.
     *
     * @return array{id: string, payment_intent: string, amount_refunded: int}
     */
    public function refund(string $accountId, string $paymentIntentId, int $cents, string $idempotencyKey): array
    {
        return $this->call(function () use ($accountId, $paymentIntentId, $cents, $idempotencyKey) {
            $on = ['stripe_account' => $accountId];
            $charged = $this->client()->paymentIntents->retrieve($paymentIntentId, ['expand' => ['latest_charge']], $on)->latest_charge;
            $refund = $this->client()->refunds->create(array_filter([
                'payment_intent' => $paymentIntentId, 'amount' => $cents,
                // Read on the connected account the charge has no `application_fee`, only the amount.
                'refund_application_fee' => (int) ($charged->application_fee_amount ?? 0) > 0 ?: null,
            ]), $on + ['idempotency_key' => $idempotencyKey]);
            $charge = $this->client()->charges->retrieve((string) $refund->charge, [], $on);

            return ['id' => (string) $charge->id, 'payment_intent' => $paymentIntentId, 'amount_refunded' => (int) $charge->amount_refunded];
        });
    }

    // ── EzPay: reading a connected account's money (Settings › EzPay) ──

    /**
     * The account's USD balance in cents: available now, still pending, and
     * what an instant payout could send today.
     *
     * @return array{available: int, pending: int, instant_available: int}
     */
    public function balance(string $accountId): array
    {
        return $this->call(function () use ($accountId) {
            $b = $this->client()->balance->retrieve([], ['stripe_account' => $accountId])->toArray();
            $usd = fn (string $key) => array_sum(array_map(fn ($x) => ($x['currency'] ?? '') === 'usd' ? (int) $x['amount'] : 0, $b[$key] ?? []));

            return ['available' => $usd('available'), 'pending' => $usd('pending'), 'instant_available' => $usd('instant_available')];
        });
    }

    /**
     * The account's latest payouts, newest first, each with the bank or card
     * it went to.
     *
     * @return list<array{id: string, amount: int, arrival_date: int, status: string, method: string, destination: ?string}>
     */
    public function payouts(string $accountId, int $limit = 25): array
    {
        return $this->call(function () use ($accountId, $limit) {
            $list = $this->client()->payouts->all(['limit' => $limit, 'expand' => ['data.destination']], ['stripe_account' => $accountId]);

            return array_map(function ($p) {
                $to = $p->destination;
                $name = is_object($to) ? trim(($to->bank_name ?? $to->brand ?? 'Bank').' ••'.($to->last4 ?? '')) : null;

                return ['id' => (string) $p->id, 'amount' => (int) $p->amount, 'arrival_date' => (int) $p->arrival_date,
                    'status' => (string) $p->status, 'method' => (string) ($p->method ?? 'standard'), 'destination' => $name];
            }, $list->data);
        });
    }

    /**
     * Money that moved on the account since a time: charges, refunds and
     * disputes, with fee and net, and how each charge was paid.
     *
     * @return list<array{id: string, type: string, amount: int, fee: int, net: int, created: int, available_on: int,
     *     status: string, payment_intent: ?string, method: string, method_label: string, name: ?string, refunded: bool, charge_status: ?string}>
     */
    public function balanceTransactions(string $accountId, int $since, int $limit = 100): array
    {
        return $this->call(function () use ($accountId, $since, $limit) {
            $list = $this->client()->balanceTransactions->all(['limit' => $limit, 'created' => ['gte' => $since],
                'expand' => ['data.source']], ['stripe_account' => $accountId]);
            $out = [];
            foreach ($list->data as $t) {
                if (! in_array($t->type, ['charge', 'payment', 'refund', 'payment_refund', 'adjustment'], true)) {
                    continue;
                }
                $src = is_object($t->source) ? $t->source : null;
                $pm = $src?->payment_method_details;
                $method = match ($pm?->type) {
                    'us_bank_account' => 'ach',
                    'affirm', 'klarna' => 'bnpl',
                    default => ($pm?->card?->wallet?->type ?? null) ? 'wallet' : 'card',
                };
                $label = match ($method) {
                    'ach' => 'Bank ••'.($pm?->us_bank_account?->last4 ?? ''),
                    'bnpl' => ucfirst((string) $pm?->type),
                    'wallet' => ucwords(str_replace('_', ' ', (string) $pm?->card?->wallet?->type)),
                    default => $pm?->card ? ucfirst((string) $pm->card->brand).' ••'.$pm->card->last4 : 'Card',
                };
                $out[] = ['id' => (string) $t->id, 'type' => (string) $t->type, 'amount' => (int) $t->amount, 'fee' => (int) $t->fee,
                    'net' => (int) $t->net, 'created' => (int) $t->created, 'available_on' => (int) $t->available_on, 'status' => (string) $t->status,
                    'payment_intent' => $src?->payment_intent ? (string) $src->payment_intent : null, 'method' => $method,
                    'method_label' => $label, 'name' => $src?->billing_details?->name ?? null, 'refunded' => (bool) ($src?->refunded ?? false),
                    // The charge's own state: a card is paid at once though its money is still pending; ACH stays pending for days.
                    'charge_status' => $src?->status ? (string) $src->status : null];
            }

            return $out;
        });
    }

    /**
     * The account's disputes, newest first.
     *
     * @return list<array{id: string, amount: int, status: string, reason: string, created: int, due_by: ?int, payment_intent: ?string}>
     */
    public function disputes(string $accountId, int $limit = 50): array
    {
        return $this->call(function () use ($accountId, $limit) {
            $list = $this->client()->disputes->all(['limit' => $limit], ['stripe_account' => $accountId]);

            return array_map(fn ($d) => ['id' => (string) $d->id, 'amount' => (int) $d->amount, 'status' => (string) $d->status,
                'reason' => (string) $d->reason, 'created' => (int) $d->created, 'due_by' => $d->evidence_details?->due_by ? (int) $d->evidence_details->due_by : null,
                'payment_intent' => $d->payment_intent ? (string) $d->payment_intent : null], $list->data);
        });
    }

    /**
     * An instant payout of [cents] to the account's debit card or eligible
     * bank, within about 30 minutes; returns the payout as payouts() lists it.
     */
    public function instantPayout(string $accountId, int $cents, string $idempotencyKey): array
    {
        return $this->call(function () use ($accountId, $cents, $idempotencyKey) {
            $p = $this->client()->payouts->create(['amount' => $cents, 'currency' => 'usd', 'method' => 'instant'],
                ['stripe_account' => $accountId, 'idempotency_key' => $idempotencyKey]);

            return ['id' => (string) $p->id, 'amount' => (int) $p->amount, 'arrival_date' => (int) $p->arrival_date,
                'status' => (string) $p->status, 'method' => 'instant', 'destination' => null];
        });
    }

    /** Upload one file to the account as dispute evidence; returns its `file_` id. */
    public function uploadEvidence(string $accountId, string $filename, string $contents): string
    {
        return $this->call(function () use ($accountId, $filename, $contents) {
            // The SDK sends a resource as a CURLFile by path, so it needs a real file.
            $path = tempnam(sys_get_temp_dir(), 'ev').'-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
            file_put_contents($path, $contents);
            try {
                $handle = fopen($path, 'r');

                return (string) $this->client()->files->create(['purpose' => 'dispute_evidence', 'file' => $handle],
                    ['stripe_account' => $accountId])->id;
            } finally {
                @unlink($path);
            }
        });
    }

    /** Send the evidence and submit it: Stripe takes no more after this. */
    public function submitEvidence(string $accountId, string $disputeId, array $evidence): void
    {
        $this->call(fn () => $this->client()->disputes->update($disputeId, ['evidence' => $evidence, 'submit' => true],
            ['stripe_account' => $accountId]));
    }

    /** Accept a dispute: the customer keeps the money. */
    public function closeDispute(string $accountId, string $disputeId): void
    {
        $this->call(fn () => $this->client()->disputes->close($disputeId, [], ['stripe_account' => $accountId]));
    }

    // ── EzPay: readers (Stripe Terminal) and saved cards ──

    /**
     * The account's Terminal readers.
     *
     * @return list<array{id: string, serial: string, label: string, device: string, status: string, last_seen: ?int, location: ?string}>
     */
    public function readers(string $accountId): array
    {
        return $this->call(function () use ($accountId) {
            $list = $this->client()->terminal->readers->all(['limit' => 100, 'expand' => ['data.location']], ['stripe_account' => $accountId]);

            return array_map(fn ($r) => ['id' => (string) $r->id, 'serial' => (string) ($r->serial_number ?? ''), 'label' => (string) ($r->label ?? $r->serial_number ?? $r->id),
                'device' => (string) $r->device_type, 'status' => (string) ($r->status ?? 'offline'),
                'last_seen' => $r->last_seen_at ? intdiv((int) $r->last_seen_at, 1000) : null,
                'location' => is_object($r->location) ? (string) $r->location->display_name : null], $list->data);
        });
    }

    /**
     * Register a reader by the code it shows, at the account's Terminal
     * location named [place] (made the first time, at [address]).
     */
    public function registerReader(string $accountId, string $code, string $label, string $place, array $address): array
    {
        return $this->call(function () use ($accountId, $code, $label, $place, $address) {
            $on = ['stripe_account' => $accountId];
            $location = null;
            foreach ($this->client()->terminal->locations->all(['limit' => 100], $on)->data as $l) {
                if ($l->display_name === $place) {
                    $location = $l;
                }
            }
            $location ??= $this->client()->terminal->locations->create(['display_name' => $place, 'address' => $address + ['country' => 'US']], $on);
            $r = $this->client()->terminal->readers->create(['registration_code' => $code, 'label' => $label, 'location' => $location->id], $on);

            return ['id' => (string) $r->id, 'label' => (string) $r->label, 'device' => (string) $r->device_type];
        });
    }

    public function deleteReader(string $accountId, string $readerId): void
    {
        $this->call(fn () => $this->client()->terminal->readers->delete($readerId, [], ['stripe_account' => $accountId]));
    }

    /**
     * The account's Stripe customer for an EzBizi customer, made the first
     * time; Checkout then offers its saved cards and to save a new one.
     */
    public function customerFor(string $accountId, string $ezbiziId, ?string $name, ?string $email): string
    {
        return $this->call(function () use ($accountId, $ezbiziId, $name, $email) {
            $on = ['stripe_account' => $accountId];
            $id = preg_replace('/[^A-Za-z0-9-]/', '', $ezbiziId);
            // ponytail: Search lags about a minute, so two first payments within it can make two customers; merge in Stripe if seen.
            $found = $this->client()->customers->search(['query' => "metadata['ezbizi_customer']:'{$id}'", 'limit' => 1], $on)->data[0] ?? null;

            return (string) ($found ?? $this->client()->customers->create(array_filter([
                'name' => $name, 'email' => $email, 'metadata' => ['ezbizi_customer' => $id],
            ]), $on))->id;
        });
    }

    /**
     * Cards saved on the account by EzBizi customers.
     *
     * @return list<array{id: string, customer: ?string, ezbizi_customer: string, brand: string, last4: string, expires: string}>
     */
    public function savedCards(string $accountId): array
    {
        return $this->call(function () use ($accountId) {
            $on = ['stripe_account' => $accountId];
            $out = [];
            // ponytail: one list call per customer; past a few hundred saved customers, page and cache.
            foreach ($this->client()->customers->search(['query' => "-metadata['ezbizi_customer']:null", 'limit' => 100], $on)->data as $c) {
                foreach ($this->client()->paymentMethods->all(['customer' => $c->id, 'type' => 'card', 'limit' => 20], $on)->data as $pm) {
                    $out[] = ['id' => (string) $pm->id, 'customer' => $c->name ? (string) $c->name : null,
                        'ezbizi_customer' => (string) ($c->metadata['ezbizi_customer'] ?? ''),
                        'brand' => ucfirst((string) $pm->card->brand), 'last4' => (string) $pm->card->last4,
                        'expires' => sprintf('%02d/%02d', $pm->card->exp_month, $pm->card->exp_year % 100)];
                }
            }

            return $out;
        });
    }

    public function removeCard(string $accountId, string $paymentMethodId): void
    {
        $this->call(fn () => $this->client()->paymentMethods->detach($paymentMethodId, [], ['stripe_account' => $accountId]));
    }

    // ── EzTech Take payment: Terminal on the connected account ──

    /**
     * The account's Terminal location for EzBizi: the one named [place]
     * (made when a reader was added), else its first, else a new one at
     * [address] (null when there is none to make it with).
     */
    public function terminalLocation(string $accountId, string $place, ?array $address): ?string
    {
        return $this->call(function () use ($accountId, $place, $address) {
            $on = ['stripe_account' => $accountId];
            $all = $this->client()->terminal->locations->all(['limit' => 100], $on)->data;
            foreach ($all as $l) {
                if ($l->display_name === $place) {
                    return (string) $l->id;
                }
            }
            if ($all !== []) {
                return (string) $all[0]->id;
            }

            return $address === null ? null
                : (string) $this->client()->terminal->locations->create(['display_name' => $place, 'address' => $address + ['country' => 'US']], $on)->id;
        });
    }

    /** A Terminal connection token for the app, scoped to [location]. */
    public function connectionToken(string $accountId, string $location): string
    {
        return $this->call(fn () => (string) $this->client()->terminal->connectionTokens->create(['location' => $location],
            ['stripe_account' => $accountId])->secret);
    }

    /**
     * An in-person PaymentIntent (card_present, captured on success).
     *
     * @return array{id: string, client_secret: string}
     */
    public function createTerminalIntent(string $accountId, array $params, string $idempotencyKey): array
    {
        return $this->call(function () use ($accountId, $params, $idempotencyKey) {
            $i = $this->client()->paymentIntents->create($params + ['payment_method_types' => ['card_present'], 'capture_method' => 'automatic'],
                ['stripe_account' => $accountId, 'idempotency_key' => $idempotencyKey]);

            return ['id' => (string) $i->id, 'client_secret' => (string) $i->client_secret];
        });
    }

    /**
     * A PaymentIntent as EzBizi needs it.
     *
     * @return array{id: string, status: string, amount: int, amount_received: int, currency: string, metadata: array<string, string>}
     */
    public function retrieveIntent(string $accountId, string $intentId): array
    {
        return $this->call(function () use ($accountId, $intentId) {
            $i = $this->client()->paymentIntents->retrieve($intentId, [], ['stripe_account' => $accountId]);

            return ['id' => (string) $i->id, 'status' => (string) $i->status, 'amount' => (int) $i->amount,
                'amount_received' => (int) $i->amount_received, 'currency' => (string) $i->currency, 'metadata' => $i->metadata->toArray()];
        });
    }

    public function cancelIntent(string $accountId, string $intentId): void
    {
        $this->call(fn () => $this->client()->paymentIntents->cancel($intentId, [], ['stripe_account' => $accountId]));
    }

    /**
     * Verify a webhook against every configured secret (the Connect endpoint
     * and the platform's v2 event destination are signed separately) and
     * return the event as an array: a v1 snapshot event, or a v2 thin event
     * (`related_object`, no data). The signature is checked directly because
     * Webhook::constructEvent refuses thin events (measured on the box
     * 2026-12-02: Stripe's own ping answered 400).
     *
     * @throws RuntimeException when no secret signs it
     */
    public function constructEvent(string $payload, string $signature): array
    {
        $secrets = array_filter([
            (string) config('services.stripe.connect_webhook_secret'),
            (string) config('services.stripe.webhook_secret'),
        ]);

        foreach ($secrets as $secret) {
            try {
                WebhookSignature::verifyHeader($payload, $signature, $secret, Webhook::DEFAULT_TOLERANCE);
            } catch (Throwable) {
                continue;
            }
            $event = json_decode($payload, true);
            if (is_array($event)) {
                return $event;
            }
        }

        throw new RuntimeException('The Stripe signature did not verify.');
    }

    private function client(): StripeClient
    {
        if (! $this->configured()) {
            throw new RuntimeException('Card payments are not set up on this server yet.');
        }

        return $this->client ??= new StripeClient((string) config('services.stripe.secret'));
    }

    /** Stripe's own message, never the key, and never an SDK exception type upstream. */
    private function call(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('Stripe refused: '.$e->getMessage(), previous: $e);
        }
    }
}
