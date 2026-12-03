<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Privacy\RetentionPolicy;
use App\Support\Privacy\StatesRetention;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Stripe connected account: where a company's, or one branch's, invoice
 * payments land. A branch without its own row is paid into its company's.
 */
class PaymentAccount extends Model implements StatesRetention
{
    use BelongsToTenant;
    use HasUuids;

    public static function retention(): RetentionPolicy
    {
        return RetentionPolicy::withParent('One row per company or branch naming its Stripe account; deleted with it.');
    }

    protected $fillable = [
        'organization_id', 'company_id', 'franchise_id', 'stripe_account_id', 'terminal_location_id',
        'charges_enabled', 'payouts_enabled', 'details_submitted',
    ];

    protected function casts(): array
    {
        return [
            'charges_enabled' => 'boolean',
            'payouts_enabled' => 'boolean',
            'details_submitted' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** The account a place is paid into: the branch's own, else its company's. */
    public static function payeeFor(?string $companyId, ?string $franchiseId): ?self
    {
        if ($companyId === null) {
            return null;
        }

        return ($franchiseId === null ? null : self::query()->where('company_id', $companyId)->where('franchise_id', $franchiseId)->first())
            ?? self::query()->where('company_id', $companyId)->whereNull('franchise_id')->first();
    }

    /** Exactly this place's own row, no fallback: what onboarding creates or resumes. */
    public static function ownedBy(string $companyId, ?string $franchiseId): ?self
    {
        return self::query()->where('company_id', $companyId)->where('franchise_id', $franchiseId)->first();
    }

    /** Stripe's three flags, as the status endpoint and the webhook both write them. */
    public function absorb(array $flags): void
    {
        $this->forceFill([
            'charges_enabled' => (bool) ($flags['charges_enabled'] ?? false),
            'payouts_enabled' => (bool) ($flags['payouts_enabled'] ?? false),
            'details_submitted' => (bool) ($flags['details_submitted'] ?? false),
        ]);
    }

    public function present(): array
    {
        return [
            'company_id' => $this->company_id,
            'franchise_id' => $this->franchise_id,
            'stripe_account_id' => $this->stripe_account_id,
            'charges_enabled' => $this->charges_enabled,
            'payouts_enabled' => $this->payouts_enabled,
            'details_submitted' => $this->details_submitted,
        ];
    }
}
