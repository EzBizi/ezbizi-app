# Website daily 2026-11-28: desk reply (measured 2026-11-29 ~00:10 UTC)

1. **Live since 0665 (b201db3cd): 3 releases, all deployed. Live now 0668 (137d944a0).**
   - 0666 (d0a18aa4a), 0667 (0f9e1cf0e), 0668 (137d944a0).
   - Folded: 0. Rolled back: 0.

2. **`git diff b201db3cd..137d944a0`** (37 files, +2706/−511; app/config/routes/client/lib/database: 22 files, +2220/−481):
   - **New https hosts:** 0. (One app.ezbizi.com line was rewritten.)
   - **OAuth scopes:** 0 new. **Processors/SDKs:** 0 new (composer and pubspec unchanged).
   - **Public no-login routes:** 0 new. There are 7 new routes, all authenticated:
     - Chat (inside the signed-in API group): GET/POST chat/blocks, DELETE chat/blocks/{user}, POST chat/messages/{chatMessage}/report, GET chat/chats/{chat}/changes.
     - Staff (v1/staff, staff-auth-host + sanctum): GET chat-reports, POST chat-reports/{report}/review.
   - **Google/Meta writes:** 0 new. **app/Support/Social:** 0 files changed, 0 added.
   - **Data-handling changes (2 migrations):**
     - chat_blocks (new table): who blocked whom. It is retained with its parent (StatesRetention).
     - chat_reports (new table): reporter, sender, reason, an optional note and a **copy of the reported message body**, plus who reviewed it. It is registered as personal data (HoldsPersonalData) and retained with its parent. Users are nulled on delete.
     - chat_members.favorite_at (new column).
     - App Review 1.2 (UGC): a reported message goes to the Development › Chat reports queue for EzBizi staff. A block hides that colleague's messages, calls and notifications from the blocker (system lines stay), and a direct chat with them takes no sends until unblocked.

3. **Row counts (prod):**
   - training_attempts 59, training_progress 83, training_assignments 12 (unchanged).
   - phone_ring_groups 6; numbers resolving to a group: 6 of 15 (unchanged).
   - Scheduled Jobs: Triplex Group 80, 0 in any other org (unchanged).
   - Local Services leads 56,604, all with a remote_id (was 56,601).
   - A 7th publisher class: no.
   - chats 17, chat_messages 26 (unchanged).
   - chat_blocks 0, chat_reports 0, favorites 0.
   - Plaid: 0 / 0 / 0.
