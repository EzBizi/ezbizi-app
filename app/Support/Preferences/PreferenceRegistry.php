<?php

namespace App\Support\Preferences;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What a user may choose about their own experience (§2.1 category 6).
 *
 * Definitions live in code, exactly as setting definitions do. The VALUES are
 * the user's; the schema is a platform invariant. If the list of permitted
 * options were itself editable data, nothing would validate anything and the
 * client would be rendering whatever happened to be in a JSON column.
 *
 * Kept deliberately separate from SettingRegistry. They look similar and are
 * owned by different people — an organization administrator sets the tenant's
 * configuration, and must never be able to reach in and set somebody's theme.
 * §2.1 is explicit that the categories are not to be merged into one generic
 * toggle system, and two small registries is the shape that honours it.
 */
class PreferenceRegistry
{
    /**
     * The sidebar order is validated against the modules that actually exist,
     * so the registry needs to know what they are. Injected the way
     * PermissionCatalogue takes it; nothing constructs this class directly.
     */
    public function __construct(private readonly ModuleRegistry $modules) {}

    /**
     * A divider in a saved sidebar order.
     *
     * Dividers carry no name (Jose, 2026-09-11: "just be dividers basically"),
     * so a sentinel is the whole of what one needs to store. It may repeat --
     * a divider is a POSITION, not a thing -- which is why the duplicate rule
     * below applies to module keys only.
     */
    public const DIVIDER = '--';

    /** Prefix of a sidebar section heading in a saved order. */
    public const HEADING = '#';

