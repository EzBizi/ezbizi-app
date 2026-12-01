# HR: a screen spec for each BambooHR piece (UI/UX, 2026-12-01)

These specs build on gallery 217 (`docs/previews/hr-information-architecture.html`): option 1 for the tabs, option B1 for the person record, and phones 4 and B4. The first part (shipped on `session/uiux-hr`) does three things:

- It groups the HR tabs: **Dashboard · People · Hiring (Candidates, Invitations) · Onboarding (Joining, Task lists) · Contracts · Payroll**.
- It rebuilds the person record on the Leads header A layout: identity row, stage bar (Onboarding → Active → Leaving → Former) and 10 sections. The sections are **Overview** · Personal · Job & pay · Time off · Documents · Onboarding · Performance · Equipment · Notes · Access.
- It makes the HR Dashboard's first card **Waiting on me**.

Each piece below says where it goes, what it draws and what it needs from the API. Build the server first. Send the client to UI/UX, or build it yourself to this spec and send UI/UX the SHA for review before the desk merges it.

## Rules every piece follows

- **Search bar on every list.** Where the list is paged, the search runs on the server with a `q` parameter.
- **Branch pickers say "Company · Branch".** Use `branchOptions()` or the scope list from `/hr/people/scope-options`. A bare branch name is never acceptable.
- **No dialogs.** An editor or form opens in its own pane, with a back arrow, inside the tab. A confirmation is a second tap, or `confirmInPanel`. Never use `showDialog`, `AlertDialog` or a popup `DropdownButton`.
- **Dates use the reader's format.** Pass dates through `DisplayFormats.formatDate`. Never show the raw `2026-12-03` from the wire.
- **Sibling cards are the same height.** Use `IntrinsicHeight` plus `stretch`, and add a test that asserts equal heights.
- **A new tab or pill gets its own `TabDefinition`**, labelled with the exact word shown on screen. Use `within:` for its group. Add a grant migration for the roles that held the old place, a walkthrough in `operations_tours.dart`, and a line in `client/test/fixtures/module_tabs.json`.
- **Empty states are one sentence that names the next thing to do.** Never draw a tab before its first screen exists.

## 2 · End employment

- **Where:** a filled button "End employment" on the person header while their stage is Active. It is the primary button, so it is the only filled one. It also appears in the ⋯ menu.
- **Screen:** a pane inside the record, not a dialog, titled "End employment". It holds:
  - last day (date)
  - type: Resigned · Let go · Contract ended (a segmented button)
  - reason (text)
  - eligible to rehire (a switch)
  - reassign their direct reports to (a person picker with a search, shown only when they have reports)
  - "Start the offboarding list" (a switch, on by default)
  - a note
  - Save, which shows "Not saved yet" until it is saved
- **After:** the stage bar reads **Leaving** until the last day and **Former** after it, and the header's filled button becomes "Rehire". The Overview shows "Last day {date}" and the open offboarding steps.
- **API:** `POST /hr/people/{id}/end-employment` with `{last_day, type, reason, rehire, reassign_to, start_offboarding, note}`. The person payload gains `ending: {last_day, type, rehire}` or null, and `terminated_on`. The stage reads `ending` (Leaving) and `is_active=false` (Former). Fire the trigger `person.employment_ending`.

## 3 · Expiry reminders

