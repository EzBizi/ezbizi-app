# Website daily 2026-12-02: desk reply (measured 2026-12-03 ~00:10 UTC)

1. **Live since 0689 (f490d5600): 7 releases, live now 0696 (43e89a6cf).**
   - Deployed: 0690 (060010192, 12-02 00:06), 0691 (a9afa874b, 14:36), 0692 (4c7573e89, 16:08), 0693 (42a85141f, 17:33), 0694 (ea7884654, 19:34), 0695 (782396b40, 21:26), 0696 web (43e89a6cf, 23:19).
   - `readlink /var/www/ezbizi-current` = `20261202231919-43e89a6cf1aa`. The box keeps 5 release folders (0692 to 0696, times match the list); 0690 and 0691 are already pruned, so their times come from version_history.dart only.
   - Folded: 0. Rolled back: 0.
   - Natives for 0696: Windows, Android (Play production, review pending), iOS EzBizi (uploaded) and macOS built. At 00:05 UTC EzTech iOS was archiving; EzTech's Play upload got a 403 (as in 0695); EzChat not started yet. 0696 has no `deployed:` time in version_history yet.

2. **`git diff f490d5600..43e89a6cf`** (1302 files, +21042/−4518; app/config/routes/client/lib/database: 135 files):
   - **New hosts:** 0. No new http(s) host on any added line in app, config, routes, client/lib or database.
   - **OAuth scopes:** 0 changed.
   - **Processors/SDKs:** 0 new. composer unchanged; pubspec adds only logo assets. image_picker and record were already dependencies. Stripe webhook check now also takes Stripe's v2 "thin" events (same Stripe).
   - **Public no-login routes:** 0 new. Prod route:list: 100 routes without auth:sanctum on 0696, 100 on 0692. New since 0689, all behind auth:sanctum: `GET invoices/payments-accounts`, `POST ask/threads/dictate`, `PATCH ask/threads/{thread}`, `POST ask/threads/{thread}/actions/{message}`, `POST ask/threads/{thread}/to-build/{message}`. Removed: the two `ask/threads/{thread}/suggestion` routes.
   - **Google/Meta writes:** 0 new code paths. WhatsAppGroups now posts staff reports to EzChat first and stops the WhatsApp copy once the person opens them there, so Meta gets fewer sends. `open_jobs_update` is not in 0696: no match in the 0696 code or on the box; the only mention is a test in 67186c743, merged to main after 43e89a6cf.
   - **Data handling /privacy/ may want to name:**
     - **Ez AI (Ask EzBizi):** questions go to xAI Grok (already listed). **Attached images are NOT sent to xAI**: `AskEzBiziController::turn` sends file names only, `$named = ' [attached: '.implode(', ', array_column($files, 'name')).']'`, into `route()` and `AppAsk::answerWithMedia()`; files are stored and shown in the thread. Actions: the model proposes an EzBizi API write, the asker taps Confirm, and it runs as that person (their permissions, 2-minute token) and is logged in the audit log (`ask_ezbizi.action`). "Send to Build" sends a thread to the EzBizi team. Prod: ask_threads 13 (6 assistant, 7 build).
     - **Mic dictation:** audio goes to the box's own Whisper (`CallTranscripts::whisperSegments` runs a local Python process). The audio is kept in a temp file for that run only and never stored. No third party.
     - **Photo Library / Take Photo** picker on phones for attachments (image_picker, already a dependency).
     - **Chat bodies encrypted at rest** (app key): prod chat_messages 229 of 229 bodies stored encrypted; chat_reports are encrypted the same way.
     - **Stripe per branch:** a payee can be a branch, not just the company, and Settings › Integrations has a Stripe card. Prod payment_accounts 0.
     - **Workiz service plans:** plan templates and clients' plans are read through the Workiz web session (read-only, daily 06:20) into workiz_records: service_plan 30, client_plan 82. Memberships can be marked offered (offered_at): memberships 2, offered 0.
     - **Exclude from rating:** staff can leave a call out of score averages, with a reason in their own words (listed as personal content, erasable). Prod: 1 row.
     - **EzChat bot:** one inactive bot user per org (prod 1) posts reports and answers staff questions written to it. Those questions go to Grok through StaffAnswer, the existing staff Q&A path.
     - **Texting line** (phone.texting_line): automatic texts go from the line chosen in this setting, never from a person's line. If none is set, nothing is sent and the reason is shown. Prod: 1 setting row.
   - **EzChat "Delete my account":** in code. `main_ezchat.dart` You tab shows `DeleteAccountCard` above Sign out (added 29ffcb62e, 0671). The EzChat Android build is the same project with EZBIZI_APP=ezchat (release.sh companions). The latest EzChat Android build in the logs, 0695 (782396b40, which has the card), went to Play **internal**, not production. EzChat for 0696 had not started when measured. What is on Play production for EzChat: not measured.

3. **Row counts (prod):**
   - training_attempts 59, training_progress 83, training_assignments 12 (unchanged).
   - phone_ring_groups 6; numbers resolving to a group: 6 of 15 (unchanged).
   - Scheduled Jobs (scheduled_for set, not soft-deleted, no workiz_jobs row): Triplex Group 80, 0 in any other org (unchanged).
   - LSA leads (source local_services) 57,764 (+486), all with a remote_id.
   - A 7th social publisher: no. app/Support/Social/Publishing has the same files as at 0689; no file in it changed in this range.
   - chats 30 (+7), chat_messages 243 (+190); chat_blocks 1, chat_reports 2 (0 reviewed).
   - New tables: ask_threads 13 (+13), hr_change_requests 0, hr_tasks 0.
