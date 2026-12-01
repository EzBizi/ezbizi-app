<?php

namespace App\Support\Reports;

use App\Models\Company;
use App\Models\Franchise;
use App\Support\Scoping\ViewScope;
use App\Support\Settings\SettingRegistry;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;

/**
 * What the signed-in reader's current view covers, for Reports (Jose,
 * 2026-10-19: "im on everdoors and it's showing all the a-1chimney info"). A
 * company view sees that company's branches, a branch view that branch; the
 * organization view, and a run with nobody signed in (scheduled texts), sees
 * everything.
 */
final class ReportView
{
    /**
     * The organization's own time zone, where a report's days start and end
     * (Jose, 2026-11-04: "Yesterday" held the evening before, cut at UTC
     * midnight). The app's zone only with nobody signed in or none set.
     */
    /** reports.scoring_min_calls (Settings). */
    public static function minCalls(): int
    {
        return max(1, (int) self::setting('reports.scoring_min_calls'));
    }

    /**
     * reports.call_lookback_days (Settings). A booking can be entered AFTER
     * the appointment, so the window reaches back: across nine accounts six
     * jobs had an appointment before their booking, the worst by 13 days.
     */
    public static function lookbackDays(): int
    {
        return max(1, (int) self::setting('reports.call_lookback_days'));
    }

    /** A setting for the tenant in hand, or the signed-in reader's; its default with neither. */
    private static function setting(string $key): mixed
    {
        $org = app(TenantContext::class)->get() ?? auth()->user()?->organization;

        return $org === null
            ? app(SettingRegistry::class)->getOrFail($key)->default
            : app(SettingsResolver::class)->get($key, $org);
    }

    /** reports.show_without_duplicates (Settings), as the view reads it. */
    public static function showUnique(): bool
    {
        return self::anyCompany('reports.show_without_duplicates');
    }

    /**
     * A company setting as the view reads it: on while any company in view has
     * it on, so a company view reads its own and the organization view every
     * company (Jose 12-01: Without duplicates off for EverDoors alone).
     */
    public static function anyCompany(string $key): bool
    {
        $ids = self::view()?->companyIdsInView();
        $companies = Company::query()->when($ids !== null, fn ($q) => $q->whereKey($ids))->get();
        $resolver = app(SettingsResolver::class);

        return $companies->isEmpty()
            ? (bool) self::setting($key)
            : $companies->contains(fn (Company $c) => (bool) $resolver->get($key, $c));
    }

    public static function zone(): string
    {
        $org = auth()->user()?->organization;

        return (string) (($org === null ? null : app(SettingsResolver::class)->get('timezone', $org)) ?: config('app.timezone'));
    }

    /** @return list<string>|null the branches in view; null is the whole organization */
    public static function franchiseIds(): ?array
    {
        $view = self::view();

        return $view === null || $view->isOrganization() ? null : array_values($view->franchiseIds());
    }

    /** The branch in view when the view is one branch; null for a company or the organization. */
    public static function branch(): ?string
    {
        $view = self::view();

        return $view?->type === ViewScope::FRANCHISE ? $view->id : null;
    }

    /**
     * Narrows a query to the branches in view, and to none when the view holds
     * none: `->when(franchiseIds(), ...)` skipped an empty list and read every
     * branch (audit 2026-11-27). Inside `->where(fn ...)`, which drops it when
     * nothing was added.
     */
    public static function whereInView($query, string $column)
    {
        $ids = self::franchiseIds();

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    /**
     * whereInView for leads: the branches in view, and in a company view also
     * the company's leads with no branch - the rule the Leads list keeps
     * (LeadsController::scopeToReader), so a report and the list count the
     * same leads. A branch view never takes in its company's branchless leads
     * (desk 2026-11-30: Dispatch read Everdoors W 60 against Leads' 214).
     */
    public static function whereLeadInView($query, string $franchiseColumn, string $companyColumn)
    {
        $view = self::view();
        if ($view === null || $view->isOrganization()) {
            return $query;
        }
        $companies = $view->type === ViewScope::COMPANY ? $view->companyIds() : [];

        return $query->where(fn ($w) => $w->whereIn($franchiseColumn, $view->franchiseIds())
            ->orWhere(fn ($w) => $w->whereNull($franchiseColumn)->whereIn($companyColumn, $companies)));
    }

    /**
     * Does the view cover this company: the company itself, or a branch of
     * it? Null (the organization's own) only the organization view covers.
     */
    public static function coversCompany(?string $companyId): bool
    {
        $view = self::view();

        if ($view === null || $view->isOrganization()) {
            return true;
        }

        return $companyId !== null && ($view->coversCompany($companyId)
            || Franchise::query()->whereIn('id', $view->franchiseIds())->where('company_id', $companyId)->exists());
    }

    private static function view(): ?ViewScope
    {
        $user = auth()->user();

        return $user === null ? null : ViewScope::forUser($user);
    }
}
