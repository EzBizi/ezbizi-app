<?php

return [
    /*
     * EzAI Build is a direct line into EzBizi's own build queue, so it exists
     * only for EzBizi's own organization (Jose 12-03, security): Triplex Group
     * (A-1, Everdoors and the rest). Anywhere else ask_ezbizi.build is not
     * available: not held, not offered, not grantable, and the relay ignores
     * the org. Comma-separated organization ids.
     */
    'build_orgs' => array_values(array_filter(array_map('trim', explode(',', (string) env('EZAI_BUILD_ORGS', '019fd712-74fd-712c-b179-fd88052cc371'))))),
];
