<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Api\Controller;
use App\Models\Customer;
use App\Models\Job;
use App\Models\PhoneMessage;
use App\Models\PhoneNumber;
use App\Support\Phone\SmsConsent;
use App\Support\Phone\TwilioGateway;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * EzClient sign-in (Jose, 2026-12-02: "no login required"): no password. The
 * customer types their phone, gets a six-digit code by text from the company
 * they booked, and trades it for a 30-day token naming that phone. One person
 * is one customer per branch (§5.2), so the token shows every customer row the
 * number owns. Same answer whether or not the number is known.
 */
class ClientSignInController extends Controller
{
    private const CODE_MINUTES = 10;

    private const TRIES = 5;

    private const DAYS = 30;

    public function code(Request $request, TwilioGateway $twilio): JsonResponse
    {
        $digits = self::digits((string) $request->validate(['phone' => 'required|string|max:32'])['phone']);
        abort_if($digits === null, 422, 'Enter a 10-digit phone number.');

        $customer = self::customers($digits)->sortByDesc('updated_at')->first();
        if ($customer !== null && Cache::add('client-code-sent:'.$digits, 1, 60)) {
            $code = (string) random_int(100000, 999999);
            Cache::put('client-code:'.$digits, ['hash' => hash('sha256', $code), 'tries' => 0], now()->addMinutes(self::CODE_MINUTES));
            self::text($twilio, $customer, '+1'.$digits, $code);
        }

        return response()->json(['data' => ['sent' => true]], 202);
    }

    public function verify(Request $request): JsonResponse
    {
        $in = $request->validate(['phone' => 'required|string|max:32', 'code' => 'required|digits:6']);
        $digits = self::digits($in['phone']);
        $key = 'client-code:'.$digits;
        $row = $digits === null ? null : Cache::get($key);
        if ($row === null || $row['tries'] >= self::TRIES) {
            abort(422, 'That code has expired. Ask for a new one.');
        }
        if (! hash_equals($row['hash'], hash('sha256', $in['code']))) {
            Cache::put($key, ['hash' => $row['hash'], 'tries' => $row['tries'] + 1], now()->addMinutes(self::CODE_MINUTES));
            abort(422, 'That code is not right.');
        }
        Cache::forget($key);

        return response()->json(['data' => ['token' => self::token($digits)]]);
    }

    /** Everything the signed-in phone owns: each customer row, branded, with its jobs. */
    public function me(Request $request): JsonResponse
    {
        $digits = self::phoneOf((string) $request->bearerToken());
        abort_if($digits === null, 401);

        $out = self::customers($digits)->map(fn (Customer $c) => app(TenantContext::class)->run($c->organization, function () use ($c) {
            $jobs = Job::query()->with('franchise.company')->where('customer_id', $c->id)
                ->orderByDesc(\DB::raw('COALESCE(scheduled_for, created_at)'))->limit(50)->get();

            return [
                'brand' => $jobs->first()?->franchise?->company?->name ?? $c->owningFranchise?->company?->name ?? $c->owningFranchise?->name,
                'first_name' => strtok((string) $c->name, ' ') ?: null,
                'jobs' => $jobs->map(fn (Job $j) => [
                    'id' => $j->id, 'number' => $j->number, 'title' => $j->title,
                    'status' => Job::labelFor((string) $j->status, $j->franchise ?? $j),
                    'scheduled_for' => $j->scheduled_for?->toIso8601String(),
                ])->values(),
            ];
        }))->values();

        return response()->json(['data' => $out]);
    }

    private static function digits(string $phone): ?string
    {
        $d = substr(preg_replace('/\D/', '', $phone), -10);

        return strlen($d) === 10 ? $d : null;
    }

    /** @return Collection<int, Customer> every customer row in every organization with this number. */
    private static function customers(string $digits): Collection
    {
        // ponytail: REGEXP scan of customers.phone; add a phone_digits column + index if this gets slow.
        return Customer::query()->withoutGlobalScopes()->whereNotNull('phone')
            ->whereRaw("RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = ?", [$digits])->get();
    }

    public static function token(string $digits): string
    {
        $body = $digits.'.'.now()->addDays(self::DAYS)->timestamp;

        return $body.'.'.hash_hmac('sha256', 'ezclient|'.$body, (string) config('app.key'));
    }

    public static function phoneOf(string $token): ?string
    {
        $p = explode('.', $token);

        return count($p) === 3 && hash_equals(hash_hmac('sha256', 'ezclient|'.$p[0].'.'.$p[1], (string) config('app.key')), $p[2])
            && ctype_digit($p[1]) && (int) $p[1] >= now()->timestamp ? $p[0] : null;
    }

    /** The code goes from the booking company's own cleared texting line (transactional, A2P customer care). */
    private static function text(TwilioGateway $twilio, Customer $customer, string $to, string $code): void
    {
        app(TenantContext::class)->run($customer->organization, function () use ($twilio, $customer, $to, $code) {
            $f = $customer->owningFranchise;
            $cleared = PhoneNumber::query()->where('sms_outbound_allowed', true)->get();
            $number = $cleared->first(fn ($n) => $n->scope_type === PhoneNumber::SCOPE_FRANCHISE && $n->scope_id === $f?->id)
                ?? $cleared->first(fn ($n) => $n->scope_type === PhoneNumber::SCOPE_COMPANY && $n->scope_id === $f?->company_id)
                ?? $cleared->first(fn ($n) => $n->scope_type === PhoneNumber::SCOPE_ORGANIZATION);
            $connection = $number?->connection;
            $brand = $f?->company?->name ?? $f?->name ?? 'Your service company';
            $body = $connection === null ? null : SmsConsent::prepare($connection, $to, "{$brand}: your sign-in code is {$code}. It works for 10 minutes.", true);
            if ($body === null) {
                return;
            }
            try {
                $sent = $twilio->sendMessage($connection, (string) $number->e164, $to, $body, $number->account_sid);
                PhoneMessage::query()->create(['connection_id' => $connection->id, 'number_id' => $number->id, 'twilio_sid' => $sent['sid'] ?? null,
                    'direction' => PhoneMessage::DIRECTION_OUTBOUND, 'from_e164' => (string) $number->e164, 'to_e164' => $to, 'body' => $body]);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