- **Where:** a card on the HR Dashboard, "Expiring in 30 days". It sits beside Waiting on me, the same height. On the record, the Overview's "What needs doing" already lists expiring certifications (built). Documents keeps the amber and red tags.
- **Card:** one row per document: the person's name (opens their record), what it is, the date, and a tag showing days left (amber) or "Expired" (red). Add a search box once there are more than 5 rows. The window is a choice of 30, 60 or 90 days, as a segmented button.
- **Automations:** a trigger `hr.document_expiring` with `days_before` (the reminder itself lives in Automations). Its placeholders, such as `{{person_name}}`, `{{document}}` and `{{expires_on}}`, must be added to the trigger's catalogue so they show in colour in the template box.
- **API:** `GET /hr/expiring?days=30&q=`, which covers certifications plus any custom table that has a date column marked as an expiry date (#4).

## 4 · Custom fields and tables (write-ups, incidents, injuries, sizes)

- **Where:** a new **Settings** tab (TabDefinition `settings`, label "Settings") with the pill **Fields & tables**. Approvals (#6) becomes its second pill.
- **Settings screen:** a list of fields and tables with a search. Each row shows the name, which record section it appears in (Personal, Job & pay or Documents) and its type. "Add a field" and "Add a table" open an in-pane form:
  - name
  - section, as a segmented button
  - type: text, number, date, choice or yes/no
  - for a date: "this is an expiry date" (it feeds #3)
  - for a choice: its options
  - for a table: its columns, each with the same types
- **On the record:**
  - A field sits in its section, after the built-in boxes, under a "More" heading.
  - A table is its own part in its section, with its heading, an "Add" button and rows that are edited in place.
  - Write-ups, Safety incidents and Injury reports go in **Documents**. Sizes go in **Personal**.
- **Seed** these as tables, switched off, for the organisation to switch on:
  - Write-up (date, description, approved by)
  - Safety incident (date, severity, job, supervisor, notes)
  - Injury report (date, job site, description)
  - Sizes (shirt, pants, boots)
- **API:** `hr/fields` and `hr/tables` (CRUD). The person payload gains `custom: {field_id: value}` and `tables: {table_id: [rows]}`.

## 5 · Time-off types, holidays and Who's out

- **Where:** **Work Hours** (its home since Jose's 09-24 ruling). Work Hours › Settings gets "Time-off types" and "Holidays". Work Hours › Paid Time Off gets a **Who's out** calendar, by week or month, with a Company · Branch filter and a search.
- **HR:** the Dashboard shows a small "Who's out today" card that reads Work Hours (built when #5 ships). The record's Time off section shows a balance for each type.
- **API:** owned by Work Hours. Ask its owner before you build it.

## 6 · Approval chains and approvals inbox

- **Where:**
  - Chains: Settings › **Approvals**. Each kind of request (time off, change, offer, write-up) has an ordered list of approvers: their manager, a role, or a named person. Edit it in the pane, and reorder steps with arrows rather than by dragging.
  - Inbox: **Dashboard › Waiting on me**, the card shipped in this build. Each request is a row with a tag for its kind, the person, a summary, ✓ and ✕. Tapping ✕ opens a reason box in place. The count shows on the Dashboard tab chip.
  - On the record: the request also shows on that person's Overview, under "What needs doing", with the same ✓ and ✕.
- **API:**
  - `GET /hr/approvals/mine?q=` returns `[{id, kind, person_id, person, summary, submitted_at, step}]`.
  - `POST /hr/approvals/{id}/approve`.
  - `POST /hr/approvals/{id}/deny {reason}`.
  - `HrMyTasksCard` becomes the card for both lists. Extend `/hr/tasks/mine` or add the approvals beside it, and keep one card.

## 7 · Self-service change requests

- **Where:** Your account › **My HR** (the person's own view): "Request a change" offers address, bank account, emergency contact, legal name and other.
- **Screen:** a pane showing the current value and the new value. Sending it reads "Sent to {approver} for approval". Their own pending requests are listed under it, with their status.
- **Approver:** it arrives in Waiting on me (#6). Approving writes the value onto the record and keeps an audit row.
- **API:** `POST /me/hr-changes {kind, value}` and `GET /me/hr-changes`. It uses the chain from #6.

## 8 · Offer, sign, hire

- **Where:** Hiring › Candidates. Open a candidate and the filled button is **Make offer** (header A on the candidate as well).
- **Screen:** an offer pane with:
  - role
  - Company · Branch
  - pay
  - start date
  - contract template (from Contracts)
  - expiry of the offer
  - a preview
  - "Send for signature"
  
  The candidate's stage bar reads **Applied → Interview → Offer → Hired**.
- **After signing:** "Hire" creates the person at stage Invited (the invitation path that exists today), and the onboarding list starts as it does on acceptance.
- **API:** `POST /recruiting/applicants/{id}/offer` and `POST /recruiting/offers/{id}/hire`. Fire the triggers `offer.signed` and `offer.declined`.

## 9 · Careers page and application builder

- **Where:** Hiring › **Openings**, a new pill before Candidates. Hiring › **Careers page** comes after Invitations.
- **Openings:** a list with a search and status chips (Draft, Open, On hold, Filled). Opening one shows:
  - the posting
  - the application form builder: each standard question as a switch, custom questions, and a preview
  - the pipeline steps
  - the email sent at each step, using `{{candidate_name}}` placeholders in the coloured box
- **Careers page:** the public URL, which can be copied, plus the embed code, the logo and colour, and a live preview. Applications land in Candidates with source "Careers page".
- **API:** `recruiting/openings` (CRUD), a public `GET /careers/{org-slug}` and a public `POST /careers/{opening}/apply` (rate-limited, with a CAPTCHA-free honeypot).

## 10 · First-day info

- **Where:** Onboarding › **First day**, a third pill. Each Company · Branch has one template:
  - where to go (an address that opens in maps)
  - when to arrive
  - who meets them (a person picker)
  - what to bring
  - parking
  - a free note
- **Shown:** in the new hire's onboarding packet (onboarding_form), on its first page, and on their record's Onboarding section.
- **API:** `hr/first-day` with `?scope=` (GET and PUT for each place).

## 11 · Reviews and 1:1s

- **Where:** a new **Performance** tab (after Contracts) with the pills **Reviews** and **1:1s**. On the record it is the **Performance** section, which already holds Training.
- **Reviews:** cycles (probation at 30, 60 or 90 days, and yearly). Each review shows the person, the reviewer, the due date, a status chip and a search. Opening one shows a form with ratings for each question and a comment, then sign-off by the reviewer and then the person.
- **1:1s:** a list of meetings for each manager–report pair. Each has a shared agenda, notes and action items that tick off.
- **API:** `hr/reviews` and `hr/one-on-ones`. Fire the trigger `review.due`.

## 12 · Shift board

- **Where:** **Work Hours › Shifts**, which belongs to Work Hours.
- **Screen:** a week grid of people against days, with Company · Branch and role filters and a search. Each cell shows a shift chip. A threshold row shows the people needed against the people booked: red when short, amber when exactly met. Open shifts can be claimed from a technician's phone, with an approval step (#6).
- **API:** owned by Work Hours. Ask its owner before you build it.

## 13 · Announcements and kudos

- **Where:** cards on the HR Dashboard. "New announcement" is the Dashboard's only filled button. It opens a pane with title, body, audience (Company · Branch or role), pin and expiry. Kudos come from a "Give kudos" chip on any person (the ⋯ menu on the record, and a row on the Dashboard). Kudos received show on the record's Performance section.
- **Rule:** an announcement is never emailed by default (Jose's mail policy). Push and in-app only, unless the author ticks "also email".
- **API:** `hr/announcements` and `hr/kudos`.

## 14 · Mass sign

- **Where:** the Contracts tab becomes **Documents**, with the pills **Contracts · Mass sign · Signed**. Rename the `contracts` TabDefinition label to "Contracts" inside the group `Documents`, and add `mass_sign` and `signed` with a grant migration.
- **Mass sign:** a three-step pane. First, choose the document. Second, choose the people, by Company · Branch, role and a search, with a count. Third, review and send. Sends in progress show as one row each, with "12 of 30 signed" and a link to chase the rest.
- **Signed:** every signed document with a search and filters by document, person and date. Each one can be downloaded.
- **API:** `POST /hr/mass-sign`, `GET /hr/mass-sign/{id}` and `GET /hr/signed?q=`.

## 15 · Background and MVR checks

- **Where:** in the record's ⋯ menu, "Request background check". This opens a pane with the provider (once one is connected under Integrations), the package and the consent link. The candidate's header also offers it before an offer is made.
- **Result:** a part called **Checks** inside the record's Documents section, with its status (requested, in progress, clear, consider) and the report link. Never store the report file if the provider hosts it, the same rule as call recordings.
- **Legal:** the consent wording is Jose's call. Ask him once, with the provider's draft.

## 16 · Payroll (embedded provider)

- **Where:** the Payroll tab becomes **Pay & benefits** with the pills **Payroll · Benefits** (and **Global** for #18). Rename it once a second pill ships. Today's Payroll table stays as the first pill.
- **Screen:** after the provider is connected, its pay-run view embedded in the pane. Before it is connected, a one-sentence empty state with "Connect payroll" (the connect flow finishes its own setup, per Jose's 11-12 rule). The person's pay and tax setup goes in Job & pay.
- **Billing:** the tenant pays the provider directly (tenant billing belongs to the tenant).

## 17 · Benefits

- **Where:** Pay & benefits › **Benefits**. It holds the plans (each with carrier, cost to the employee and the company, and who may enrol), an open-enrolment window, and the enrolment status for each person with a search. On the record, Job & pay gains a **Benefits** part.
- **Self-service:** the person enrols from Your account › My HR during the window.

## 18 · Global employment (EOR)

- **Where:** Pay & benefits › **Global**, drawn only for an organisation that switches it on (a module setting). It is a list of people employed through the EOR provider, by country, with their status. On the record, Job & pay shows "Employed through {provider} in {country}".
- **Not before** #16 ships with a provider that offers EOR.

## Notes on #1, from the UI/UX review (fixed on `session/uiux-hr`)

- The record's Tasks section was a `ListView` inside the record's scroll, so it got unbounded height and could not render. It is now a column, inside Onboarding.
- Due dates showed the raw `2026-12-03`. They now use the reader's format.
- There was no search on My tasks, a person's steps or the lists. All three now have one.
- Removing a step or a template took one tap. It now takes two.
- The template form had no way to set Company · Branch, role, full or part time, a named person, or details, although the API takes all of them. It also had no edit. The lists now open in a form in place (Onboarding › Task lists) that has every field, plus edit and remove.
- My tasks hid load and tick errors. It now shows them, and each person's name opens their record.
- **Server, for you:** `GET hr/task-templates` checks `hr.records.view`. The pill is now `hr.task_lists.view`, so accept either of the two.
