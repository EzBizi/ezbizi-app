<?php

namespace App\Support\Settings\Lists;

use App\Models\Customer;
use App\Support\Reports\MarketingReport;
use App\Support\Reports\Tagging\CallLabels;
use App\Support\Workiz\WorkizTwins;
use InvalidArgumentException;

/**
 * Every business list the software knows (Settings › Lists, 2026-11-04).
 *
 * A module moves a code constant here by appending one ListDefinition to
 * definitions() with the constant as its `defaults`, then reading it through
 * BusinessLists::rows(). Nothing else: the API, the audit and the screen come
 * with the definition.
 */
final class ListRegistry
{
    /** @var array<string, ListDefinition> */
    private array $lists = [];

    public function __construct()
    {
        foreach ($this->definitions() as $definition) {
            $this->register($definition);
        }
    }

    public function register(ListDefinition $definition): void
    {
        if (isset($this->lists[$definition->key])) {
            throw new InvalidArgumentException("List '{$definition->key}' is already registered.");
        }

        $this->lists[$definition->key] = $definition;
    }

    public function get(string $key): ?ListDefinition
    {
        return $this->lists[$key] ?? null;
    }

    /** @return array<string, ListDefinition> */
    public function all(): array
    {
        return $this->lists;
    }

    /** @return list<ListDefinition> */
    private static function placeholders(string $key, string $label, array $defaults, string $help): array
    {
        // The value is the row's own first column, so typing it on the Lists
        // screen is how one is added (its key is that text).
        return [new ListDefinition(
            key: $key, label: $label, module: 'customers',
            columns: [['key' => 'value', 'label' => 'Value']],
            defaults: array_map(fn ($v) => ['key' => $v, 'value' => ['value' => $v]], $defaults),
            help: $help, editPermission: 'customers.edit',
        )];
    }

