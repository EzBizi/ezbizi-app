<?php

namespace Tests\Feature\Payments;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Job;
use App\Models\PaymentAccount;
use App\Support\Payments\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * EzTech › Take payment (Field, 2026-12-04): a connection token per payee
 * location, a card_present intent for the job's invoice balance, and the
 * payment recorded once whether the app or the webhook sees it first.
 */
class TerminalPaymentsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private const SECRET = 'whsec_terminal_test_only';

    private FakeStripeGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.secret' => 'sk_test_fake', 'services.stripe.connect_webhook_secret' => self::SECRET, 'services.stripe.webhook_secret' => '']);
        $this->stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $this->stripe);
    }

    public function test_a_connection_token_comes_with_the_payees_location_made_once_from_the_branch_address(): void
    {
        [$t, $job] = $this->job();
        $as = $this->signedInAs($t['admin']);

        $first = $as->postJson('/api/v1/ezpay/terminal/connection-token', ['job_id' => $job->id])->assertOk()->json('data');
        $as->postJson('/api/v1/ezpay/terminal/connection-token', ['job_id' => $job->id])->assertOk();

        $this->assertSame(['pst_test_1', 'tml_0'], [$first['secret'], $first['location_id']]);
        $this->assertSame([['acct_tap', 'tml_0'], ['acct_tap', 'tml_0']], $this->stripe->tokens);
        $this->assertSame('tml_0', $this->inTenant($t['org'], fn () => PaymentAccount::query()->first()->terminal_location_id), 'kept, not made again');
    }

    public function test_without_an_address_stripe_can_use_it_asks_for_one(): void
    {
        [$t, $job] = $this->job(address: 'Somewhere in Connecticut');

        $this->signedInAs($t['admin'])->postJson('/api/v1/ezpay/terminal/connection-token', ['job_id' => $job->id])
            ->assertStatus(422)->assertJsonPath('errors.job_id.0', fn ($m) => str_contains($m, 'street address'));
    }

    public function test_the_intent_is_for_the_balance_at_most_and_the_payment_is_recorded_once(): void
    {
        [$t, $job, $invoice] = $this->job();
        $as = $this->signedInAs($t['admin']);

        $as->postJson("/api/v1/jobs/{$job->id}/terminal-payment", ['amount_minor' => 12501])->assertStatus(422);
        $as->postJson("/api/v1/jobs/{$job->id}/terminal-payment", ['amount_minor' => 0])->assertStatus(422);
        $made = $as->postJson("/api/v1/jobs/{$job->id}/terminal-payment")->assertCreated()->json('data');
        $this->assertSame([12500, 'usd', 'pi_tap_1_secret', 'tml_0'], [$made['amount_minor'], $made['currency'], $made['client_secret'], $made['location_id']]);
        $sent = $this->stripe->intents['pi_tap_1'];
        $this->assertSame(['acct_tap', $invoice->id, $job->id, 'pat@example.test'], [$sent['account'], $sent['metadata']['invoice_id'], $sent['metadata']['job_id'], $sent['receipt_email']]);

        // Still tapping: nothing recorded, the balance stands.
        $as->getJson("/api/v1/jobs/{$job->id}/terminal-payment/pi_tap_1")->assertOk()->assertJsonPath('data.invoice_balance_minor', 12500);

        // Paid: the app sees it at once, and the webhook after finds it done.
        $this->stripe->intents['pi_tap_1']['status'] = 'succeeded';
        $this->stripe->intents['pi_tap_1']['amount_received'] = 12500;
        $as->getJson("/api/v1/jobs/{$job->id}/terminal-payment/pi_tap_1")->assertOk()
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.invoice_balance_minor', 0)->assertJsonPath('data.invoice_status', 'paid');
        $this->deliver(['type' => 'payment_intent.succeeded', 'account' => 'acct_tap', 'data' => ['object' => [
            'id' => 'pi_tap_1', 'amount_received' => 12500, 'metadata' => $sent['metadata'],
        ]]])->assertOk();

        $paid = $this->inTenant($t['org'], fn () => InvoicePayment::query()->get());
        $this->assertCount(1, $paid);
        $this->assertSame([12500, 'card', 'pi_tap_1', (string) $t['admin']->id], [$paid[0]->amount_cents, $paid[0]->method, $paid[0]->provider_reference, (string) $paid[0]->collected_by_user_id]);
    }

    public function test_the_webhook_alone_records_it_and_another_jobs_intent_is_not_reachable(): void
    {
        [$t, $job, $invoice] = $this->job();
        [, $other] = $this->job($t);
        $as = $this->signedInAs($t['admin']);
        $as->postJson("/api/v1/jobs/{$job->id}/terminal-payment")->assertCreated();

        $as->getJson("/api/v1/jobs/{$other->id}/terminal-payment/pi_tap_1")->assertNotFound();
        $as->postJson("/api/v1/jobs/{$job->id}/terminal-payment/pi_tap_1/cancel")->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->assertSame(['pi_tap_1'], $this->stripe->cancelled);

        $this->deliver(['type' => 'payment_intent.succeeded', 'account' => 'acct_tap', 'data' => ['object' => [
            'id' => 'pi_tap_9', 'amount_received' => 5000, 'metadata' => ['invoice_id' => $invoice->id, 'job_id' => $job->id],
        ]]])->assertOk();
        $this->assertSame(7500, $this->inTenant($t['org'], fn () => $invoice->fresh()->load('payments')->dueCents()));
    }

    public function test_a_role_without_job_money_cannot_take_payment(): void
    {
        [$t, $job] = $this->job();
        $this->signedInAs($this->userWithRole($t, 'technician'))
            ->postJson('/api/v1/ezpay/terminal/connection-token', ['job_id' => $job->id])->assertForbidden();
        $this->assertSame([], $this->stripe->tokens);
    }

    /** A job at the tenant's branch with a sent $125 invoice; the company's account takes charges. */
    private function job(?array $t = null, string $address = '1 Main St, Stamford, CT 06901'): array
    {
        $fresh = $t === null;
        $t ??= $this->provisionTenant('Alpha');

        return $this->inTenant($t['org'], function () use ($t, $fresh, $address) {
            if ($fresh) {
                $t['franchise']->forceFill(['address' => $address])->save();
                PaymentAccount::query()->create(['company_id' => $t['company']->id, 'stripe_account_id' => 'acct_tap', 'charges_enabled' => true]);
            }
            $customer = Customer::factory()->create(['owning_franchise_id' => $t['franchise']->id]);
            $job = Job::factory()->create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id]);
            $invoice = Invoice::query()->create(['company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id, 'number' => 'INV-'.random_int(100, 999),
                'issued_on' => today(), 'status' => 'sent', 'currency' => 'USD', 'bill_to_type' => 'customer', 'bill_to_name' => 'Pat Customer',
                'bill_to_emails' => ['pat@example.test'], 'subtotal_cents' => 12500, 'total_cents' => 12500, 'source_type' => 'job', 'source_id' => $job->id]);

            return [$t, $job, $invoice];
        });
    }

    private function deliver(array $event)
    {
        $payload = json_encode($event);
        $time = time();

        return $this->call('POST', '/api/v1/payments/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, self::SECRET), 'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }
}
