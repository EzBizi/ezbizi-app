# Stripe go-live and Workiz Pay exit (2026-12-01)

Owner: **EzBizi - Money**. Jose, 2026-12-01: *"We will be going with Stripe"* and *"the idea
is to get rid of workiz"*. The research is in `reports/Payment processors for EzBizi.md` and
`docs/superpowers/specs/2026-11-06-payments-processor-research.md`.

Jose's approval, relayed by the desk on 2026-12-01: once **he** has activated the platform
account, Money may set up the live Connect settings and the two webhooks, put the keys on the
box, and run one $1 payment on his own record and refund it. Money never types his SSN, date
of birth or bank details. Jose fills in A-1's Stripe signup himself.

## Connected accounts: Accounts v2, not the legacy "Standard" type

`StripeGateway::createConnectedAccount` creates connected accounts through Accounts v2 with:
- `dashboard: full`
- `defaults.responsibilities` set to `fees_collector: stripe` and `losses_collector: stripe`

The sandbox was measured on 2026-12-01 with stripe-php v22.1. Account `acct_1UhxaXRmexwiQBSq`
reads back `controller: {fees.payer: account, losses.payments: stripe, stripe_dashboard: full}`.
That is the controller-property setup Stripe recommends now that Standard, Express and Custom
are deprecated. EzBizi pays $0 a month and carries no losses.

## 1. Go-live: what remains before the first live payment