    /** @return list<ListDefinition> */
    private function definitions(): array
    {
        return [
            // Job types as Workiz keeps them (Eve, 2026-12-03): name, default
            // length, Active; the row order is the display order. Seeded from
            // the branches' Workiz lists (2026_12_03_150000).
            new ListDefinition(
                key: \App\Support\Jobs\JobTypes::LIST, label: 'Job types', module: 'jobs',
                columns: [['key' => 'name', 'label' => 'Type name'], ['key' => 'minutes', 'label' => 'Duration (minutes)', 'type' => 'number'],
                    ['key' => 'active', 'label' => 'Active', 'type' => 'bool']],
                help: 'The types a new job can take, in this order. Duration sets a new job\'s length; an inactive type is not offered. '
                    .'A Workiz branch still offers only the types its Workiz account has.',
            ),
            // Job custom fields as Workiz keeps them (Eve, 2026-12-03): the job
            // types each applies to ("|"-separated; none = every type), dropdown
            // options ("|"-separated) and Required. Seeded from Workiz.
            new ListDefinition(
                key: \App\Support\Jobs\JobRequirements::CUSTOM_FIELDS, label: 'Job custom fields', module: 'jobs',
                columns: [['key' => 'name', 'label' => 'Name'],
                    ['key' => 'type', 'label' => 'Type', 'type' => 'choice', 'options' => ['text', 'dropdown', 'files']],
                    ['key' => 'options', 'label' => 'Choices (a | b | c)'], ['key' => 'job_types', 'label' => 'Job types (a | b; empty = all)'],
                    ['key' => 'required', 'label' => 'Required', 'type' => 'bool']],
                help: 'Asked on a new job of the listed types. A required one must be filled before the job is created.',
            ),
            // Job sub-statuses as Workiz keeps them (Eve, 2026-12-03): each under
            // its status, with a colour, in display order. A job set to Canceled
            // must pick one of Canceled's. Seeded from Workiz.
            new ListDefinition(
                key: \App\Support\Jobs\JobSubStatuses::LIST, label: 'Job sub-statuses', module: 'jobs',
                columns: [['key' => 'name', 'label' => 'Sub-status'], ['key' => 'status', 'label' => 'Under status'],
                    ['key' => 'colour', 'label' => 'Colour (#RRGGBB)']],
                help: 'The reasons a job can carry under its status. A job set to Canceled must pick one of the Canceled ones.',
            ),
            // A business's own lead statuses (Eve 12-03, EzAI 01a23c59: Workiz's Lead Status list).
            new ListDefinition(
                key: \App\Support\Leads\LeadStatuses::LIST, label: 'Lead statuses', module: 'leads',
                columns: [['key' => 'name', 'label' => 'Status'],
                    ['key' => 'works_like', 'label' => 'Works like', 'type' => 'choice', 'options' => \App\Support\Leads\LeadStatuses::KINDS]],
                defaults: \App\Support\Leads\LeadStatuses::defaults(),
                help: 'The statuses a lead can have, in this order. "Works like" is what EzBizi does with it: Follow Up and '
                    .'Completed clear the red Unreplied mark, Lost, Not a lead and Archived leave the open list, Booked is a '
                    .'booked job. Removing a status moves its leads to the status you pick.',
                editPermission: 'leads.manage',
            ),
            // Module owners append theirs here (inventory:
            // docs/reviews/2026-11-04/hardcoded-business-data.md).
            ...self::placeholders('customers.placeholder_emails', 'Placeholder emails', Customer::PLACEHOLDER_EMAILS,
                'Addresses that mean "no real email": never kept on a customer, matched or mailed.'),
            ...self::placeholders('customers.placeholder_phones', 'Placeholder phones', Customer::PLACEHOLDER_PHONES,
                'Relay, tracking and office lines typed in as the customer phone (ten digits, no leading 1): never kept, texted or matched.'),
            ...self::placeholders('customers.placeholder_streets', 'Placeholder streets', WorkizTwins::PLACEHOLDER_STREETS,
                'Office streets typed in as the customer address: never used to match twins.'),
            // Which phone-system name is which Workiz person (Reports, Jose
            // 2026-11-04). No defaults: the pairs are a business's own staff.
            // Phone name first, so a row added on the screen is keyed by it.
            new ListDefinition(
                key: 'reports.staff_names', label: 'Staff names: phone system to Workiz', module: 'reports',
                columns: [['key' => 'phone_name', 'label' => 'Name on the phones'], ['key' => 'name', 'label' => 'Name in Workiz']],
                help: 'Only where the two differ by more than a middle name or an initial (Jay Ticoit is Dieuve '
                    .'Ticoit). Everyone else is matched to Workiz\'s team list by first and last name.',
                editPermission: 'reports.handles',
            ),
            // The source a job gets from the line its client dialed (Jose, 2026-11-16).
            new ListDefinition(
                key: 'jobs.sources_by_line', label: 'Job source by line dialed', module: 'jobs',
                columns: [['key' => 'line', 'label' => 'Line: a number, or the end of its name (- PPC)'], ['key' => 'source', 'label' => 'Workiz job source'],
                    ['key' => 'company', 'label' => 'Company (optional): only its jobs']],
                help: 'Used by the automation step "Set job sources from the line dialed". A number matches that line; '
                    .'anything else matches a line whose name ends with it. The source must be on the branch\'s own Workiz list. '
                    .'A row naming a company applies only to that company\'s jobs, before any row that names none.',
                editPermission: 'jobs.edit',
            ),
            // Which Workiz job sources Google Ads pays for (Reports' Marketing).
            new ListDefinition(
                key: 'reports.paid_sources', label: 'Paid job sources', module: 'reports',
                columns: [['key' => 'source', 'label' => 'Workiz job source'], ['key' => 'channel', 'label' => 'Ad channel (lsa, ppc or meta)'],
                    ['key' => 'company', 'label' => 'Sub company whose own ad accounts pay for it (optional)']],
                defaults: array_map(fn (string $source) => ['key' => $source, 'value' => ['source' => $source, 'channel' => MarketingReport::PAID[$source]]],
                    array_keys(MarketingReport::PAID)),
                help: 'The job sources your ads pay for: lsa for Google Local Services, ppc for Google Search, meta for '
                    .'Facebook. Marketing puts that channel\'s cost against them; two sources on one channel share it by branch, '
                    .'the one the branch books taking it. '
                    .'A source a sub company sells (Angi Sweep) names that company: its own accounts pay for it, each on the branch '
                    .'whose code ends its name (Report locations: "AngiSweep - CT" is Connecticut); channel blank is every channel.',
                editPermission: 'reports.settings',
            ),
            // The daily and weekly WhatsApp texts (Jose, 2026-11-06: "order of report by states").
            new ListDefinition(
                key: 'reports.locations', label: 'Report locations, in order', module: 'reports',
                columns: [['key' => 'branch', 'label' => 'Branch'], ['key' => 'code', 'label' => 'Codes in Meta campaign names, comma-separated (TX, DFW)']],
                help: 'The branches the WhatsApp report texts list, in this order; a branch not here is listed only when it has '
                    .'something to show. A Meta campaign with no branch counts toward the branch whose code is its state or a word of its name.',
                editPermission: 'reports.settings',
            ),
            ...array_map(fn (array $list) => new ListDefinition(
                key: $list[0], label: $list[1], module: 'reports', columns: [['key' => 'tag', 'label' => 'Workiz tag']],
                defaults: array_map(fn (string $tag) => ['key' => $tag, 'value' => ['tag' => $tag]], $list[2]),
                help: $list[3].' Emoji, spaces and dashes are ignored, so "Paid – Estimated" also matches it with a coloured dot in front.',
                editPermission: 'reports.settings',
            ), [
                ['reports.tags_not_in_progress', 'Tags left out of In Progress jobs', ['DEPOSIT RECEIVED'],
                    'Jobs with one of these tags are not counted in the In Progress jobs texts.'],
                ['reports.tags_not_created', 'Tags left out of jobs created', ['PAID - ESTIMATED', 'PAID - ESTIMATED (BY SUB)'],
                    'Jobs with one of these tags are not counted in the jobs created texts.'],
            ]),
            // Which job statuses Reports › Cancelled jobs and Pending jobs list (Shoval, 2026-11-18).
            ...array_map(fn (array $list) => new ListDefinition(
                key: $list[0], label: $list[1], module: 'reports', columns: [['key' => 'status', 'label' => 'Job status']],
                defaults: array_map(fn (string $status) => ['key' => $status, 'value' => ['status' => $status]], $list[2]),
                help: $list[3], editPermission: 'reports.settings',
            ), [
                ['reports.cancelled_statuses', 'Cancelled job statuses', ['Canceled', 'Cancelled'],
                    'Reports › Cancelled jobs lists the jobs in these statuses. Upper or lower case does not matter.'],
                ['reports.pending_statuses', 'Pending job statuses', ['Pending'],
                    'Reports › Pending jobs lists the jobs in these statuses, oldest first. Upper or lower case does not matter.'],
            ]),
            // Reports › Complaints' targets (Shoval, 2026-11-18: "up to 48 resulting, up to 24 hours to call").
            new ListDefinition(
                key: 'reports.complaint_targets', label: 'Complaint targets, in hours', module: 'reports',
                columns: [['key' => 'target', 'label' => 'Target (contact or solve)'], ['key' => 'hours', 'label' => 'Hours']],
                defaults: [['key' => 'contact', 'value' => ['target' => 'contact', 'hours' => 24]], ['key' => 'solve', 'value' => ['target' => 'solve', 'hours' => 48]]],
                help: 'Reports › Complaints counts a complaint as on time when the customer was first contacted within the contact '
                    .'hours of it being raised, and when it was closed within the solve hours.',
                editPermission: 'reports.settings',
            ),
            // Reports › Accounting's rules (Shoval, 2026-11-18: "Accounting issues weekly report").
            new ListDefinition(
                key: 'reports.accounting_rules', label: 'Accounting report rules', module: 'reports',
                columns: [['key' => 'rule', 'label' => 'Rule'], ['key' => 'value', 'label' => 'Value']],
                defaults: [['key' => 'invoice_days', 'value' => ['rule' => 'invoice_days', 'value' => 30]]],
                help: 'invoice_days: Reports › Accounting lists an invoice as overdue when it still owes money this many days after it was made.',
                editPermission: 'reports.settings',
            ),
            // Reports › AI checks and Tech report (Shoval, 2026-11-18).
            new ListDefinition(
                key: 'reports.tech_check_rules', label: 'Technician check rules', module: 'reports',
                columns: [['key' => 'rule', 'label' => 'Rule'], ['key' => 'value', 'label' => 'Value']],
                defaults: [['key' => 'eta_hours', 'value' => ['rule' => 'eta_hours', 'value' => 3]],
                    ['key' => 'eta_after_hours', 'value' => ['rule' => 'eta_after_hours', 'value' => 3]],
                    ['key' => 'close_hours', 'value' => ['rule' => 'close_hours', 'value' => 12]],
                    ['key' => 'min_photos', 'value' => ['rule' => 'min_photos', 'value' => 3]]],
                help: 'eta_hours and eta_after_hours: a call or text to the client from eta_hours before the start to eta_after_hours after it '
                    .'(the arrival window, Jose 12-01) counts as the ETA call. close_hours: a job '
                    .'closed later than this many hours after its start is closed late. min_photos: fewer photos than this is too few.',
                editPermission: 'reports.settings',
            ),
            ...array_map(fn (array $list) => new ListDefinition(
                key: $list[0], label: $list[1], module: 'reports', columns: [['key' => 'type', 'label' => 'Job type']],
                defaults: array_map(fn (string $type) => ['key' => $type, 'value' => ['type' => $type]], $list[2]),
                help: $list[3], editPermission: 'reports.settings',
            ), [
                ['reports.inspection_job_types', 'Job types that need an inspection report', [],
                    'Reports › AI checks counts a done job of one of these types with no inspection report submitted. None listed: not checked.'],
                ['reports.redo_job_types', 'Redo job types', ['Redo'],
                    "Reports › Tech report counts each technician's done jobs of these types as redos."],
            ]),
            new ListDefinition(
                key: 'reports.dispatcher_roles', label: 'Dispatcher roles, in order', module: 'reports',
                columns: [['key' => 'role', 'label' => 'Role']],
                defaults: array_map(fn (string $role) => ['key' => $role, 'value' => ['role' => $role]], ['Dispatcher', 'Remote Dispatcher']),
                help: 'The weekly dispatcher texts list people by these roles, in this order; anyone else comes last.',
                editPermission: 'reports.settings',
            ),
            // Why a call came in, as the AI sorts them (Reports, Jose 2026-11-04).
            ...array_map(fn (array $list) => new ListDefinition(
                key: CallLabels::LISTS[$list[0]], label: $list[1], module: 'reports',
                columns: [['key' => 'label', 'label' => 'Label'], ['key' => 'name', 'label' => 'Shown as'],
                    ['key' => 'meaning', 'label' => 'What it means (told to the AI)']],
                defaults: CallLabels::defaults($list[2]), help: $list[3], editPermission: 'reports.handles',
            ), [
                ['existing', 'Call labels: existing customers', CallLabels::EXISTING,
                    'Why an existing customer called. The AI picks one per call, by its meaning. Keep "other" for the rest.'],
                ['not_booked', 'Call labels: new customers', CallLabels::NOT_BOOKED,
                    'Why a new customer did not book, or "booked". The AI picks one per call, by its meaning. Keep "other" for the rest.'],
            ]),
        ];
    }
}
