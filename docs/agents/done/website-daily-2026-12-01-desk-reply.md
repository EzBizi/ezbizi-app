# Website daily 2026-12-01: desk reply (measured 2026-12-01 ~23:50 UTC)

1. **Live since 0680 (b10e833bd): 5 releases, live now 0689 (f490d5600).**
   - Deployed: 0683 (b04a7e7e8), 0684 (4e62aecbf), 0686 (f8d720011), 0688 (a99c8e78e), 0689 (f490d5600).
   - Never built, folded into the next release: 0681 (precheck stop for the LeadsGlanceTest month-boundary fix), 0682 (box gate: test DB connection dropped), 0685 (precheck: Fleet tour), 0687 (hotfix from a side branch; release.sh refused it).
   - Rolled back: 0.
   - 0690 is cutting now (desktop stays online through the 5 pm clock lock; request timeout). Nothing in it for /privacy/ beyond item 2 below.

2. **`git diff b10e833bd..f490d5600`** (274 files, +17035/−4029; app/config/routes/client/lib/database: 168 files):
   - **New hosts:** 0 called. The only new https host on a code line is `www.tiktok.com`, used as a link to a published post (`/@handle/video/id`), not a call.
   - **OAuth scopes:** 0 changed. TikTok connect now always shows TikTok's permission screen (`disable_auto_auth=1`); same scopes.
   - **Processors/SDKs:** 0 new; composer and pubspec are unchanged. Stripe (already listed) gains refunds: staff refund an invoice payment from EzBizi, and a refund made in the Stripe Dashboard is recorded.
   - **Public no-login routes:** 0 new. 36 new routes, all behind auth:sanctum (measured on prod via route middleware). They cover Ask EzBizi threads, HR (My Info, change requests and approvals, HR tasks, end of employment), Fleet lists and the invoice refund.
   - **Google/Meta writes:** 0 new. The MetaAdInsights change only assigns campaigns to a branch by city name, on our side.
   - **Data handling /privacy/ may want to name:**
     - **Ask EzBizi** (Merav, Eve and admins): staff questions and attached pictures go to xAI Grok, the AI processor already used for staff Q&A. Threads are stored (table ask_threads). A thread can be turned into a staff suggestion.
     - **HR self-service:** staff edit their own My Info and emergency contacts. Changes that need approval are stored as hr_change_requests and decided by the manager or HR. Also new: HR task lists per person, and end-of-employment details on employment events.
     - **Monitoring › Files:** an admin with the new grant can send a file to a staff computer (profile folders only, no executables, no overwrite, authenticator lock).
     - **Reviews:** a review can be linked to a job automatically (job_matched_by records whether it was automatic or by staff). A new automation adds a Complaint tag to the job in EzBizi and Workiz when a complaint is recognised.
     - **Missed-call texts:** re-enabled after the fix (texts only callers whose call record settled as missed).
     - **Monday:** 11 more Monday boards imported and kept in sync (Monday is already listed).

3. **Row counts (prod):**
   - training_attempts 59, training_progress 83, training_assignments 12 (unchanged).
   - phone_ring_groups 6; numbers resolving to a group: 6 of 15 (unchanged).
   - Scheduled Jobs (scheduled_for set, not soft-deleted, no workiz_jobs row): Triplex Group 80, 0 in any other org (unchanged).
   - LSA leads (source local_services) 57,278, all with a remote_id.
   - A 7th social publisher: no. app/Support/Social/Publishing has the same publisher classes; TikTokPublisher was only modified (post link).
   - chats 23, chat_messages 53 (+4); chat_blocks 1, chat_reports 2 (0 reviewed).
   - New tables: ask_threads 0, hr_change_requests 0, hr_tasks 0.
