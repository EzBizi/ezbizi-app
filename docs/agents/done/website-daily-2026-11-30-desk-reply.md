# Website daily 2026-11-30: desk reply (measured 2026-12-01 ~00:10 UTC)

1. **Live since 0670 (f39477bc6): 7 releases, live now 0680 (b10e833bd).**
   - Deployed: 0671 (61c05693b), 0672 (7b85d9f5d), 0675 (5df0c6dcc), 0677 (1e33399b7), 0678 (350e492cd), 0679 (6fb4010b0), 0680 (b10e833bd).
   - Never built, folded into the next release: 0673 (client-gate flake), 0674 (box gate; instant automations reverted, then re-shipped in 0677), 0676 (client-gate flake).
   - Rolled back: 0.

2. **`git diff f39477bc6..b10e833bd`** (192 files, +9749/−1269; app/config/routes/client/lib/database: 110 files):
   - **New hosts, OAuth scopes, processors/SDKs:** 0 of each. No https host was added or removed on code lines; composer and pubspec are unchanged.
   - **Public no-login routes:** 0 new. There are 8 new routes, all authenticated:
     - project-board: repair-teams/jobs, appointments, and review GET/POST
     - jobs/{job}/portfolio, and photo label/approve/withdraw
   - **Google/Meta writes:** 0 new. app/Support/Social has 0 files changed.
   - **Data handling /privacy/ may want to name:**
     - **Job photos on websites.** A project job's In Progress photos are labelled Before/After. A pair a staff member approves (after a no-faces / no-house-numbers check) is served through the EXISTING public `v1/web/plugin/before-after` feed to the company's WordPress before/after widget, the same path inspection pairs already use. These are photos of customers' properties, published only on approval.
     - **New columns:** jobs.appointments (JSON: visit time, team/technician, items), jobs.pm_review (JSON: quality/financial sign-offs with notes and who signed), and a "joined Project Management" marker.
     - **Permission:** tasks.open_locked granted to the Lead Manager role (opens locked tasks without the authenticator; every unlock is audited).
     - **Missed-call texts:** "Missed call – text the caller" was paused 11-30 after it texted answered callers. The fix (0679) only texts on a settled call record; the rule stays off until Jose re-enables it.
     - **Duplicate leads:** 965 RingCentral duplicate leads were folded into their Google LSA twin (messages moved, empty copies deleted; dump kept). STOP opt-outs are per phone number and were already honoured.
     - **Automations:** organization-wide rule texts now send from the customer's company number (they were failing); the after-call booking text now skips non-enquiries.

3. **Row counts (prod):**
   - training_attempts 59, training_progress 83, training_assignments 12 (unchanged).
   - phone_ring_groups 6; numbers resolving to a group: 6 of 15 (unchanged).
   - Scheduled Jobs: Triplex Group 80, 0 outside Triplex (unchanged).
   - LSA leads 57,014, all with a remote_id.
   - A 7th social publisher: no.
   - chats 23, chat_messages 49; chat_blocks 1, chat_reports 2 (0 reviewed).
