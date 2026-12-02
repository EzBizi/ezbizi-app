<?php

namespace App\Support\Phone;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\Organization;
use App\Models\PhoneNumber;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;

/**
 * The line a business's automatic texts go from (Jose, 2026-12-02: from A-1's
 * toll-free texting number, never a person's line). The "Texting line" setting
 * (phone.texting_line) for the branch, company or organization; when unset,
 * the only cleared line in reach, else the only cleared toll-free one. Never a
 * pick among several: the sender skips and says why. Before this, the first cleared company line won, unordered:
 * Ana's, for 2,885 A-1 texts since 11-01.
 */
final class TextingLine
{
    public const UNSET = 'No texting line is set for this company (Settings › Phone › Texting line), so nothing was sent.';

    public static function for(?string $franchiseId, ?string $companyId): ?PhoneNumber
    {
        $franchise = $franchiseId === null ? null : Franchise::query()->find($franchiseId);
        $companyId ??= $franchise?->company_id;
        $scope = $franchise ?? ($companyId === null ? null : Company::query()->find($companyId))
            ?? Organization::query()->find(app(TenantContext::class)->idOrFail());

        $cleared = PhoneNumber::query()->where('sms_outbound_allowed', true)->get();
        $chosen = self::digits((string) app(SettingsResolver::class)->get('phone.texting_line', $scope));
        if ($chosen !== '') {
            return $cleared->first(fn (PhoneNumber $n) => self::digits($n->e164) === $chosen);
        }

        $inReach = $cleared->filter(fn (PhoneNumber $n) => $n->scope_type === PhoneNumber::SCOPE_ORGANIZATION
            || ($n->scope_type === PhoneNumber::SCOPE_COMPANY && $n->scope_id === $companyId)
            || ($n->scope_type === PhoneNumber::SCOPE_FRANCHISE && $franchiseId !== null && $n->scope_id === $franchiseId));
        if ($inReach->count() === 1) {
            return $inReach->first();
        }
        $tollFree = $inReach->filter(fn (PhoneNumber $n) => preg_match('/^8(00|33|44|55|66|77|88)/', self::digits($n->e164)) === 1);

        return $tollFree->count() === 1 ? $tollFree->first() : null;
    }

    private static function digits(?string $phone): string
    {
        return substr(preg_replace('/\D/', '', (string) $phone) ?? '', -10);
    }
}
