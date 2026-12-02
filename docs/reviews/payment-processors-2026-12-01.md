# Payment processing for EzBizi: Stripe, Finix, Helcim or Clover

*Prepared 1 Dec 2026 for Bar. Prices and features were read from each vendor's own pages that day (sources at the end).*

## The question

EzBizi sits between our businesses (A-1 Chimney, each franchise, EverDoors, future tenants) and their customers. Every business has to be paid **into its own bank**. EzBizi is the software, not the merchant. So we need a *platform* processor, not a plain merchant account.

What we need from it:

1. A **Pay link** on EzBizi invoices (card and bank/ACH), sent by email, text or WhatsApp.
2. **Tap to Pay** on the technician's phone (iPhone and Android), with no card reader.
3. **Saved cards** for memberships, and **deposits** on estimates.
4. **Refunds** and **payout reports** that feed Financials.
5. Optionally, an **EzBizi fee** on each payment, as a future revenue line.
6. Low risk to EzBizi: chargebacks and fraud should not land on us.

## Short answer

| | Score (out of 50) | One line |
|---|---|---|
| **Stripe Connect (Standard)** | **46** | Does everything on the list, carries the risk, $0/month to EzBizi, and is already built in EzBizi. |
| Finix | 34 | Cheaper per payment, and EzBizi sets the rates and keeps the difference. But iPhone-only Tap to Pay, no Flutter support, slow sales-gated go-live, and we likely share losses. |
| Helcim | 28 | Low fees, but no EzBizi fee, no Tap to Pay inside our app, and weak payout reporting. |
| Clover | 19 | A point-of-sale company. A 3-year contract, a monthly fee, no EzBizi fee, and no Tap to Pay inside our app. |

**Recommendation: Stripe.** Revisit Finix when our businesses process about **$1M a month in cards** combined. At that volume, setting our own rates starts to earn more than it costs.

## Scorecard (1 = poor, 5 = best)

| What we need | Stripe | Finix | Helcim | Clover |
|---|:-:|:-:|:-:|:-:|
| Each business paid into its own bank, signed up from inside EzBizi | 5 | 5 | 3 | 2 |
| EzBizi can take a fee per payment | 5 | 5 | 1 | 1 |
| Tap to Pay in our app, iPhone and Android | 4 | 2 | 1 | 1 |
| Card + ACH Pay link on invoices | 5 | 4 | 4 | 2 |
| Saved cards / memberships / deposits | 5 | 4 | 4 | 3 |
| Refunds and payout reports | 5 | 5 | 2 | 1 |
| Fits our code (Laravel + Flutter) | 4 | 2 | 2 | 2 |
| Price to the business | 3 | 4 | 4 | 2 |
| Risk to EzBizi (chargebacks, fraud) | 5 | 2 | 5 | 4 |
| Time to go live | 5 | 1 | 2 | 1 |
| **Total** | **46** | **34** | **28** | **19** |

## What a business pays (US list prices)

| Payment | Stripe | Finix | Helcim (under $50K/mo) | Clover (field-service plan) |
|---|---|---|---|---|
| Online card rate | 2.9% + 30¢ | interchange + 0.30% + 15¢ | interchange + 0.50% + 25¢ | 3.5% + 10¢ |
| **$500 invoice paid online by card** | **$14.80** | interchange + $1.65 | interchange + $2.75 | **$17.60** |
| Card in person | 2.7% + 5¢ (+10¢ Tap to Pay) | interchange + 0.30% + 15¢ (+10¢ tap) | interchange + 0.40% + 8¢ (+10¢ tap) | from 2.3% + 10¢ |
| **$2,000 paid by bank (ACH)** | **$5.00** (0.8%, capped at $5) | $10.25 | $8.00 | not listed (needs TeleCheck) |
| Monthly fee | $0 | $2.50 per business (paid by EzBizi) | $0 | $29.95 + hardware, 3-year contract |
| Chargeback | $15 | $30 | $15 (refunded if won) | not listed (reported $20–$50) |
| Saved-card recurring | 0.7% | 0.40% | +0.4% | included |

*Interchange is the card network's own fee, typically about 1.5–2.5% for consumer cards. That range is an estimate, not a vendor figure. So Finix and Helcim usually cost less per card payment, while Stripe's price is flat and predictable.*

## Capability by capability