| # | Who | Step |
|---|---|---|
| 1 | **Jose (only he can)** | Activate the EzBizi LLC platform account in the Stripe Dashboard (owner SSN, date of birth, payout bank). |
| 2 | **Jose (only he can)** | Sign in once at developer.apple.com as development@ezbizi.com (password + 2FA) so Money can file the Tap to Pay request (§3). |
| 3 | Money | Live Connect platform settings: platform profile (SaaS, field service), branding (EzBizi logo, colour), onboarding return URLs. |
| 4 | Money | Live webhooks to `https://app.ezbizi.com/api/v1/payments/stripe/webhook`: one with **connect=true** (`checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `charge.refunded`, `charge.dispute.*`, `payout.paid`) and one with **connect=false** (v2 account events). |
| 5 | Money | Put `STRIPE_SECRET`, `STRIPE_CONNECT_WEBHOOK_SECRET` and `STRIPE_WEBHOOK_SECRET` in `/var/www/ezbizi/.env`, run `config:cache`, and read the values back through the app. |
| 6 | **Jose (A-1's owner)** | Settings › Invoicing › For: A-1 Chimney › **Connect Stripe**, then complete Stripe's hosted form (owner SSN, A-1's bank). Money sends the desk the exact screen when step 5 is done. |
| 7 | Money | One real $1 invoice on Jose's own customer record, paid by card through the Pay link, then refunded from the invoice. This starts A-1's first-payout clock (7–14 days). |

## 2. Workiz Pay exit (the report's 7 steps; money never stops)

`SyncWorkizWebPayments` keeps copying Workiz payments into EzBizi's ledger throughout.

| Step | Action | Who collects |
|---|---|---|
| 1 | Platform activated; Apple development entitlement requested the same day | Workiz Pay |
| 2 | Each business onboards in EzBizi (Go-live 6–7); one small real payment starts its payout clock | Workiz Pay |
| 3 | The business asks Workiz/Adyen for a card-data export to Stripe (§4 draft) | Workiz Pay |
| 4 | New invoices carry EzBizi Pay links; old Workiz links stay live until paid | Both, split by invoice date |
| 5 | Technicians switch to Tap to Pay in EzBizi once the distribution entitlement is approved; a $59 Stripe M2 reader covers any gap | EzBizi in the field, Workiz for old links |
| 6 | Imported cards mapped to customers; each membership's next charge runs in EzBizi the day after its last Workiz charge; customers whose card did not arrive get a save-card link | EzBizi |
| 7 | Refunds and disputes on Workiz-era payments are handled in Workiz Pay until none remain (~120-day chargeback window), then the account closes | EzBizi only |

Other tenants follow the same order from step 2, with one Stripe account per legal payee.
Before step 2, check in A-1's data whether its branches are separate legal entities with their
own banks. A payee is per company today.

## 3. Apple Tap to Pay on iPhone: entitlement request (ready to file)

Form: https://developer.apple.com/contact/request/tap-to-pay-on-iphone/. It needs the Apple
Developer sign-in (Go-live 2). Answers:

- **Team:** EzBizi, team ID `2CMZQR34RL`. **App:** EzBizi, bundle `com.ezbizi.app` (App Store id 6805979795).
- **Payment service provider:** Stripe (Stripe Terminal SDK, Tap to Pay on iPhone).
- **Use:** EzBizi is field-service software (chimney, HVAC and home-service companies). Technicians take a customer's contactless card or wallet payment for a job's invoice on their own iPhone at the customer's home. The money settles to that business's own Stripe account.
- **Merchants:** businesses using EzBizi, each with its own Stripe connected account. First: A-1 Chimney (~10 branches, US).
- **Countries:** United States.
- **Expected launch:** as soon as the distribution entitlement is approved; development entitlement first, for internal testing.

Open: whether one entitlement on EzBizi's account covers every business. Stripe's doc does not
say. Jobber and Housecall Pro ship one app for all their merchants. Confirm with Apple when
filing.

## 4. Card-data export request from A-1 to Workiz/Adyen (draft, NOT sent)

This goes out only with Jose's approval, from A-1's own address, after A-1's live Stripe
account exists. Stripe's process (https://docs.stripe.com/get-started/data-migrations/pan-import):
A-1 opens a data-import request from **its own** Stripe account. Stripe then gives the
destination details, which A-1 forwards to Workiz. The old processor sends the encrypted file
directly to Stripe, and Stripe imports it in about 10 business days and returns a mapping file.

> **To:** Workiz Support (support@workiz.com) — please forward to Workiz Pay / Adyen
> **From:** A-1 Chimney (account owner)
> **Subject:** Request: PCI card-data export of A-1 Chimney's saved customer cards to Stripe
>
> Hello,
>
> A-1 Chimney is moving card processing to our own Stripe account. Please arrange a secure,
> PCI-compliant export of the payment cards saved for A-1 Chimney's customers in Workiz Pay,
> sent directly to Stripe through Stripe's card-data import process. Our Stripe data-import
> request number and Stripe's transfer instructions are: **[from Stripe, after the request is filed]**.
>
> - Workiz account: **[A-1 Workiz account / company name and ID]**
> - Scope: every active saved card for our customers, with cardholder name, card number,
>   expiry date and billing address, and your customer and card IDs so we can match them.
>   CVCs are not needed.
> - Transfer: only processor-to-processor, encrypted, directly to Stripe. Please do not send
>   card data to us.
> - Please also send us (not Stripe) a list of the matching Workiz customer IDs with the last 4
>   digits and expiry of each exported card, so we can confirm the import.
>
> Workiz Pay stays active on our account until the move is finished, so please do not close
> or change it. Please tell us the expected date of the export.
>
> Thank you,
> **[Name], A-1 Chimney**

## 5. Questions for Stripe support (once the live account exists; no sales call)

1. Can a card-data import land directly on each business's connected account? Direct charges
   need the cards there, not on the platform.
2. What is the minimum Terminal SDK version enforced for Tap to Pay on iPhone and Android?
   `mek_stripe_terminal` wraps 4.6.0, while the docs reference 6.1.0. This decides between the
   plugin, a fork, or our own platform channels.
3. Is Instant Payouts on connected accounts 1% (Connect pricing page) or 1.5% (pricing page)?
   EzBizi does not plan to use it.

## 6. Build order (each piece to the desk as a SHA)

1. Pay links: done (1202579df, fixed d8159adb0).
2. Refunds from the invoice: in progress.
3. Disputes and payouts into Financials: a dispute alert on the invoice; `payout.paid` fills `payout_id`; Stripe fees shown.
4. v2 account events on the connect=false endpoint.
5. Deposits on estimates: a real charge, never a hold. Card-present holds last only 2 days on Mastercard, Amex and Discover.
6. Saved cards and memberships: off-session charges run by EzBizi's scheduler, so no 0.7% Billing fee.
7. Tap to Pay: spike `mek_stripe_terminal` on a real Android 13+ phone, then decide plugin, fork, or native channels on SDK 6.x.
8. Mirror EzBizi payments onto Workiz jobs until Workiz is gone.
