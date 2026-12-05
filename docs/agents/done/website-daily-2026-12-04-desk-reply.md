# Website daily 2026-12-04: desk reply (measured 2026-12-05 ~00:05 UTC)

1. **Live since 0704 (ac59edc93): 0705 to 0709, all five live. Live now: 0709 (985f20141).**
   - Box release folders (the box clock is UTC; each folder's client/VERSION matches its number):
     - 0705 (98dc2152c, 12-04 15:28)
     - 0706 (73e9afe4f, 17:01)
     - 0707 (22abd3ca6, 18:44)
     - 0708 (265038e6f, 21:47)
     - 0709 (985f20141, 23:35)
   - `readlink /var/www/ezbizi-current` = `20261204233515-985f20141976-F4sMUU`. The box keeps 5 folders, now 0705 to 0709; 0704's folder is pruned.
   - The `deployed:` times in version_history for 0705 to 0708 match the folder names, so they are UTC. Up to 0703 they were ET.
   - Rolled back: 0.
   - Natives:
     - 0708 uploaded EzTech and EzChat Android to Play production and their iOS builds to TestFlight. Their Apple App Store and Google review state is not measured.
     - 0709 natives are still building, so not measured.
     - EzCall is not public. Android is a Play app record (the build was uploaded to internal testing, then moved to a production draft without the background-location permission). Its review is held for the foreground-service demo video and the IARC content rating, both Jose's. iOS is on TestFlight.

2. **`git diff ac59edc93..985f20141`** (118 files, +6666/−763; app/config/routes/client/lib/database: 69 files, +4517/−607):
   - **New hosts:** 0. No URL hosts appear on added lines.
   - **OAuth scopes:** 0 changed.
   - **Processors and SDKs:**
     - pubspec adds `mek_stripe_terminal 5.6.0` (the Stripe Terminal SDK) and `permission_handler 12.0.1`; composer is unchanged.
     - New Stripe calls, on the existing Stripe Connect accounts: Terminal connection tokens, scoped to the account's location, and `card_present` PaymentIntents.
     - **Tap to Pay (020da83b0) is now live:** it is an ancestor of 985f20141.
   - **Public no-login routes:** 0 new URIs.
     - Prod `route:list` on 0709: 100 routes without an auth middleware, 3 of them framework routes (`sanctum/csrf-cookie`, `GET`/`PUT storage/{path}`). This count was made differently from 12-03's, so the two are not comparable.
     - None of the new routes is among them. New routes, all behind auth:sanctum: `ezpay/terminal/connection-token`; `jobs/{job}/terminal-payment` plus `/{intent}` and `/{intent}/cancel`; `jobs/{job}/timeline`; `roles/hierarchy` GET/PUT; `roles/{role}/titles` POST; `role-titles/{title}` DELETE; and the ask thread `{thread}/to-suggestion/{message}`.
     - The Monday parity schedule's batch size went from 2,000 to 5,000 items; the cadence is unchanged.
   - **Google writes:** 0 new. **Meta writes:** 0 new.
   - **Data handling /privacy/ may want to name:**
     - **Tap to Pay and Bluetooth readers in EzTech (Stripe Terminal):**
       - A technician takes a card on their phone (NFC) or on a Stripe M2 reader. The card is read by Stripe's SDK and goes to Stripe; EzBizi never sees or stores the card number.
       - The payment lands on the job's invoice, on the business's own Stripe account, minus the platform application fee.
       - When the business's `ezpay.receipts` setting is on, Stripe emails the receipt to the invoice's first bill-to email.
       - Android permissions: Bluetooth scan (`neverForLocation`) and Bluetooth connect, for the reader. Prod: payment_accounts 1, invoice_payments 0.
     - **EzCall:** removed `FOREGROUND_SERVICE_LOCATION`, so EzCall no longer asks for location in the background.
     - **Changing a person's sign-in email (HR, 0705):**
       - An admin can change someone's sign-in email. The old address is told, the new address must confirm it (`email_verified_at` is cleared), and the change is audited (`user.email_changed`, before and after).
     - **Company hierarchy (0707):**
       - Every active member of an organization can see its roles and titles, and the names and avatars of the people in each role. No emails or phone numbers are shown.
       - Prod: role_titles 1, users with a title 3, roles linked 23.
     - **Job Timeline (0705):** shows a job's history to people who can already open that job. No new data is collected.
     - **EzAI "Send as a suggestion" (to-suggestion):** turns a message the user wrote into a Suggestion, which goes to the EzBizi team with its attachments.
     - **Dashboard default per role (0709):** a new `roles.dashboard_template` column. It stores layout names only.

3. **Row counts (prod, read-only):**
   - training_attempts 59, training_progress 84, training_assignments 12 (all unchanged).
   - phone_ring_groups 6; numbers resolving to a group: 6 of 15 (unchanged).
   - Scheduled Jobs (scheduled_for set, not soft-deleted, no workiz_jobs row): Triplex Group 82 (+1), EzBizi Demo 1 (new), 0 in the other 12 orgs (14 orgs in total).
   - LSA leads (source local_services): 58,362 (+378), all with a remote_id.
   - Timestamp clusters of 7 or more LSA rows sharing one created_at: 1,040.
     - This is the first time it was measured, so there is no delta.
     - Examples: 2026-08-31 14:13:25 ×8; 2026-09-03 17:17:50 ×17, 17:17:51 ×53, 17:17:52 ×34 and 17:17:53 ×7.
     - These look like the bulk imports, but that is not verified per row.
   - A 7th social publisher: no. No file in app/Support/Social/Publishing changed in this range.
   - chats 39, chat_messages 521 (+122), ask_threads 44 (+6), hr_change_requests 0.

4. **Natives:**
   - EzTech: 0708 Android was uploaded to Play production and iOS to TestFlight. Whether either has passed review is not measured.
   - EzCall: a Play app record exists, with a production draft. It is not submitted; it is waiting on Jose for the demo video and the IARC content rating.