| Need | Stripe | Finix | Helcim | Clover |
|---|---|---|---|---|
| Model | Each business has its own Stripe account under our platform | Finix is the payment facilitator; EzBizi could become one later | Each business has its own Helcim account; we hold its token | Each business signs its own Clover/Fiserv merchant agreement |
| Sign-up / ID check | Hosted by Stripe | Hosted, "often minutes" | Helcim form, "a day or two" | Credit approval and underwriting |
| Pay link on invoices | Card + ACH | Card, ACH, Apple/Google Pay | Card + ACH | Link expires in 15 min; ACH off by default |
| Tap to Pay inside EzBizi | iPhone + Android | iPhone only | No (only in Helcim's own app) | No (only in Clover's own app) |
| Card readers | M2 $59, S700 $299 | PAX readers | Reader $199, terminal $349 | Clover Go |
| Payout reports for Financials | Per-payout reconciliation | Yes | Batches only | Endpoint discontinued |
| EzBizi fee per payment | Yes, any amount | Yes, EzBizi sets the whole rate | No (undisclosed revenue share only) | No |
| Who carries losses | Stripe and the business | Not public; reportedly per contract | The business | The business |

## The two real options

**A: Stripe Connect, Standard (recommended).**
- Each business signs up with Stripe from Settings › Invoicing. The money lands in its own bank.
- $0 a month to EzBizi. Stripe charges the business and carries the losses.
- The invoice Pay link is already built and tested in Stripe's sandbox. It only needs the EzBizi Stripe account activated.
- Tap to Pay works on iPhone and Android.
- Housecall Pro and Jobber use Stripe.

**B: Finix, with EzBizi setting the rates.**
- EzBizi earns the difference between Finix's cost and the rate it charges each business.
- Finix charges EzBizi $5 per business onboarded, $2.50 a month per active business, and $30 per dispute. Losses are likely shared with EzBizi.
- Tap to Pay is iPhone only, there is no Flutter SDK, and its PHP library is abandoned. Payments would be rebuilt from scratch.
- Going live requires Finix sales approval.
- Contractor Plus (57,000 contractors) uses it.

## Things to know either way

- **Workiz Pay now runs on Adyen.** Existing Workiz users have to sign up again, so A-1 re-registers whichever we choose.
- Nothing carries over automatically. Saved cards move only if Workiz or Adyen releases them through a processor-to-processor import, which is not confirmed. Otherwise customers save their card again on their next payment.
- Housecall Pro and Jobber use Stripe. ServiceTitan uses its own partner processors. None of them use Clover or Helcim natively.

## Questions for you, Bar

1. Is the flat, predictable Stripe price acceptable for our businesses? Or is the lower interchange-plus price of Finix or Helcim worth the trade-offs?
2. Do we want EzBizi to earn a fee on payments? Only Stripe and Finix allow it.
3. How important is Tap to Pay on **Android** phones for our technicians? Only Stripe has it inside our app.
4. Are we comfortable with EzBizi possibly sharing chargeback and fraud losses (Finix), or should that stay with the processor and the business (Stripe)?

## Sources (read 1 Dec 2026)

- Stripe: [pricing](https://stripe.com/pricing), [Connect pricing](https://stripe.com/connect/pricing), [fees and losses](https://docs.stripe.com/connect/accounts-v2/connected-account-configuration), [Tap to Pay Android](https://docs.stripe.com/terminal/payments/setup-reader/tap-to-pay?platform=android), [card import](https://docs.stripe.com/get-started/data-migrations/pan-import)
- Finix: [platform pricing](https://finix.com/pricing/platforms), [Tap to Pay iPhone](https://docs.finix.com/ios/tap-to-pay), [fee profiles](https://docs.finix.com/guides/platform-payments/monetizing-payments/merchant-fee-profiles), [PHP library](https://packagist.org/packages/finix/), [Contractor Plus](https://finix.com/customers/building-a-modern-payment-engine-for-field-services)
- Helcim: [pricing](https://www.helcim.com/pricing/), [integration partners](https://devdocs.helcim.com/docs/integration-partner-program), [revenue share](https://devdocs.helcim.com/docs/programmatic-revenue-share), [Tap to Pay](https://www.helcim.com/tap-to-pay-on-iphone/), [Workiz extension](https://www.helcim.com/extensions/workiz/)
- Clover: [field-service pricing](https://www.clover.com/pricing/home-field-services), [ecommerce FAQs](https://docs.clover.com/dev/docs/ecommerce-faqs), [Android SDK FAQs](https://docs.clover.com/dev/docs/android-sdk-faqs), [app monetization](https://docs.clover.com/dev/docs/monetizing-your-apps.md)
- Others: [Workiz Pay on Adyen](https://help.workiz.com/hc/en-us/articles/47604035351441-Upgrading-to-the-new-Workiz-Pay), [Housecall Pro on Stripe](https://help.housecallpro.com/en/articles/362340-do-i-have-to-use-stripe-to-process-credit-cards), [Jobber on Stripe](https://stripe.com/customers/jobber-ttpoi)
