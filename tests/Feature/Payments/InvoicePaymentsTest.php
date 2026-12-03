<?php

namespace Tests\Feature\Payments;

use App\Models\Franchise;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Mailbox;
use App\Models\PaymentAccount;
use App\Support\Invoices\InvoiceChannels;
use App\Support\Payments\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Invoices paid online (Jose 2026-11-06): connect a company's Stripe account,
 * the Pay link opens Checkout for what is due, the signed webhook writes the
 * invoice_payments row once, refunds reopen the invoice.
 */
class InvoicePaymentsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private const SECRET = 'whsec_invoice_payments_test_only';

    private FakeStripeGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.secret' => 'sk_test_fake', 'services.stripe.connect_webhook_secret' => self::SECRET, 'services.stripe.webhook_secret' => '']);
        $this->stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $this->stripe);
    }

    /** A sent $125.00 invoice from the tenant's company, whose Stripe account takes charges. */
    private function sentInvoice(array $t, string $account = 'acct_alpha', bool $enabled = true): Invoice
    {
        return $this->inTenant($t['org'], function () use ($t, $account, $enabled) {
            PaymentAccount::query()->create(['company_id' => $t['company']->id, 'stripe_account_id' => $account, 'charges_enabled' => $enabled]);

            return Invoice::query()->create([
                'company_id' => $t['company']->id, 'number' => 'INV-00007', 'issued_on' => today(), 'status' => 'sent', 'currency' => 'USD',
                'bill_to_type' => 'customer', 'bill_to_name' => 'Pat Customer', 'subtotal_cents' => 12500, 'total_cents' => 12500,
            ]);
        });
    }

    public function test_the_ezpay_page_offers_a_tip_and_a_card_fee_and_checkout_carries_both(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $this->ezpay($t, ['ezpay.tips' => true, 'ezpay.card_fee_percent' => 3]);
        $link = URL::temporarySignedRoute('invoice.pay', now()->addDay(), ['invoice' => $invoice->id]);

        $this->get($link)->assertOk()->assertSee('Add a tip for your technician')->assertSee('3% card fee ($3.75)')->assertSee('Bank transfer');
        $this->assertSame([], $this->stripe->sessions, 'the page asks before Checkout');

        $this->post($link, ['method' => 'card', 'tip' => '12.50'])->assertRedirect('https://checkout.stripe.test/cs_test_1');
        $params = $this->stripe->sessions[0]['params'];
        $this->assertSame([['Invoice INV-00007', 12500], ['Tip', 1250], ['Card fee (3%)', 375]],
            array_map(fn ($l) => [$l['price_data']['product_data']['name'], $l['price_data']['unit_amount']], $params['line_items']));
        $this->assertSame(['card'], $params['allowed_payment_method_types']);
        $this->assertSame([1250, 375], [$params['metadata']['tip_cents'], $params['metadata']['card_fee_cents']]);

        // By bank: no fee.
        $this->post($link, ['method' => 'bank', 'tip' => '0'])->assertRedirect();
        $bank = $this->stripe->sessions[1]['params'];
        $this->assertSame(['us_bank_account'], $bank['allowed_payment_method_types']);
        $this->assertSame([12500], array_map(fn ($l) => $l['price_data']['unit_amount'], $bank['line_items']));
    }

    public function test_no_card_fee_for_a_branch_in_connecticut(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $this->inTenant($t['org'], function () use ($t, $invoice) {
            $t['franchise']->forceFill(['name' => 'Connecticut'])->save();
            $invoice->forceFill(['franchise_id' => $t['franchise']->id])->save();
        });
        $this->ezpay($t, ['ezpay.card_fee_percent' => 3]);

        // Nothing left to ask, so straight to Checkout, without a fee line.
        $this->get(URL::temporarySignedRoute('invoice.pay', now()->addDay(), ['invoice' => $invoice->id]))->assertRedirect();
        $this->assertCount(1, $this->stripe->sessions[0]['params']['line_items']);
    }

    public function test_a_debit_card_gets_the_card_fee_back_and_that_is_not_recorded_as_a_refund(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $this->stripe->details = ['method' => 'card', 'fee_cents' => 430, 'funding' => 'debit'];
        $session = $this->paidSession($invoice);
        $session['data']['object']['amount_total'] = 12500 + 1250 + 375;
        $session['data']['object']['metadata'] += ['tip_cents' => 1250, 'card_fee_cents' => 375];

        $this->deliver($session)->assertOk();

        $paid = $this->payments($t)[0];
        $this->assertSame([12500, 1250, 375, 375], [$paid->amount_cents, $paid->tip_cents, $paid->card_fee_cents, $paid->card_fee_refunded_cents]);
        $this->assertSame(['pi_alpha_1' => 375], $this->stripe->refunded, 'the fee went straight back');
        $this->assertSame('paid', $this->inTenant($t['org'], fn () => $invoice->fresh()->status));

        // The charge.refunded that follows is the fee, not the customer's refund.
        $this->deliver(['type' => 'charge.refunded', 'account' => 'acct_alpha', 'data' => ['object' => [
            'id' => 'ch_pi_alpha_1', 'payment_intent' => 'pi_alpha_1', 'amount_refunded' => 375,
        ]]])->assertOk();
        $this->assertCount(1, $this->payments($t));
        $this->assertSame('paid', $this->inTenant($t['org'], fn () => $invoice->fresh()->status));
    }

    public function test_a_customers_invoice_pays_as_their_stripe_customer_so_cards_can_be_saved(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $this->inTenant($t['org'], fn () => $invoice->forceFill(['bill_to_id' => 'c-77'])->save());

        $this->get(URL::temporarySignedRoute('invoice.pay', now()->addDay(), ['invoice' => $invoice->id]))->assertRedirect();
        $params = $this->stripe->sessions[0]['params'];
        $this->assertSame('cus_0', $params['customer']);
        $this->assertSame(['payment_method_save' => 'enabled'], $params['saved_payment_method_options']);
        $this->assertSame(['c-77' => 'cus_0'], $this->stripe->customers);
    }

    /** EzPay settings at the tenant's company. */
    private function ezpay(array $t, array $values): void
    {
        $this->inTenant($t['org'], function () use ($t, $values) {
            foreach ($values as $key => $value) {
                app(\App\Support\Settings\SettingsResolver::class)->set($key, $t['company'], $value);
            }
        });
    }

    private function deliver(array $event): TestResponse
    {
        $payload = json_encode($event);
        $time = time();

        return $this->call('POST', '/api/v1/payments/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }

    private function paidSession(Invoice $invoice, string $type = 'checkout.session.completed', string $status = 'paid', string $account = 'acct_alpha'): array
    {
        return ['type' => $type, 'account' => $account, 'data' => ['object' => [
            'id' => 'cs_test_1', 'payment_status' => $status, 'payment_intent' => 'pi_alpha_1', 'amount_total' => 12500,
            'metadata' => ['invoice_id' => $invoice->id],
        ]]];
    }

    private function payments(array $t)
    {
        return $this->inTenant($t['org'], fn () => InvoicePayment::query()->orderBy('created_at')->get());
    }

    public function test_the_pay_link_opens_checkout_for_what_is_due_on_the_companys_account(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $link = $this->inTenant($t['org'], fn () => InvoiceChannels::payLink($invoice));

        $this->get($link)->assertRedirect('https://checkout.stripe.test/cs_test_1');
        $session = $this->stripe->sessions[0];
        $this->assertSame('acct_alpha', $session['accountId']);
        $this->assertSame(12500, $session['params']['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame($invoice->id, $session['params']['metadata']['invoice_id']);
        $this->assertSame('Pay with EzPay · powered by Stripe', $session['params']['custom_text']['submit']['message']);
        $this->assertStringStartsWith("invoice:{$invoice->id}:12500:", $session['idempotencyKey']);
        $this->assertArrayNotHasKey('application_fee_amount', $session['params']['payment_intent_data']);
        $this->assertSame(['card', 'us_bank_account'], $session['params']['allowed_payment_method_types']);
        $this->assertArrayNotHasKey('payment_method_types', $session['params']);
        $this->assertSame(['enabled' => false], $session['params']['managed_payments']);

        // Unsigned is refused; the text carries the link.
        $this->get('/api/v1/invoices/pay/'.$invoice->id)->assertForbidden();
        $this->assertStringContainsString('Pay with EzPay: ', $this->inTenant($t['org'], fn () => app(InvoiceChannels::class)->shortText($t['company'], $invoice)));
    }

    public function test_no_pay_link_until_the_company_can_take_charges_and_nothing_due_opens_no_checkout(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t, enabled: false);
        $this->assertNull($this->inTenant($t['org'], fn () => InvoiceChannels::payLink($invoice)));

        // A link sent while it could, opened after it cannot: a page, no Checkout.
        $this->get(URL::temporarySignedRoute('invoice.pay', now()->addDay(), ['invoice' => $invoice->id]))->assertOk()->assertSee('Nothing to pay');
        $this->assertSame([], $this->stripe->sessions);
    }

    public function test_a_paid_session_records_one_payment_and_marks_the_invoice_paid(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);

        $this->deliver($this->paidSession($invoice))->assertOk();
        $this->deliver($this->paidSession($invoice))->assertOk();   // redelivered

        $payments = $this->payments($t);
        $this->assertCount(1, $payments);
        $this->assertSame(['charge', 12500, 393, 'card', 'stripe', 'pi_alpha_1', null],
            [$payments[0]->kind, $payments[0]->amount_cents, $payments[0]->fee_cents, $payments[0]->method, $payments[0]->provider, $payments[0]->provider_reference, $payments[0]->recorded_by_user_id]);
        $this->assertSame('paid', $this->inTenant($t['org'], fn () => $invoice->fresh()->status));

        // The paid page marks nothing and needs no invoice.
        $this->get('/api/v1/payments/pages/paid')->assertOk()->assertSee('Thank you')->assertSee('powered by Stripe');
        // Setting up an account is EzBizi's page, not a payment one.
        $this->get('/api/v1/payments/pages/onboarding-return')->assertOk()->assertSee('Settings › EzPay')->assertDontSee('powered by Stripe');
        $this->get('/api/v1/payments/pages/elsewhere')->assertNotFound();
    }

    public function test_ach_is_recorded_when_it_settles_not_when_the_session_completes(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $this->stripe->details = ['method' => 'transfer', 'fee_cents' => 100];

        $this->deliver($this->paidSession($invoice, status: 'unpaid'))->assertOk();
        $this->assertCount(0, $this->payments($t));

        $this->deliver($this->paidSession($invoice, 'checkout.session.async_payment_succeeded'))->assertOk();
        $this->assertSame('transfer', $this->payments($t)->sole()->method);
    }

    public function test_an_event_from_another_account_or_unsigned_changes_nothing(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);

        $this->deliver($this->paidSession($invoice, account: 'acct_someone_else'))->assertOk();
        $this->call('POST', '/api/v1/payments/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't=1,v1=bad', 'CONTENT_TYPE' => 'application/json'],
            json_encode($this->paidSession($invoice)))->assertStatus(400);

        $this->assertCount(0, $this->payments($t));
        $this->assertSame('sent', $this->inTenant($t['org'], fn () => $invoice->fresh()->status));
    }

    public function test_a_real_sandbox_refund_records_the_difference_once_and_reopens_the_invoice(): void
    {
        $t = $this->provisionTenant('Alpha');
        $raw = (string) file_get_contents(base_path('tests/Fixtures/stripe/charge.refunded.json'));
        $event = json_decode($raw, true);
        $invoice = $this->sentInvoice($t, $event['account']);
        $this->deliver(['type' => 'checkout.session.completed', 'account' => $event['account'], 'data' => ['object' => [
            'id' => 'cs_x', 'payment_status' => 'paid', 'payment_intent' => $event['data']['object']['payment_intent'], 'amount_total' => 12500,
            'metadata' => ['invoice_id' => $invoice->id],
        ]]])->assertOk();

        // Byte for byte as Stripe sent it, twice.
        foreach ([1, 2] as $_) {
            $time = time();
            $this->call('POST', '/api/v1/payments/stripe/webhook', [], [], [], [
                'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$raw, self::SECRET), 'CONTENT_TYPE' => 'application/json',
            ], $raw)->assertOk();
        }

        $refund = $this->payments($t)->where('kind', 'refund')->sole();
        $this->assertSame(2500, $refund->amount_cents);
        $this->assertSame('sent', $this->inTenant($t['org'], fn () => $invoice->fresh()->status));
        $this->assertSame(2500, $this->inTenant($t['org'], fn () => $invoice->fresh('payments')->dueCents()));
    }

    public function test_a_refund_from_the_invoice_goes_to_stripe_and_is_recorded_once(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $this->deliver($this->paidSession($invoice))->assertOk();
        $charge = $this->payments($t)->sole();
        $as = $this->signedInAs($t['admin']);
        $url = "/api/v1/invoices/{$invoice->id}/payments/{$charge->id}/refund";

        $as->getJson("/api/v1/invoices/{$invoice->id}")->assertJsonPath('data.payments.0.refundable_cents', 12500)
            ->assertJsonPath('data.can_refund_online', true);
        $data = $as->postJson($url, ['amount' => 25])->assertOk()->json('data');
        $this->assertSame(2500, $this->stripe->refunded['pi_alpha_1']);
        $this->assertSame('sent', $data['status']);
        $this->assertSame(10000, $data['payments'][0]['refundable_cents']);

        // Stripe's own charge.refunded for the same refund finds it recorded.
        $this->deliver(['type' => 'charge.refunded', 'account' => 'acct_alpha', 'data' => ['object' => [
            'id' => 'ch_pi_alpha_1', 'payment_intent' => 'pi_alpha_1', 'amount_refunded' => 2500,
        ]]])->assertOk();
        $refund = $this->payments($t)->where('kind', 'refund')->sole();
        $this->assertSame([2500, $t['admin']->id, 'pi_alpha_1'], [$refund->amount_cents, $refund->recorded_by_user_id, $refund->reference]);

        // No more than is left; nothing sent to Stripe when refused.
        $as->postJson($url, ['amount' => 100.01])->assertStatus(422)->assertJsonPath('errors.amount.0', 'At most $100.00 of this payment is left to refund.');
        $this->assertSame(2500, $this->stripe->refunded['pi_alpha_1']);
    }

    public function test_only_an_online_payment_is_refunded_through_stripe_and_only_with_the_edit_tick(): void
    {
        $t = $this->provisionTenant('Alpha');
        $invoice = $this->sentInvoice($t);
        $cash = $this->inTenant($t['org'], fn () => InvoicePayment::query()->create([
            'invoice_id' => $invoice->id, 'kind' => 'charge', 'paid_on' => today(), 'amount_cents' => 5000, 'method' => 'cash',
        ]));
        $this->signedInAs($t['admin'])->postJson("/api/v1/invoices/{$invoice->id}/payments/{$cash->id}/refund", ['amount' => 10])
            ->assertStatus(422)->assertJsonValidationErrors('payment');

        $this->deliver($this->paidSession($invoice))->assertOk();
        $online = $this->payments($t)->firstWhere('provider', 'stripe');
        $this->signedInAs($this->userWithRole($t, 'technician'))
            ->postJson("/api/v1/invoices/{$invoice->id}/payments/{$online->id}/refund", ['amount' => 10])->assertForbidden();
        $this->assertSame([], $this->stripe->refunded);
    }

    public function test_v2_thin_events_on_the_platform_destination_verify_and_refresh_the_account(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_platform_test_only']);
        $t = $this->provisionTenant('Alpha');
        $this->sentInvoice($t, enabled: false);
        $this->stripe->flags = ['charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true];
        $thin = fn (string $type, string $account, string $secret = 'whsec_platform_test_only') => (function () use ($type, $account, $secret) {
            // The shape Stripe sends a v2 destination: no data, only the related object.
            $payload = json_encode(['id' => 'evt_v2', 'object' => 'v2.core.event', 'type' => $type, 'created' => '2026-12-02T13:35:34.000Z',
                'related_object' => ['id' => $account, 'type' => 'v2.core.account', 'url' => "/v2/core/accounts/{$account}"]]);
            $time = time();

            return $this->call('POST', '/api/v1/payments/stripe/webhook', [], [], [], [
                'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, $secret), 'CONTENT_TYPE' => 'application/json',
            ], $payload);
        })();

        $thin('v2.core.event_destination.ping', 'ed_x')->assertOk();
        $thin('v2.core.account[requirements].updated', 'acct_alpha', 'whsec_someone_else')->assertStatus(400);
        $this->assertFalse($this->inTenant($t['org'], fn () => PaymentAccount::query()->sole()->charges_enabled));

        $thin('v2.core.account[requirements].updated', 'acct_alpha')->assertOk();
        $this->assertTrue($this->inTenant($t['org'], fn () => PaymentAccount::query()->sole()->charges_enabled));
        $thin('v2.core.account[configuration.merchant].capability_status_updated', 'acct_unknown')->assertOk();
    }

    public function test_integrations_lists_each_company_in_view_with_its_stripe_state(): void
    {
        $t = $this->provisionTenant('Alpha');
        $other = $this->provisionTenant('Beta');
        $this->sentInvoice($t);
        $this->sentInvoice($other, 'acct_beta');

        $data = $this->signedInAs($t['admin'])->getJson('/api/v1/invoices/payments-accounts')->assertOk()->json('data');
        $this->assertTrue($data['configured']);
        $this->assertTrue($data['may_connect']);
        $this->assertSame([[$t['company']->id, 'acct_alpha', true]],
            array_map(fn ($c) => [$c['company_id'], $c['stripe_account_id'], $c['charges_enabled']], $data['payees']));

        $this->signedInAs($this->userWithRole($t, 'technician'))->getJson('/api/v1/invoices/payments-accounts')->assertForbidden();
        $viewer = $this->userWithRole($t, 'bookkeeper', ['invoices.view']);
        $this->assertFalse($this->signedInAs($viewer)->getJson('/api/v1/invoices/payments-accounts')->assertOk()->json('data.may_connect'));
    }

    public function test_a_branch_is_paid_into_its_own_account_and_the_others_into_the_company(): void
    {
        $t = $this->provisionTenant('Alpha');
        $as = $this->signedInAs($t['admin']);
        $second = $this->inTenant($t['org'], fn () => Franchise::create(['organization_id' => $t['org']->id, 'company_id' => $t['company']->id, 'name' => 'Ohio']));

        // Jose 2026-12-02, "One per branch": the branch connects its own account.
        $own = $as->postJson('/api/v1/invoices/payments-account/onboarding', ['company_id' => $t['company']->id, 'franchise_id' => $second->id])
            ->assertOk()->json('data');
        $this->assertSame([$t['company']->id, $second->id], [$own['company_id'], $own['franchise_id']]);
        $this->assertSame(['organization_id' => $t['org']->id, 'company_id' => $t['company']->id, 'franchise_id' => $second->id], $this->stripe->accountsCreated[0]);
        $as->postJson('/api/v1/invoices/payments-account/onboarding', ['company_id' => $t['company']->id])->assertOk();
        $this->assertCount(2, $this->stripe->accountsCreated);

        // Two branches now: the list names the company, then each branch.
        $payees = $as->getJson('/api/v1/invoices/payments-accounts')->assertOk()->json('data.payees');
        $this->assertSame([[null, 'acct_fake2'], [$t['franchise']->id, null], [$second->id, 'acct_fake1']],
            array_map(fn ($p) => [$p['franchise_id'], $p['stripe_account_id']], $payees));

        // Ohio's invoice pays Ohio's account; the first branch, with none of its own, pays the company's.
        $this->inTenant($t['org'], fn () => PaymentAccount::query()->update(['charges_enabled' => true]));
        foreach ([[$second->id, 'acct_fake1', 'INV-1'], [$t['franchise']->id, 'acct_fake2', 'INV-2']] as [$branch, $account, $number]) {
            $invoice = $this->inTenant($t['org'], fn () => Invoice::query()->create([
                'company_id' => $t['company']->id, 'franchise_id' => $branch, 'number' => $number, 'issued_on' => today(), 'status' => 'sent',
                'currency' => 'USD', 'bill_to_type' => 'customer', 'bill_to_name' => 'Pat', 'subtotal_cents' => 5000, 'total_cents' => 5000,
            ]));
            $this->get($this->inTenant($t['org'], fn () => InvoiceChannels::payLink($invoice)))->assertRedirect();
            $this->assertSame($account, end($this->stripe->sessions)['accountId']);
        }

        // A branch of another company is not this company's to connect.
        $elsewhere = $this->provisionTenant('Beta');
        $as->postJson('/api/v1/invoices/payments-account/onboarding', ['company_id' => $t['company']->id, 'franchise_id' => $elsewhere['franchise']->id])
            ->assertNotFound();
    }

    public function test_connecting_creates_one_standard_account_per_company_and_needs_the_approve_tick(): void
    {
        $t = $this->provisionTenant('Alpha');
        $as = $this->signedInAs($t['admin']);

        $first = $as->postJson('/api/v1/invoices/payments-account/onboarding', ['company_id' => $t['company']->id])->assertOk()->json('data');
        $as->postJson('/api/v1/invoices/payments-account/onboarding', ['company_id' => $t['company']->id])->assertOk();
        $this->assertSame('https://connect.stripe.test/setup/acct_fake1', $first['url']);
        $this->assertCount(1, $this->stripe->accountsCreated);

        $this->stripe->flags = ['charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true];
        $as->getJson('/api/v1/invoices/payments-account?company_id='.$t['company']->id)->assertOk()
            ->assertJsonPath('data.stripe_account_id', 'acct_fake1')->assertJsonPath('data.charges_enabled', true);

        $tech = $this->userWithRole($t, 'technician');
        $this->signedInAs($tech)->postJson('/api/v1/invoices/payments-account/onboarding', ['company_id' => $t['company']->id])->assertForbidden();
    }

    public function test_stripe_setup_gets_the_business_email_never_the_clicking_users(): void
    {
        // Bar 01a23d39: Stripe's setup came prefilled with bar@ezbizi.com.
        $t = $this->provisionTenant('Alpha');
        $as = $this->signedInAs($t['admin']);
        $branch = ['company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id];

        // No business mailbox yet: Stripe asks the owner, it is not given the admin's address.
        $as->postJson('/api/v1/invoices/payments-account/onboarding', ['company_id' => $t['company']->id])->assertOk();
        $this->assertNull($this->stripe->accountEmails[0]);

        // The company's connected mailbox is the business email, for its branches too.
        $this->inTenant($t['org'], fn () => (new Mailbox)->forceFill([
            'organization_id' => $t['org']->id, 'scope_type' => 'company', 'scope_id' => $t['company']->id,
            'address' => 'office@alpha.test', 'display_name' => 'Office', 'provider' => 'imap', 'status' => Mailbox::STATUS_CONNECTED,
            'mail_server' => ['imap_host' => '127.0.0.1', 'imap_port' => 993],
        ])->save());
        $as->postJson('/api/v1/invoices/payments-account/onboarding', $branch)->assertOk();
        $this->assertSame('office@alpha.test', $this->stripe->accountEmails[1]);
        $this->assertNotContains($t['admin']->email, $this->stripe->accountEmails);
    }
}
