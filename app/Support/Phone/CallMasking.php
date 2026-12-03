<?php

namespace App\Support\Phone;

use App\Models\Job;
use App\Models\Lead;
use App\Models\PhoneConnection;
use App\Models\PhoneNumber;
use App\Models\User;
use Twilio\TwiML\VoiceResponse;

/**
 * Call masking (Eve, EzAI 01a23ca9, 12-03).
 *
 * A masked technician never sees a customer's number. They ring the
 * account's masking line and key the job's 3-digit extension; we dial the
 * customer showing the masking line. A customer ringing the masking line back
 * reaches the technician on their open job.
 *
 * Recording, when the account turns it on, is Twilio's: streamed for
 * playback, never copied to EzBizi (Jose 10-27).
 *
 * ponytail: matching scans the masked people and recent masked jobs in PHP;
 * an indexed e164 column on users/customers when an account outgrows that.
 */
final class CallMasking
{
    /** How long a job keeps its extension, counted from its last change. */
    public const DAYS = 30;

    /** Read aloud before a recorded masked call unless the account wrote its own. */
    public const DISCLAIMER = 'Calls may be recorded for quality assurance.';

    /** TwiML for a call to a masking line, or null when this line is not one. */
    public static function inbound(PhoneNumber $line, string $from, ?string $digits, bool $gathered, string $actionUrl, ?string $recordingCallback = null): ?string
    {
        $connection = $line->connection()->first();
        if (! $connection instanceof PhoneConnection || $connection->masking_number_id !== $line->id) {
            return null;
        }

        $caller = Lead::e164($from);
        $tech = self::techCalling($connection, $caller);
        $response = new VoiceResponse;

        if ($tech !== null) {
            if ($gathered && $digits !== null && $digits !== '') {
                $job = Job::query()->where('mask_extension', $digits)
                    ->where('updated_at', '>=', now()->subDays(self::DAYS))->latest('updated_at')->first();
                $to = Lead::e164($job?->customer?->phone);
                if ($to !== null && str_starts_with($to, '+')) {
                    self::dial($response, $connection, $line, $to, $recordingCallback);

                    return (string) $response;
                }
                $response->say('That extension was not found.');
            }
            $gather = $response->gather(['numDigits' => 3, 'action' => $actionUrl, 'method' => 'POST', 'timeout' => 8]);
            $gather->say('Enter the three digit job extension.');
            $response->say('Goodbye.');

            return (string) $response;
        }

        // The customer calling back: the technician on their open masked job.
        $techPhone = self::techForCustomer($connection, $caller);
        if ($techPhone !== null) {
            self::dial($response, $connection, $line, $techPhone, $recordingCallback);

            return (string) $response;
        }

        return null;
    }

    /** The job's extension, made on first use: 100–999, unused among live ones. */
    public static function extensionFor(Job $job): string
    {
        if ($job->mask_extension !== null && $job->updated_at >= now()->subDays(self::DAYS)) {
            return (string) $job->mask_extension;
        }

        $taken = Job::query()->whereNotNull('mask_extension')
            ->where('updated_at', '>=', now()->subDays(self::DAYS))->pluck('mask_extension')->all();
        $free = array_values(array_diff(array_map('strval', range(100, 999)), $taken));
        // ponytail: 900 live extensions per organization; widen to 4 digits past that.
        $ext = $free === [] ? (string) random_int(100, 999) : $free[array_rand($free)];
        $job->forceFill(['mask_extension' => $ext])->save();

        return $ext;
    }

    /** Whether this person's jobs hide the customer's number. */
    public static function masks(User $user): bool
    {
        return PhoneConnection::query()->whereNotNull('masking_number_id')->get()
            ->contains(fn (PhoneConnection $c) => in_array($user->id, (array) $c->masking_user_ids, true));
    }

    /** The signed-in person's masking line, or null when they are not masked. */
    public static function lineForViewer(): ?PhoneNumber
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }

        // Once per request, for a list's many rows.
        $attributes = request()->attributes;
        $key = 'call-masking-line:'.$user->id;
        if (! $attributes->has($key)) {
            $attributes->set($key, self::lineFor($user));
        }

        return $attributes->get($key);
    }

    /** The masking line a masked person calls from, or null. */
    public static function lineFor(User $user): ?PhoneNumber
    {
        $connection = PhoneConnection::query()->whereNotNull('masking_number_id')->get()
            ->first(fn (PhoneConnection $c) => in_array($user->id, (array) $c->masking_user_ids, true));

        return $connection === null ? null : PhoneNumber::query()->find($connection->masking_number_id);
    }

    private static function techCalling(PhoneConnection $connection, ?string $caller): ?User
    {
        if ($caller === null) {
            return null;
        }

        return User::query()->whereIn('id', (array) $connection->masking_user_ids)->get()
            ->first(fn (User $u) => Lead::e164($u->phone) === $caller);
    }

    private static function techForCustomer(PhoneConnection $connection, ?string $caller): ?string
    {
        if ($caller === null) {
            return null;
        }
        $masked = (array) $connection->masking_user_ids;

        foreach (Job::query()->whereNotNull('mask_extension')->where('updated_at', '>=', now()->subDays(self::DAYS))
            ->with('customer')->latest('updated_at')->limit(500)->get() as $job) {
            if (Lead::e164($job->customer?->phone) !== $caller) {
                continue;
            }
            $techId = $job->technician_user_id;
            if ($techId === null || ! in_array($techId, $masked, true)) {
                continue;
            }
            $phone = Lead::e164(User::query()->whereKey($techId)->value('phone'));
            if ($phone !== null && str_starts_with($phone, '+')) {
                return $phone;
            }
        }

        return null;
    }

    private static function dial(VoiceResponse $response, PhoneConnection $connection, PhoneNumber $line, string $to, ?string $recordingCallback): void
    {
        $attributes = ['callerId' => $line->e164, 'timeout' => 30];
        if ($connection->masking_record) {
            $response->say($connection->masking_disclaimer ?: self::DISCLAIMER);
            $attributes['record'] = 'record-from-answer-dual';
            // Links the Twilio-held recording to the call row for playback.
            if ($recordingCallback !== null) {
                $attributes['recordingStatusCallback'] = $recordingCallback;
            }
        }
        $response->dial($to, $attributes);
    }
}
