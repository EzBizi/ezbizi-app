<?php

namespace Tests\Feature\Payments;

use App\Models\AutomationEvent;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\PaymentAccount;
use App\Support\Payments\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Settings › EzPay (Jose, 2026-12-03): Overview, Payments and Payouts read
 * each payee's own Stripe account, only the accounts in the reader's view.
 */
class EzPayTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private FakeStripeGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.secret' => 'sk_test_fake']);
        $this->stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $this->stripe);
        Carbon::setTestNow('2026-12-03 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_overview_sums_every_live_account_and_skips_one_that_cannot_take_payments(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->accounts($t);
        $this->stripe->balances = [
            'acct_co' => ['available' => 10000, 'pending' => 5000, 'instant_available' => 9000],
            'acct_branch' => ['available' => 2000, 'pending' => 0, 'instant_available' => 2000],
            'acct_unfinished' => ['available' => 999999, 'pending' => 0, 'instant_available' => 0],
        ];
        $this->stripe->payoutLists = ['acct_co' => [
            $this->payout('po_late', 7000, '2026-12-08', 'pending'),
            $this->payout('po_next', 3000, '2026-12-04', 'in_transit'),
            $this->payout('po_old', 1000, '2026-11-20', 'paid'),
        ]];
        $this->stripe->transactions = ['acct_co' => [
            $this->txn('txn_1', 'charge', 12500, '2026-12-02 10:00:00', 'pi_1'), // this week and month
            $this->txn('txn_2', 'charge', 4000, '2026-11-30 10:00:00', 'pi_2'), // this week (Sunday Nov 29), last month
            $this->txn('txn_3', 'refund', -2000, '2026-12-01 09:00:00', 'pi_1'),
        ]];
        $this->stripe->disputeLists = ['acct_branch' => [
            ['id' => 'dp_1', 'amount' => 500, 'status' => 'needs_response', 'reason' => 'fraudulent', 'created' => 1, 'due_by' => null, 'payment_intent' => null],
            ['id' => 'dp_2', 'amount' => 500, 'status' => 'won', 'reason' => 'fraudulent', 'created' => 1, 'due_by' => null, 'payment_intent' => null],
        ]];

        $s = $this->signedInAs($t['admin'])->getJson('/api/v1/ezpay/summary')->assertOk()->json('data');

        $this->assertSame([12000, 5000, 11000], [$s['available'], $s['pending'], $s['instant_available']]);
        $this->assertSame(3000, $s['next_payout'], 'the earliest payout still on its way');
        $this->assertSame([16500, 2, 12500, 1, 1, 1], [$s['week'], $s['week_count'], $s['month'], $s['month_count'], $s['refunds_month'], $s['disputes_open']]);
        $this->assertNotContains('acct_unfinished', $this->stripe->read, 'an account Stripe has not switched on is never read');
    }

    public function test_payments_name_the_invoice_and_customer_and_narrow_to_one_payee(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$co] = $this->accounts($t);
        $this->inTenant($t['org'], function () use ($t) {
            $invoice = Invoice::query()->create(['company_id' => $t['company']->id, 'number' => 'INV-00042', 'issued_on' => today(), 'status' => 'paid',
                'currency' => 'USD', 'bill_to_type' => 'customer', 'bill_to_name' => 'Pat Customer', 'subtotal_cents' => 12500, 'total_cents' => 12500]);
            InvoicePayment::query()->create(['invoice_id' => $invoice->id, 'kind' => 'charge', 'paid_on' => today(), 'amount_cents' => 12500,
                'method' => 'card', 'provider' => 'stripe', 'provider_reference' => 'pi_1']);
        });
        $this->stripe->transactions = [
            'acct_co' => [$this->txn('txn_1', 'charge', 12500, '2026-12-02 10:00:00', 'pi_1')],
            'acct_branch' => [$this->txn('txn_9', 'charge', 900, '2026-12-02 11:00:00', 'pi_9')],
        ];
        $as = $this->signedInAs($t['admin']);

        $all = $as->getJson('/api/v1/ezpay/transactions')->assertOk()->json('data');
        $this->assertSame(['txn_9', 'txn_1'], array_column($all, 'id'), 'newest first, from both accounts');
        $this->assertSame(['INV-00042', 'Pat Customer', 'Payment', 'succeeded'], [$all[1]['invoice'], $all[1]['customer'], $all[1]['type'], $all[1]['status']]);
        $this->assertNotNull($all[1]['payment_id'], 'Refund goes through the invoice payment');

        $one = $as->getJson('/api/v1/ezpay/transactions?payee='.$co->company_id)->assertOk()->json('data');
        $this->assertSame(['txn_1'], array_column($one, 'id'));
    }

    public function test_payouts_list_newest_first_and_a_role_without_invoices_sees_nothing(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->accounts($t);
        $this->stripe->payoutLists = ['acct_co' => [$this->payout('po_a', 3000, '2026-12-01', 'paid'), $this->payout('po_b', 7000, '2026-12-04', 'in_transit', 'instant')]];

        $rows = $this->signedInAs($t['admin'])->getJson('/api/v1/ezpay/payouts')->assertOk()->json('data');
        $this->assertSame(['po_b', 'po_a'], array_column($rows, 'id'));
        $this->assertSame(['Instant', 'Dec 4 (expected)'], [$rows[0]['type'], $rows[0]['arrives']]);

        $this->signedInAs($this->userWithRole($t, 'technician'))->getJson('/api/v1/ezpay/payouts')->assertForbidden();
    }

    public function test_disputes_name_their_invoice_and_respond_sends_the_invoice_as_evidence(): void
    {
        Storage::fake('local');
        $t = $this->provisionTenant('Alpha');
        [$co] = $this->accounts($t);
        $this->paidInvoice($t, 'pi_1', 'local', 'invoices/INV-00042.pdf');
        Storage::disk('local')->put('invoices/INV-00042.pdf', '%PDF-1.4 invoice');
        $this->stripe->disputeLists = ['acct_co' => [
            ['id' => 'dp_1', 'amount' => 12500, 'status' => 'needs_response', 'reason' => 'product_not_received',
                'created' => Carbon::parse('2026-12-01')->getTimestamp(), 'due_by' => Carbon::parse('2026-12-10 12:00')->getTimestamp(), 'payment_intent' => 'pi_1'],
        ]];
        $as = $this->signedInAs($t['admin']);

        $rows = $as->getJson('/api/v1/ezpay/disputes')->assertOk()->json('data');
        $this->assertSame(['INV-00042', 'Pat Customer', 'Product not received', 'needs_response', 'Dec 10', $co->company_id],
            [$rows[0]['job'], $rows[0]['customer'], $rows[0]['reason'], $rows[0]['status'], $rows[0]['respond_by'], $rows[0]['payee']]);

        $as->post('/api/v1/ezpay/disputes/dp_1/respond', [
            'payee' => $co->company_id, 'note' => 'The sweep was done on Nov 20; photos attached.',
            'file' => UploadedFile::fake()->createWithContent('photos.pdf', '%PDF-1.4 photos'),
        ], ['Accept' => 'application/json'])->assertOk();

        $sent = $this->stripe->evidence['dp_1'];
        $this->assertSame(['Pat Customer', 'pat@example.test', 'The sweep was done on Nov 20; photos attached.'],
            [$sent['customer_name'], $sent['customer_email_address'], $sent['uncategorized_text']]);
        $this->assertSame(['INV-00042.pdf', 'photos.pdf'], array_column($this->stripe->uploads, 'filename'));
        $this->assertSame(['acct_co', 'acct_co'], array_column($this->stripe->uploads, 'account'), 'evidence goes to the account that was charged');
        $this->assertSame(['file_1', 'file_2'], [$sent['receipt'], $sent['uncategorized_file']]);
    }

    public function test_accepting_closes_only_a_dispute_on_that_account_and_needs_invoice_edit(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$co, $branch] = $this->accounts($t);
        $this->stripe->disputeLists = ['acct_branch' => [
            ['id' => 'dp_9', 'amount' => 500, 'status' => 'needs_response', 'reason' => 'fraudulent', 'created' => 1, 'due_by' => null, 'payment_intent' => null],
        ]];

        // dp_9 is the branch's: asked of the company's account, it is not there.
        $this->signedInAs($t['admin'])->postJson('/api/v1/ezpay/disputes/dp_9/accept', ['payee' => $co->company_id])->assertNotFound();
        $this->signedInAs($this->userWithRole($t, 'technician'))->postJson('/api/v1/ezpay/disputes/dp_9/accept', ['payee' => $branch->franchise_id])->assertForbidden();
        $this->assertSame([], $this->stripe->closed);

        $this->signedInAs($t['admin'])->postJson('/api/v1/ezpay/disputes/dp_9/accept', ['payee' => $branch->franchise_id])->assertOk();
        $this->assertSame(['dp_9'], $this->stripe->closed);
    }

    public function test_a_new_dispute_raises_invoice_disputed_for_the_invoice_it_paid(): void
    {
        $secret = 'whsec_ezpay_test_only';
        config(['services.stripe.connect_webhook_secret' => $secret, 'services.stripe.webhook_secret' => '']);
        $t = $this->provisionTenant('Alpha');
        $this->accounts($t);
        $this->paidInvoice($t, 'pi_1');
        $event = ['type' => 'charge.dispute.created', 'account' => 'acct_co', 'data' => ['object' => [
            'id' => 'dp_1', 'amount' => 12500, 'reason' => 'fraudulent', 'payment_intent' => 'pi_1', 'evidence_details' => ['due_by' => Carbon::parse('2026-12-10')->getTimestamp()],
        ]]];
        $deliver = function (array $event) use ($secret) {
            $payload = json_encode($event);
            $time = time();

            return $this->call('POST', '/api/v1/payments/stripe/webhook', [], [], [], [
                'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, $secret), 'CONTENT_TYPE' => 'application/json',
            ], $payload);
        };

        $deliver($event)->assertOk();
        // The same intent seen on another account is not this invoice's dispute.
        $deliver(['account' => 'acct_branch'] + $event)->assertOk();

        $raised = AutomationEvent::withoutGlobalScopes()->where('event_key', 'invoice.disputed')->get();
        $this->assertCount(1, $raised);
        $p = $raised[0]->payload;
        $this->assertSame(['INV-00042', 125, 'fraudulent', '2026-12-10'], [$p['number'], $p['amount'], $p['reason'], $p['respond_by']]);
    }

    public function test_an_instant_payout_sends_what_is_available_and_no_more(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$co] = $this->accounts($t);
        $this->stripe->balances = ['acct_co' => ['available' => 9000, 'pending' => 0, 'instant_available' => 8000]];
        $as = $this->signedInAs($t['admin']);

        $as->postJson('/api/v1/ezpay/payouts/instant', ['payee' => $co->company_id, 'amount' => 90])->assertStatus(422);
        $as->postJson('/api/v1/ezpay/payouts/instant', ['payee' => $co->company_id])->assertOk()->assertJsonPath('data.amount', 8000);
        $this->assertSame([['account' => 'acct_co', 'cents' => 8000]], $this->stripe->instant);

        $this->signedInAs($this->userWithRole($t, 'technician'))->postJson('/api/v1/ezpay/payouts/instant', ['payee' => $co->company_id])->assertForbidden();
    }

    public function test_readers_are_listed_registered_at_the_account_and_removed_by_approvers_only(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$co, $branch] = $this->accounts($t);
        $this->stripe->readerLists = ['acct_branch' => [
            ['id' => 'tmr_1', 'label' => 'Van 4', 'device' => 'stripe_m2', 'status' => 'online', 'last_seen' => Carbon::parse('2026-12-02 10:00')->getTimestamp(), 'location' => 'Alpha'],
        ]];
        $as = $this->signedInAs($t['admin']);

        $rows = $as->getJson('/api/v1/ezpay/readers')->assertOk()->json('data');
        $this->assertSame([['tmr_1', 'Van 4', 'stripe m2', 'Online', $branch->franchise_id]], array_map(fn ($r) => [$r['id'], $r['reader'], $r['device'], $r['status'], $r['payee']], $rows));

        $as->postJson('/api/v1/ezpay/readers', ['payee' => $co->company_id, 'code' => 'simulated-wpe', 'label' => 'Office',
            'line1' => '1 Main St', 'city' => 'Stamford', 'state' => 'ct', 'postal_code' => '06901'])->assertCreated();
        $this->assertSame(['acct_co', 'simulated-wpe', 'CT'], [$this->stripe->registered[0]['accountId'], $this->stripe->registered[0]['code'], $this->stripe->registered[0]['address']['state']]);

        // A reader is removed only from the account that holds it, by an approver.
        $as->deleteJson('/api/v1/ezpay/readers/tmr_1?payee='.$co->company_id)->assertNotFound();
        $this->signedInAs($this->userWithRole($t, 'technician'))->deleteJson('/api/v1/ezpay/readers/tmr_1?payee='.$branch->franchise_id)->assertForbidden();
        $this->signedInAs($t['admin'])->deleteJson('/api/v1/ezpay/readers/tmr_1?payee='.$branch->franchise_id)->assertOk();
        $this->assertSame([['acct_branch', 'tmr_1']], $this->stripe->deletedReaders);
    }

    public function test_saved_cards_are_listed_and_forgotten_on_their_own_account(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$co] = $this->accounts($t);
        $this->stripe->cardLists = ['acct_co' => [['id' => 'pm_1', 'customer' => 'Pat Customer', 'ezbizi_customer' => 'c-1', 'brand' => 'Visa', 'last4' => '4242', 'expires' => '04/29']]];
        $as = $this->signedInAs($t['admin']);

        $rows = $as->getJson('/api/v1/ezpay/cards')->assertOk()->json('data');
        $this->assertSame(['pm_1', 'Visa', '4242', $co->company_id], [$rows[0]['id'], $rows[0]['brand'], $rows[0]['last4'], $rows[0]['payee']]);

        $as->deleteJson('/api/v1/ezpay/cards/pm_9?payee='.$co->company_id)->assertNotFound();
        $as->deleteJson('/api/v1/ezpay/cards/pm_1?payee='.$co->company_id)->assertOk();
        $this->assertSame([['acct_co', 'pm_1']], $this->stripe->removedCards);
    }

    /** INV-00042 for $125, paid online through PaymentIntent [$intent]. */
    private function paidInvoice(array $t, string $intent, ?string $disk = null, ?string $path = null): void
    {
        $this->inTenant($t['org'], function () use ($t, $intent, $disk, $path) {
            $invoice = Invoice::query()->create(['company_id' => $t['company']->id, 'number' => 'INV-00042', 'issued_on' => today(), 'status' => 'paid',
                'currency' => 'USD', 'bill_to_type' => 'customer', 'bill_to_name' => 'Pat Customer', 'bill_to_emails' => ['pat@example.test'],
                'subtotal_cents' => 12500, 'total_cents' => 12500, 'pdf_disk' => $disk, 'pdf_path' => $path]);
            InvoicePayment::query()->create(['invoice_id' => $invoice->id, 'kind' => 'charge', 'paid_on' => today(), 'amount_cents' => 12500,
                'method' => 'card', 'provider' => 'stripe', 'provider_reference' => $intent]);
        });
    }

    /** The company's account and its branch's, both live, plus one Stripe has not switched on. */
    private function accounts(array $t): array
    {
        return $this->inTenant($t['org'], function () use ($t) {
            $second = \App\Models\Franchise::create(['organization_id' => $t['org']->id, 'company_id' => $t['company']->id, 'name' => 'Second']);

            return [
                PaymentAccount::query()->create(['company_id' => $t['company']->id, 'stripe_account_id' => 'acct_co', 'charges_enabled' => true]),
                PaymentAccount::query()->create(['company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id, 'stripe_account_id' => 'acct_branch', 'charges_enabled' => true]),
                PaymentAccount::query()->create(['company_id' => $t['company']->id, 'franchise_id' => $second->id, 'stripe_account_id' => 'acct_unfinished', 'charges_enabled' => false]),
            ];
        });
    }

    private function payout(string $id, int $amount, string $arrives, string $status, string $method = 'standard'): array
    {
        return ['id' => $id, 'amount' => $amount, 'arrival_date' => Carbon::parse($arrives.' 12:00:00')->getTimestamp(), 'status' => $status,
            'method' => $method, 'destination' => 'Chase ••5891'];
    }

    private function txn(string $id, string $type, int $amount, string $at, ?string $intent): array
    {
        $created = Carbon::parse($at)->getTimestamp();

        return ['id' => $id, 'type' => $type, 'amount' => $amount, 'fee' => 30, 'net' => $amount - 30, 'created' => $created,
            'available_on' => $created + 172800, 'status' => 'pending', 'payment_intent' => $intent, 'method' => 'card',
            'method_label' => 'Visa ••4242', 'name' => null, 'refunded' => false, 'charge_status' => 'succeeded'];
    }
}
