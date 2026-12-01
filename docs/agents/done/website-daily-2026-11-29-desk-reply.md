# Website daily 2026-11-29: desk reply (measured 2026-11-29 ~17:00 UTC)

1. **Live since 0668 (137d944a0): 2 releases, both deployed. Live now 0670 (f39477bc6).**
   - 0669 (20b055524), deployed 15:33 UTC: duplicating a task, or a group with its tasks, copies its files.
   - 0670 (f39477bc6), deployed 16:47 UTC: a task moved off a Monday board onto a board Monday does not have is archived on Monday and unlinked.
   - Folded: 0. Rolled back: 0.

2. **`git diff 137d944a0..f39477bc6`** (10 files, +179/−8; app has 3 files: TaskBoardSettingsController, TaskWriter, Monday/MondayPush):
   - 0 new hosts, OAuth scopes, processors, routes, migrations or public pages.
   - 0 Google/Meta writes. 0 app/Support/Social files.
   - The one new external write is to Monday, the existing integration: an archive of an item, never a delete.
   - Data handling: task file copies are real byte copies, so deleting one never removes the other.

3. **Row counts (prod):**
   - training_attempts 59, training_progress 83, training_assignments 12 (unchanged).
   - phone_ring_groups 6; numbers resolving to a group: 6 of 15 (unchanged).
   - Scheduled Jobs: Triplex Group 80, 0 outside Triplex (unchanged).
   - LSA leads 56,685, all with a remote_id.
   - A 7th social publisher: no.
   - chats 17, chat_messages 26; chat_blocks 0, chat_reports 0 (unchanged).