    /**
     * @return array<string, array{type: string, default: mixed, options?: array, label: string, help?: string}>
     */
    public function all(): array
    {
        return [
            /*
             * Light, dark, or follow the device.
             *
             * Per USER, not per organization. §12's theming decision is about an
             * organization's brand — its colours and logo — which is a different
             * question with a different owner. Somebody preferring dark mode at
             * night is not a branding decision, and an administrator setting it
             * for everybody would be absurd.
             */
            'appearance.theme' => [
                'label' => 'Theme',
                'type' => 'enum',
                'default' => 'system',

                /*
                 * The two mixed modes are one visual idea with two directions,
                 * and they are separate OPTIONS rather than a second toggle
                 * beside the theme. A "mixed?" switch plus a "which way?" switch
                 * would be two controls describing one choice, and somebody
                 * would eventually find the pair in a state that means nothing.
                 */
                'options' => ['system', 'light', 'dark', 'mixed_dark_nav', 'mixed_light_nav'],
                // 'system' stays valid for older apps; the app no longer offers
                // it and saves the device's theme in its place (Jose 11-24).
                'help' => 'Light or dark. Mixed keeps the sidebar and the page in opposite themes.',
            ],

            /*
             * How the sidebar renders.
             *
             * A list reads faster — the eye scans labels down a column — and it
             * is what most people expect from a CRM. Blocks fit more in less
             * width and some people prefer them, so it stays available rather
             * than being an opinion imposed.
             */
            'navigation.style' => [
                'label' => 'Sidebar',
                'type' => 'enum',
                'default' => 'list',
                'options' => ['list', 'blocks'],
                'help' => 'A list shows the icon and label side by side; blocks stack them.',
            ],

            /*
             * Sidebar collapsed to icons.
             *
             * Stored rather than held in the widget, because a sidebar that
             * springs back open on every reload is a toggle nobody uses twice.
             * Separate from `navigation.style`: that is which SHAPE you prefer,
             * this is whether you want the room back right now.
             */
            'navigation.collapsed' => [
                'label' => 'Collapse the sidebar',
                'type' => 'bool',
                'default' => false,
                'help' => 'Shows icons only, giving the page its width back.',
            ],

            /*
             * One person's own "stop interrupting me", set from the bell panel.
             * Jose, 2026-10-05: "an option turn notifications on or off
             * (individually for each user, something they can inside the
             * notification button sidebar)".
             *
             * Off silences the ALERTS — the pop-up on a computer, the push to
             * a phone, the email — and deliberately not the bell itself: the
             * switch lives inside the bell's panel, so a person who turns it
             * off is looking at the very list that keeps filling, and can
             * catch up there when they choose. Nothing is lost by muting.
             * NotificationDispatcher reads it per recipient; the client reads
             * it for its own pop-ups.
             */
            'notifications.alerts' => [
                'label' => 'Notification alerts',
                'type' => 'bool',
                'default' => true,
                'help' => 'Off stops pop-ups, phone pushes and emails for you. '
                    .'Notifications still collect in the bell.',
            ],

            /*
             * Which companies one person hears from. Bar, 2026-10-22 (via
             * Jose): assigned to the whole group, he wants only Everdoors —
             * "everything under everdoors": its sub companies and branches.
             * Empty means everything, which is what everybody has today. A
             * record that sits in no company (an organization-wide alert)
             * reaches everyone regardless. NotificationDispatcher reads it.
             */
            /*
             * Task Board's starred boards, in the order this person dragged
             * them (design 200; Jose 2026-11-20, Monday's Favorites). Theirs
             * alone; an id that names no board is simply not drawn.
             */
            'task_board.favorites' => [
                'label' => 'Favorite boards',
                'type' => 'ids',
                'default' => [],
            ],

            /*
             * Reports › Jobs: the sub-tab last opened (design 199).
             */
            'reports.jobs_tab' => [
                'label' => 'Reports › Jobs tab',
                'type' => 'enum',
                'default' => 'overview',
                'options' => ['overview', 'cancelled', 'pending', 'estimates'],
            ],
            'reports.office_tab' => [
                'label' => 'Reports › Office tab',
                'type' => 'enum',
                'default' => 'dispatch',
                'options' => ['dispatch', 'tasks', 'workspace', 'complaints', 'accounting', 'recruiting'],
            ],
            // Team and Marketing (design 218, Jose 2026-12-01).
            'reports.team_tab' => [
                'label' => 'Reports › Team tab',
                'type' => 'enum',
                'default' => 'performance',
                'options' => ['performance', 'scoring', 'techs', 'tech_checks'],
            ],
            'reports.marketing_tab' => [
                'label' => 'Reports › Marketing tab',
                'type' => 'enum',
                'default' => 'marketing',
                'options' => ['marketing', 'meta', 'thumbtack', 'google_ads'],
            ],
            'reports.techs_tab' => [
                'label' => 'Reports › Technicians tab',
                'type' => 'enum',
                'default' => 'techs',
                'options' => ['techs', 'tech_checks'],
            ],

            'notifications.companies' => [
                'label' => 'Notify me about',
                'type' => 'ids',
                'default' => [],
                'help' => 'Only these companies, their sub companies and branches. Empty means all.',
            ],

            /*
             * Modules this person does not want to be interrupted by (Jose,
             * 2026-11-13). Their notifications still collect in the bell; they
             * just do not pop up, push or email. Empty = every module alerts.
             */
            'notifications.muted_modules' => [
                'label' => 'Muted modules',
                'type' => 'order',
                'default' => [],
                'help' => 'These modules collect in the bell without alerting you.',
            ],

            /*
             * Kinds of notification this person does not want at all (Jose,
             * 2026-11-17: per-type toggles for Task Board). Unlike a muted
             * module, a muted kind writes no bell row. Empty = all on.
             */
            // Monday parity (Jose, 2026-11-25): the Email column, opt-in per
            // kind, and the "Received directly on your device" master switch.
            'notifications.email_kinds' => [
                'label' => 'Email me about',
                'type' => 'kinds',
                'default' => [],
                'help' => 'Notification types also sent to you by email.',
            ],
            'notifications.push' => [
                'label' => 'Phone notifications',
                'type' => 'bool',
                'default' => true,
                'help' => 'Received directly on your device.',
            ],

            'notifications.muted_kinds' => [
                'label' => 'Muted notification types',
                'type' => 'kinds',
                'default' => [],
                'help' => 'Notification types you have switched off.',
            ],

            /*
             * How wide the expanded sidebar is, in logical pixels.
             *
             * A number rather than small/medium/large: it is set by dragging the
             * edge, so the value somebody produces is whatever they let go at.
             * Offering three named sizes would mean snapping their drag to one
             * of them, which feels broken in exactly the way a resize handle
             * must not.
             *
             * Bounds are enforced here as well as in the client. The client
             * clamps while dragging; this is what stops a hand-written API call
             * storing a width that makes the app unusable on the next load.
             */
            'navigation.width' => [
                'label' => 'Sidebar width',
                'type' => 'int',
                'default' => 220,
                'min' => 180,
                'max' => 420,
                'help' => 'Drag the edge of the sidebar to change it.',
            ],

            /*
             * Zoom on the desktop apps (Kimberly 01a213cf, approved by Jose
             * 2026-11-25). A percentage of the whole window, text and layout
             * together, the way a browser zooms. The web keeps the browser's
             * own zoom and phones the system text size, so only the Windows
             * and macOS apps read it. Set with Ctrl/Cmd + and -, Ctrl/Cmd 0,
             * or Ctrl and the mouse wheel; bounded so a typed value cannot make
             * the app unusable.
             */
            'appearance.zoom' => [
                'label' => 'Zoom',
                'type' => 'int',
                'default' => 100,
                'min' => 50,
                'max' => 200,
                'help' => 'Ctrl + and Ctrl - (Cmd on a Mac), Ctrl 0 to reset, or Ctrl and the mouse wheel. Desktop apps only.',
            ],

            /*
             * The two panes on Web Management → Widgets.
             *
             * Registered rather than kept in the screen because the screen is
             * rebuilt from scratch on every website click, and the whole point
             * of dragging a pane is that it stays where it was put. Same shape
             * as `navigation.width` directly above, for the same reason: a
             * width is an int with bounds, and the bounds belong beside the
             * value rather than only in the client that happens to write it.
             *
             * Set by dragging, so neither appears in Settings — the client asks
             * for these two keys by name, the way it asks for the sidebar's.
             */
            /*
             * Whether the customer panel on the dial pad stays open.
             *
             * Registered rather than kept in the screen for the same reason as
             * the two widths below it, and Jose reported the same symptom: the
             * pin worked, and leaving Communication and coming back lost both
             * the panel and the pin. A tab's State goes when the tab does, so
             * a "keep this open" that lives there means "keep this open until
             * you look at something else", which is the opposite of what the
             * pin is for.
             *
             * Set by clicking the pin, so like the widths it is not something
             * anybody picks from a list.
             */
            /*
             * The order somebody dragged their sidebar into, with dividers.
             *
             * Per-user by the same reasoning as the pin below: it follows a
             * person to another machine, needs no migration, and is set by an
             * interaction rather than picked from a list -- which is why it has
             * `help` pointing at where it is set rather than an editor here.
             *
             * Rail 1 ONLY. Settings, Suggestions and Development are separate
             * NavigationRails with their own index spaces, so they are not in
             * this list and cannot be dragged into it. Jose asked for them to
             * be fixed; the structure already had that.
             *
             * Empty means declaration order in `module_screens.dart`, which is
             * what everybody has until they touch it.
             */
            'navigation.order' => [
                'label' => 'Sidebar order',
                'type' => 'order',
                'default' => [],
                'help' => 'Drag the sidebar into the order you want.',
            ],

            /*
             * Letting a person know there's a phone app (UI queue 67; Jose,
             * 2026-10-08: "so people who are using the web or desktop know
             * there's an app, something seamless"). The phone app sets
             * apps.phone_used each time it starts, so the Dashboard's one-time
             * card never asks somebody who has it; No thanks sets
             * apps.phone_card_dismissed, which also hides the banner in a
             * phone's browser. Per person, so a choice holds on every device.
             */
            'apps.phone_used' => [
                'label' => 'Has used the phone app',
                'type' => 'bool',
                'default' => false,
                'help' => 'Set by the phone app itself.',
            ],
            'apps.phone_card_dismissed' => [
                'label' => 'No thanks to the phone app',
                'type' => 'bool',
                'default' => false,
                'help' => 'Set by No thanks on the Dashboard card or the phone banner.',
            ],

            /*
             * Which version of each tab's walkthrough this person has been
             * through or declined (UI queue 81), keyed by module. Per person,
             * so it follows them to the phone; a release that raises a tab's
             * version offers only the new steps.
             */
            'help.tours_seen' => [
                'label' => 'Walkthroughs seen',
                'type' => 'versions',
                'default' => [],
                'help' => "Set by finishing or declining a tab's walkthrough.",
            ],

            // Services › Catalogue: photo cards or a compact list (UI queue 148).
            'services.catalogue_view' => [
                'label' => 'Services catalogue view',
                'type' => 'enum',
                'default' => 'grid',
                'options' => ['grid', 'list'],
                'help' => 'Pick Grid or List above the catalogue.',
            ],

            // Social › Dashboard: the posts as a list or a board (UI queue 100).
            'marketing.social.posts_view' => [
                'label' => 'Social posts view',
                'type' => 'enum',
                'default' => 'list',
                'options' => ['list', 'board'],
                'help' => 'Pick List or Board above the posts.',
            ],

            // Social › Compose: the Business Profile listings list open or shut.
            'marketing.social.listings_expanded' => [
                'label' => 'Show every Business Profile listing',
                'type' => 'bool',
                'default' => false,
                'help' => 'Press Expand or Collapse beside the listings.',
            ],

            'phone.customer_panel_pinned' => [
                'label' => 'Keep the customer panel open',
                'type' => 'bool',
                'default' => false,
                'help' => 'Click the pin on the customer panel to change it.',
            ],

            // Reports: every tab's table headings stay on screen while the
            // rows scroll, or scroll away (Jose, 2026-11-16).
            'reports.pin_headings' => [
                'label' => 'Keep report table headings on screen',
                'type' => 'bool',
                'default' => true,
                'help' => 'Click the pin beside the headings of any report table to change it.',
            ],

            'web.widgets.list_width' => [
                'label' => 'Website list width',
                'type' => 'int',
                'default' => 260,
                'min' => 180,
                'max' => 460,
                'help' => 'Drag the line beside the website list to change it.',
            ],

            'web.widgets.preview_width' => [
                'label' => 'Widget preview width',
                'type' => 'int',
                'default' => 360,
                'min' => 280,
                'max' => 640,
                'help' => 'Drag the line beside the preview to change it.',
            ],

            /*
             * The list beside a lead's conversation, and the people list on
             * HR → Records. Jose, 2026-09-29, on the first: "it resets after
             * u leave the tab" -- the pin's symptom above, for the pin's
             * reason, fixed the same way.
             *
             * Leads' is a share of the width rather than pixels, because the
             * conversation is the pane that should grow with the window; 30
             * is his "default should be 30 - 70". The client still keeps both
             * panes above their pixel floors whatever share is stored.
             */
            // WhatsApp's "Show preview" (desk 11-27): off, a chat push says
            // who wrote but not what.
            'chat.show_preview' => [
                'label' => 'Show message text in chat notifications',
                'type' => 'bool',
                'default' => true,
                'help' => 'Off: a notification says who wrote, or which group, but not the message.',
            ],

            // Chat's list pane (Communication > Chat), in pixels.
            'chat.list_width' => [
                'label' => 'Chat list width',
                'type' => 'int',
                'default' => 400,
                'min' => 300,
                'max' => 640,
                'help' => 'Drag the line beside the chat list to change it.',
            ],

            'leads.list_percent' => [
                'label' => 'Leads list width',
                'type' => 'int',
                'default' => 30,
                'min' => 15,
                'max' => 70,
                'help' => 'Drag the line beside the leads list to change it.',
            ],

            // Financials grid: a column dragged wider stays that wide for this
            // person (Jose, 2026-10-21). "<table id>:<field id>" => pixels.
            'financials.column_widths' => [
                'label' => 'Financials column widths',
                'type' => 'widths',
                'default' => [],
                'help' => 'Drag the edge of a column heading to change it.',
            ],

            // Any ListTable: a column dragged wider stays that wide for this
            // person (monday port, desk 2026-11-09). "<list id>:<column>" => pixels.
            'lists.column_widths' => [
                'label' => 'List column widths',
                'type' => 'widths',
                'keys' => '/^[a-z0-9_.-]{1,60}:\d{1,2}$/',
                'default' => [],
                'help' => 'Drag the edge of a column heading to change it.',
            ],

            // Project Management's sort, "<column>:<asc|desc>" (Jose,
            // 2026-11-10: "clicking the column orders it"). Empty is newest first.
            'project_board.sort' => [
                'label' => 'Project Management sort',
                'type' => 'string',
                'default' => '',
                'help' => 'Click a column heading in Project Management to change it.',
            ],

            // Project Management > Inbox: which threads it opens on (Shoval,
            // 2026-11-18: "should default to all").
            'project_board.inbox_filter' => [
                'label' => 'Project Management inbox filter',
                'type' => 'enum',
                'default' => 'all',
                'options' => ['all', 'waiting', 'replied'],
                'help' => 'Pick All, Waiting or Replied above the inbox.',
            ],

            // Project Management > Settings: the sub-tab open (Shoval,
            // 2026-11-18: sub tabs "instead of all the settings in one place").
            'project_board.settings_tab' => [
                'label' => 'Project Management settings tab',
                'type' => 'enum',
                'default' => 'columns',
                'options' => ['columns', 'stages', 'team', 'parts', 'texts'],
                'help' => 'Pick a tab at the top of Project Management settings.',
            ],

            // EzAI's own sections in its conversation list (Jose 12-04, A): their order, names, folded or not.
            'ezai.sections' => [
                'label' => 'EzAI sections',
                'type' => 'sections',
                'default' => [],
            ],

            // Automations › Your automations: module groups this person folded (Bar, 2026-12-02). Slugs.
            'automations.collapsed_groups' => [
                'label' => 'Folded automation groups',
                'type' => 'keys',
                'default' => [],
                'help' => 'Groups you collapsed on Automations stay collapsed.',
            ],

            // One-time "New: …" tips this person dismissed with "Got it"
            // (monday port, desk 2026-11-09). Slugs, e.g. list_toolbar.
            'callouts.seen' => [
                'label' => 'Dismissed tips',
                'type' => 'keys',
                'default' => [],
                'help' => 'Tips you closed with "Got it" stay closed.',
            ],

            // Reviews › More filters › Location: the numeric location ids ticked (Bar, suggestion 01a232b8).
            'reviews.locations' => [
                'label' => 'Reviews locations',
                'type' => 'keys',
                'default' => [],
                'help' => 'Tick locations in Reviews › More filters.',
            ],

            'hr.records.list_width' => [
                'label' => 'People list width',
                'type' => 'int',
                'default' => 300,
                'min' => 240,
                'max' => 900,
                'help' => 'Drag the line beside the list of people to change it.',
            ],

            // Jobs › Estimates as a list or a board (design 172, Jose 2026-11-03).
            'jobs.estimates.view' => [
                'label' => 'Estimates view',
                'type' => 'enum',
                'default' => 'list',
                'options' => ['list', 'board'],
                'help' => 'Switch with List | Board on the Estimates tab.',
            ],

            /*
             * Which part of the business you are looking at (§3 roll-ups).
             *
             * "organization", or "company:<uuid>", or "franchise:<uuid>". A
             * string rather than two preferences, because the two halves are
             * meaningless apart — a type with no id, or an id with no type, is
             * a state nothing can render.
             *
             * Validated on READ rather than on write: assignments change, and a
             * scope that was legitimate when it was saved can stop being so
             * without anybody touching it. ViewScope falls back to the whole
             * organization on anything unusable.
             */
            'navigation.scope' => [
                'label' => 'Current view',
                'type' => 'string',
                'default' => 'organization',
                'help' => 'Set by the switcher in the top bar.',
            ],

            /*
             * Per-user language (§8). Empty follows the organization setting.
             * Codes live in `ui_locales`, so a new language is a row.
             */
            'locale' => [
                'label' => 'Language',
                'type' => 'string',
                'default' => '',
                'help' => 'Leave blank to follow the organization. Login, the sidebar and Settings read this now; the rest of the app still follows later.',
            ],
        ];
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    /**
     * Coerce and validate one value, or refuse it.
     *
     * Refusing loudly rather than storing nonsense: a preference the client
     * cannot render is worse than one that was never saved, because the second
     * tells somebody immediately.
     *
     * Two branches below CORRECT instead, and they are not exceptions to that
     * rule so much as the other half of it. The question is not how wrong the
     * value is, it is **who is responsible for it**:
     *
     *   - A value a PERSON picked is refused. An `enum` outside its options
     *     means somebody sent a theme this build has no name for, and the only
     *     honest answer is to say so.
     *   - A value the SYSTEM outgrew is corrected. `clampInt` clamps a width
     *     whose bounds we have since tightened; `cleanOrder` drops a module
     *     key that named a real module until we removed it. Nobody typed
     *     either one, and refusing would leave somebody looking at an error
     *     about a decision that was ours -- permanently unable to save their
     *     own sidebar, over a module they never chose to lose.
     *
     * Recorded here because the rule above, read alone, says to tighten both
     * of them. (Raised by the deploy desk, 2026-09-11.)
     */
    public function cast(string $key, mixed $value): mixed
    {
        $definition = $this->all()[$key] ?? throw new InvalidArgumentException(
            "Unknown preference '{$key}'."
        );

        return match ($definition['type']) {
            'bool' => (bool) $value,
            'int' => $this->clampInt($key, (int) $value, $definition),
            'enum' => in_array($value, $definition['options'], strict: true)
                ? $value
                : throw new InvalidArgumentException(sprintf(
                    "'%s' must be one of: %s.",
                    $key,
                    implode(', ', $definition['options']),
                )),
            'order' => $this->cleanOrder($value),
            // ponytail: not checked against the companies table; an id that matches nothing simply never matches.
            'kinds' => is_array($value)
                ? array_values(array_unique(array_intersect($value, array_keys(\App\Support\Notifications\NotificationDispatcher::KINDS))))
                : [],
            'ids' => is_array($value)
                ? array_values(array_unique(array_filter($value, fn ($id) => is_string($id) && Str::isUuid($id))))
                : [],
            // ponytail: capped at 200 slugs; nobody dismisses that many tips.
            'keys' => is_array($value)
                ? array_slice(array_values(array_unique(array_filter($value, fn ($k) => is_string($k) && preg_match('/^[a-z0-9_.-]{1,60}$/', $k)))), 0, 200)
                : [],
            'versions' => $this->cleanVersions($value),
            // ponytail: 30 sections of 40 characters; nobody files more.
            'sections' => array_slice(array_values(array_filter(array_map(fn ($s) => is_array($s)
                && is_string($s['id'] ?? null) && preg_match('/^[a-z0-9-]{1,40}$/', $s['id']) && trim((string) ($s['name'] ?? '')) !== ''
                ? ['id' => $s['id'], 'name' => mb_substr(trim((string) $s['name']), 0, 40), 'collapsed' => (bool) ($s['collapsed'] ?? false)]
                : null, is_array($value) ? $value : []))), 0, 30),
            'widths' => $this->cleanWidths($value, $definition['keys'] ?? '/^[0-9a-f-]{36}:[0-9a-f-]{36}$/'),
            default => (string) $value,
        };
    }

    /**
     * A sidebar order: module keys in the order somebody dragged them into,
     * with [DIVIDER] wherever they put a rule and [HEADING]-prefixed section
     * labels where their sections start.
     *
     * CORRECTED rather than refused, following `clampInt` below. The docblock
     * above is about nonsense the client cannot render; this is different. A
     * key that names no module is not something anybody typed -- it is a module
     * we removed since they saved. Refusing would leave that person unable to
     * save their sidebar ever again, over a module that no longer exists.
     *
     * So: unknown keys are dropped, duplicates keep their first position, and
     * anything that is not a string goes. What survives is always renderable.
     *
     * NOT normalised beyond that. A leading divider, or two in a row, is
     * suppressed when the sidebar DRAWS -- it has to be anyway, because the
     * search filter produces both from an order that was fine when saved.
     * Normalising here as well would be a second rule to keep in step.
     */
    private function cleanOrder(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $known = array_keys($this->modules->all());
        $seen = [];
        $out = [];
        $headings = 0;

        foreach ($value as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            if ($entry === self::DIVIDER) {
                $out[] = $entry;

                continue;
            }
            // A section heading the person named (Jose 11-24): "#" + its label.
            // Module keys are bare words, so this cannot collide with one.
            if (str_starts_with($entry, self::HEADING)) {
                $label = trim(mb_substr($entry, 1));
                if ($label !== '' && mb_strlen($label) <= 40 && ++$headings <= 30) {
                    $out[] = self::HEADING.$label;
                }

                continue;
            }
            if (! in_array($entry, $known, strict: true) || isset($seen[$entry])) {
                continue;
            }
            $seen[$entry] = true;
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * Module key => a walkthrough version. Corrected rather than refused, as
     * the sidebar order is: a key that is not a plausible module key, or a
     * version that is not a small whole number, is dropped, and what is left
     * is always readable.
     */
    /** Key matching $keys ("<table uuid>:<field uuid>" by default) => 60..800 pixels, at most 500 of them. */
    private function cleanWidths(mixed $value, string $keys): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $key => $width) {
            if (is_string($key) && preg_match($keys, $key) && is_numeric($width)) {
                $out[$key] = max(60, min(800, (int) $width));
            }
        }

        return array_slice($out, 0, 500, preserve_keys: true);
    }

    private function cleanVersions(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $key => $version) {
            if (is_string($key) && preg_match('/^[a-z0-9_]{1,64}$/', $key) && is_int($version) && $version >= 0 && $version <= 10000) {
                $out[$key] = $version;
            }
        }

        // Empty goes out as [] (PHP has no empty object here); the client
        // reads either as nothing seen.
        return array_slice($out, 0, 200, preserve_keys: true);
    }

    /**
     * Hold an integer inside its declared range.
     *
     * Silently, rather than refusing: these are somebody's own preferences and
     * a value slightly out of bounds is a client bug or a stale field, not an
     * attack. Refusing would leave them with a UI stuck on an error they cannot
     * act on; clamping leaves them with a usable app.
     */
    private function clampInt(string $key, int $value, array $definition): int
    {
        return max(
            $definition['min'] ?? PHP_INT_MIN,
            min($definition['max'] ?? PHP_INT_MAX, $value),
        );
    }

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        return array_map(fn (array $d) => $d['default'], $this->all());
    }
}
