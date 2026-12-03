{{--
    EzPay's Pay page (Jose, 2026-12-03): what the business offers before
    Stripe Checkout — a tip, bank transfer, pay over time, and the card fee
    with the law's terms. Plain HTML: it posts back to the same signed link.
    Same frame as payments/page; everything is escaped by Blade.
--}}
@php($money = fn (int $c) => '$'.number_format($c / 100, 2))
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="robots" content="noindex">
<title>Pay {{ $number }}</title>
<style>
*{box-sizing:border-box}
body{margin:0;padding:24px 12px;background:#F5F8FA;color:#1D2A33;font:15px/1.55 -apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
main{max-width:520px;margin:0 auto}
.band{background:#fff;border:1px solid #E3E9EC;border-bottom:3px solid #0E9F8E;border-radius:12px 12px 0 0;padding:14px 18px;display:flex;align-items:center;gap:10px}
.band b{font-size:18px;font-weight:800;color:#060808}
.via{margin-left:auto;font-size:11px;color:#5B6672;white-space:nowrap}
.via b{font-size:11px;color:#0E9F8E}
form{background:#fff;border:1px solid #E3E9EC;border-top:0;border-radius:0 0 12px 12px;padding:18px;display:flex;flex-direction:column;gap:14px}
h1{margin:0;font-size:19px;color:#060808}
.amount{font-size:26px;font-weight:800;color:#060808}
fieldset{border:1px solid #E3E9EC;border-radius:10px;padding:10px 12px;margin:0;display:flex;flex-direction:column;gap:8px}
legend{font-weight:700;padding:0 4px}
label{display:flex;gap:8px;align-items:flex-start;cursor:pointer}
label small{display:block;color:#5B6672}
.tips{flex-direction:row;flex-wrap:wrap}
.tips label{border:1px solid #E3E9EC;border-radius:8px;padding:6px 10px}
input[type=number]{width:110px;padding:6px 8px;border:1px solid #C9D3D9;border-radius:6px;font:inherit}
button{background:#0E9F8E;color:#fff;border:0;border-radius:8px;padding:12px 16px;font:inherit;font-weight:700;cursor:pointer}
.foot{font-size:12px;color:#5B6672;text-align:center}
</style>
</head>
<body>
<main>
    <div class="band"><b>{{ $business ?? 'EzBizi' }}</b><span class="via">Pay with <b>EzPay</b></span></div>
    <form method="post" action="{{ $action }}">
        <div>
            <h1>Invoice {{ $number }}</h1>
            <div class="amount">{{ $money($due) }}</div>
        </div>

        @if($offer['tips'] !== [])
            <fieldset class="tips">
                <legend>Add a tip for your technician</legend>
                <label><input type="radio" name="tip" value="0" checked> No tip</label>
                @foreach($offer['tips'] as $percent)
                    @php($cents = (int) round($due * $percent / 100))
                    <label><input type="radio" name="tip" value="{{ number_format($cents / 100, 2, '.', '') }}"> {{ $percent }}% ({{ $money($cents) }})</label>
                @endforeach
            </fieldset>
        @endif

        <fieldset>
            <legend>How would you like to pay?</legend>
            <label><input type="radio" name="method" value="card" checked>
                <span>Card, Apple Pay or Google Pay
                    @if($offer['card_fee_percent'] > 0)
                        <small>A {{ rtrim(rtrim(number_format($offer['card_fee_percent'], 2), '0'), '.') }}% card fee ({{ $money((int) round($due * $offer['card_fee_percent'] / 100)) }}) is added for credit cards. Pay by debit or prepaid card and it comes straight back.</small>
                    @endif
                </span></label>
            @if($offer['ach'])
                <label><input type="radio" name="method" value="bank">
                    <span>Bank transfer<small>No fee. It takes about 4 business days to clear.</small></span></label>
            @endif
            @if($offer['later'])
                <label><input type="radio" name="method" value="later">
                    <span>Pay over time with Affirm or Klarna<small>Subject to their approval.</small></span></label>
            @endif
        </fieldset>

        <button type="submit">Continue to payment</button>
        <div class="foot">Pay with <b style="color:#0E9F8E">EzPay</b> · powered by Stripe</div>
    </form>
</main>
</body>
</html>
