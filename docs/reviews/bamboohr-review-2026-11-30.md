# BambooHR product review: what EzBizi HR should adopt (2026-11-30)

Source: read-only walk of the `a1chimney.bamboohr.com` 7-day trial (sample data, HR-admin login).
Nothing was saved, submitted, approved, sent or enrolled. Forms and dialogs were opened only to
see their fields, then cancelled. No employee personal data is copied here.

EzBizi evidence comes from reading `H:\Development\EzBizi` (paths are relative to that root).

Trial limits. Payroll, Managed Payroll, Global Employment, Employee Community, Retirement Savings
and HR Consulting are sales pages in the trial. eNPS and Apps cannot be switched on in a trial.
For those areas the inventory records what the product offers, not a working screen.

---

## 1. Feature inventory

### 1.1 Shell and navigation

- **Left navigation:** Home, My Info, People, Hiring, Reports, Files, Payroll, Compensation,
  Time & Attendance, Benefits, Recognition, Ecosystem, Global Employment. Resources, Settings and
  My Account sit at the bottom.
- **Top bar:**
  - Global search ("Quick access to the directory").
  - Inbox with an unread count.
  - **Ask**, an AI assistant (BETA). It answers from employee profiles, the org chart and uploaded
    policy documents, and it respects access levels. Suggested prompts: "upcoming company holidays",
    "my PTO balance", "who's out today".
- **Resources panel:** Help Center, Step-by-Step Guides, Live & Self-Paced Learning, Chat With Us,
  BambooHR Services, Submit a Support Request.

### 1.2 Home (dashboard)

- **Header:**
  - A "New..." menu (New Employee, New Report).
  - An **Edit** mode with drag-and-drop widgets. Widgets can be removed, and an "Add Widgets" tray
    offers Age, Benefit Enrollments, Candidates With Offers, Data Hygiene, Department, Division,
    Employment Status, Ethnicity, Gender, Length of Service and Time to Hire.
- **Default widgets:**
  - **My Time:** a Clock In button with a project picker; Today, This Week and Pay Period totals;
    a link to the timesheet.
  - **Time Off:** balance per type, a Request Time Off button, and a calculator icon that projects a
    future balance.
  - **My Stuff:** goals due, active and overdue trainings, and a benefits enrollment call to action
    with the deadline.
  - **What's happening:** a mixed feed of announcements, requests (with inline Approve/Deny for time
    off), signatures waiting, information-update requests, feedback given, and new applicants.
  - **My Direct Reports:** each report's next absence, start date or birthday.
  - Headcount, Turnover, and My Direct Reports charts.
  - **Celebrations:** birthdays and anniversaries.
  - **Cascading Goals:** percent complete for each company goal.
  - **Who's Out:** today, with a link to the full calendar.
  - **Company Links:** a curated list of links (Benefits, 401k, Health and so on), managed at
    `/dashboard/links`.
  - **Recognition:** points to give and points to redeem.
  - **Onboarding at <company>:** people already started who have overdue tasks, and people starting
    soon who are on track.
  - **Welcome New Team Member:** people starting today.
  - **Time Off Used:** a trend chart per type.
  - **Company Holidays:** the next holiday.
  - **Incomplete Trainings:** count of employees per training.
  - **People Without a Pay Raise** for 12+ months.
  - **Time Off Requests:** urgent versus other.
- **Full calendar** (`/calendar`): Week, 2-week or Month view; filtered by "My Circle"; colour-coded
  by leave type, with holidays shown.

### 1.3 Employee profile ("My Info" and any person)

**Header**
- Photo, name and title.
- **Request a Change** menu: Asset Request, Compensation, Employment Status, Job Information,
  Promotion. Each one is an approval workflow.
- **Actions menu:**
  - Request Signature.
  - Download Forms (W-4, I-9).
  - Manage Access (which access level this person has).
  - Request Background Check.
  - **View BambooHR as <person>** (impersonate to check permissions).
  - Reset User's Password.
  - Time & Attendance on or off for this person.
  - **End Employment** (Termination or Resignation).
  - Delete Employee.

**Left rail ("Vitals")**
- Work and mobile phone, email, social icons, local time and city, title, employment type,
  department, division, and employee number.
- Hire date with tenure shown as "3y - 3m - 28d".
- Manager card; direct reports with "View in org chart".

**Tabs.** Every tab has "Customize Layout" for admins, and admins can add custom tabs.

- **Personal:**
  - Basic info: employee #, status, first, middle, last and preferred name, birth date with age,
    gender, marital status, SSN, plus custom fields (tax file number, NIN, shirt size, allergies,
    dietary restrictions).
  - Address, contact phones and emails, social links.
  - Education: repeating rows.
  - Secondary language.
  - **Visa Information:** a dated table with date, visa, issuing country, issued, expiration, status
    and note.
- **Job:**
  - Hire date, ethnicity, EEO job category, veteran status checkboxes.
  - **Effective-dated tables:**
    - Employment Status: date, status, comment.
    - Job Information: date, location, division, department, teams, job title, reports to.
    - Compensation: date, pay schedule, pay type, pay rate, overtime exempt or non-exempt, change
      reason, comment.
  - Potential Bonus (annual % or $).
  - Bonus rows: date, amount, reason, comment.
  - Commission rows.
  - Equity grants: type, grant date, vesting start, quantity, strike price, vesting schedule,
    months, cliff.
  - Every table row is dated, so history is kept and the current value is the newest row.
- **Time Off:**
  - Balance cards per policy: hours available and scheduled, or "used YTD" for flexible policies.
  - Upcoming time off, including holidays.
  - **Balance History ledger:** every accrual period, proration, "milestone achieved", usage with
    the request note, manual adjustment with who and why, and a running balance. It can be filtered
    by type, and it can go negative.
- **Documents:** folders named Employee Uploads, Resumes and Applications, Signed Documents,
  Tasklist Attachments and Workflow Attachments. Upload works by drag and drop.
- **Performance:** sub-tabs 1:1s, Goals, Feedback and Assessments (see 1.11).
- **Recognition:** received and given.
- **Timesheet:**
  - Pay-period grid by day, showing time-off and holiday rows.
  - "+ Add Time Entry": entry type (Work Hours and others), start and end, project or task, several
    entries per day, and a day total.
  - A "Will be sent for approval on <date>" banner.
- **Benefits:**
  - Open-enrollment status (In Review, Not Started, the window, days left).
  - Per plan: enrolled or waived, employee and company cost per paycheck, who is covered, effective
    dates, carrier, and plan description.
- **Training:**
  - Upcoming, grouped by category, with due dates.
  - Completed, with totals for count, hours and credits.
  - "Record a Training": title, completed date, cost, credits, hours, instructor, note, attachments.
- **Assets:** a table with category, description, serial #, date assigned, date returned.
- **Notes:** free-text HR notes.
- **Emergency:** several contacts, each with relationship, primary flag, phones, email and address.
- **Custom tabs in this account** (built with Custom Tables):
  - Expense Tracking: date, category, note, receipt attached, finance approval, date reimbursed.
  - Mileage Reimbursement: date, destination, odometer start and end, allowance per mile, approval.
  - Certifications: type, issued, expiration.
  - Disciplinary/Write-Up:
    - Disciplinary Plan: date, description, approved by.
    - Safety Incidents: date, severity, project, supervisor, notes.
    - Injury Reports: injury date, job site, description.
- **Onboarding:**
  - Tasks for this person, grouped by task list, with assignee and due date.
  - "Add Task List(s)" imports a whole list.
  - New Task: name, assign to, task list, due date, description, attachments.
  - Only tasks assigned to the employee and due on or before the hire date appear in the New Hire
    Packet.
- **Offboarding:** the same task-list mechanics, for example HR (vacation payout, collect ID badge),
  IT (disable access), Manager (collect assets), with a completed section showing who completed
  each task.

**End Employment dialog**
- Effective date, type, reason, eligible for rehire, **reassign direct reports to**, comment.
- "Edits allowed for 3 months after the effective date"; after that the profile becomes read-only.
- **Post-Employment Access level:** former employees keep a login to view their own information
  and update their contact details.

### 1.4 People

- **List:**
  - Saved views ("All Employees"), Active versus All.
  - A column chooser (settings icon), sortable columns.
  - A filter panel: employment status, department, division, location, pay range, pay type, tenure,
    age, gender, ethnicity, and more.
- **Directory:** cards with title, department, location, local time, region, email, phones,
  "reports to", count of direct reports, and "View in org chart".
- **Org Chart:** "Jump to an employee", expand depth, Export.
- **New Employee form:**
  - "Customize Add Employee Form".
  - A **"Send this new employee a New Hire Packet"** toggle. When it is on, the personal-information
    fields drop out of the form because the new hire fills them in.
  - Sections: Compensation, Contact, Job (hire date, status, title, reports to, department,
    division, location), and an E-Verify/I-9 upsell (Mitratech).
  - **Self-service access:** an access level, or No Access.
  - Save, or **Save & Create New Hire Packet**.

### 1.5 Hiring (applicant tracking)

- **Header:** "View Careers Website" (a public `/careers` page that lists open jobs by department and
  location) and "Get Embed Code" (to embed job listings on the company site).
- **Job Openings list:** candidate count with "N NEW", job, hiring lead, created date, status (Draft,
  Open, On Hold, Filled, Canceled), and edit, delete or duplicate.
- **Create or Edit Job Opening, a 4-step wizard:**
  1. *Job Information:* posting title, status, hiring lead, department, employment type, minimum
     experience, compensation, location type (on site, hybrid, remote), rich-text description,
     internal job code.
  2. *Application Details:* a toggle for each standard question (resume, desired salary, address,
     cover letter, education, LinkedIn, referred by, college, date available, website, references,
     Twitter); custom questions; optional EEO capture (gender, ethnicity, veteran); preview.
  3. *Job Pipeline:* ordered steps for this job (New, then custom steps, then Offer, then Hired).
  4. *Automated Emails:* send a template automatically when a candidate enters a chosen status.
- **Job Boards tab:** Indeed and Glassdoor (free), ZipRecruiter, LinkedIn (paid boost).
- **Candidates:**
  - Global list with saved filters: job status, job, candidate status, star rating, application
    dates, source (Indeed, LinkedIn, ZipRecruiter, Facebook, ...), location, hiring lead.
- **Candidate record:**
  - 5-star rating, status dropdown, email and comment buttons.
  - Tabs: Candidate Info (resume viewer), Notes, Emails (two-way thread), Interviews, More.
  - "Send a Self-Scheduling Link" (interview templates plus calendar sync).
  - Comments and History.
  - Actions: Edit, Add to Talent Pool, Move Candidate (to another job), Delete.
  - The status menu groups Active statuses (Reviewed, Schedule Phone Screen, Phone Screened, Schedule
    Interview, Interviewed, Put on Hold, Checking References, Made an Offer) and Disqualified
    statuses (Not a Fit, Not Qualified, Over Qualified, Hired Elsewhere). Its two actions are
    **Create Offer Letter** and **Hire**.
  - Hire converts the candidate into an employee record.
- **Talent Pools:** named pools of candidates kept for later.
- **Mobile Hiring app** (iOS and Android).

### 1.6 Reports

- **Tabs:** Recent, Dashboards, Standard Reports, Benchmarks, Custom Reports, Signed Documents.
- **Standard reports:**
  - Background Checks.
  - Benefits: plan-year election summary, benefit summary, enrollment-window summary, election
    changes.
  - Compensation: pay by job title, department or location.
  - Data Review: 2-step login configuration, **Audit Trail**, **Change History**, **Missing Data**,
    **Point-in-Time**.
  - Employee Info: age profile, birthdays, EEO details, EEO-1, employment status history, gender
    profile, job history, years of service.
  - Headcount and Turnover: additions and terminations, turnover, headcount.
  - Hiring: candidate sources, candidate demographic reports, candidate funnel.
  - Payroll: last pay change, payroll change, payroll hours (and detail), salary history.
  - Performance & Culture: assessment progress, company or employee performance, eNPS, goals status,
    feedback status, wellbeing.
  - Recognition & Rewards: point changes, redemptions, balances.
  - Time Off: balances, schedule, used.
  - Time & Attendance: project pay rates, approved hours, project hours, timesheet entries.
- **Benchmarks:** your eNPS, turnover, age, gender, tenure and wellbeing against similar BambooHR
  companies.
- **Custom report builder:**
  - Choose a data source: Employee, Benefit Elections, Applicants, Recognition Core Values, Rewards,
    or Scheduling.
  - Pick fields from every profile tab: Personal, Job, Time Off, Benefits, Training, Assets, Notes,
    Emergency, custom tabs, Tasks, **Calculated** fields, Time Tracking, Project Pay Rates,
    Performance, Holidays, Employee Settings, Connected Applications, Recognition, Rewards.
  - Filters, grouping and sorting, chart type, a name, and save as "My" or shared as "Company".
  - Starting points: Work or Personal contact info, Birthdays, EEO, New Hires, Terminations, Job
    History, Trainings, Performance Assessments, Global Workforce.
  - A **Report Assistant (BETA)**: describe the report in words and AI builds it.
- **Signed Documents report:** each template with completed and pending counts and the date last
  sent.

### 1.7 Files

- Company file cabinet with folders (for example New Hire Forms, Company Files, Benefits), upload,
  sorting, bulk select, and download.
- **Signature Templates** section: PDFs turned into fill-and-sign templates (I-9, W-4, background
  check authorisation, handbook acknowledgement).
- **Per-file actions:** Request signature, Download, Share With Employees, Email Attachment, Edit
  Signature Template, Rename, Duplicate, Delete.
- **Send Signature Request:**
  - To all employees or only some, with a message to signers.
  - The completed document is filed in the employee's Signed Documents folder.
  - Requests expire after 180 days.
  - Pending signatures show in the signer's Home feed and Inbox.

### 1.8 Inbox (requests and approvals)

- **Folders:** Inbox, Approvals, Timesheets, Time Off Requests, Information Updates, Asset Request,
  Compensation, Employment Status, Job Information, Signatures, Onboarding, Completed, Sent.
- **Request detail:**
  - The subject employee with title and reporting line.
  - An **Edited versus Old diff** for every field.
  - Sensitive values (pay rate) hidden behind "Show".
  - "N Pending Approval" and Approve or Deny.
  - Prev/Next through the queue.
- **Timesheet approvals:** "Hours are ready for your approval", with an approval due date.

### 1.9 Compensation

- **Benchmarks:**
  - Match each job title to Mercer market data, or upload your own benchmarks.
  - Grouped by department and region, with a pay-range bar against each employee's rate, in several
    currencies.
- **Pay Grades & Bands:** per job family, grades (for example L1 to L5) with midpoint, range %, band
  min and max, the job titles mapped to each, and an employee count.
- **Planning (comp cycles):**
  - Cycles move through Draft and Live.
  - Setup steps: Details & Currency, Eligibility, **Approval Flows**, **Budgets** (pool $),
    Communications, Launch.
  - A timeline with a Recommendations window, then an Approvals window, then an effective date, a
    paycheck date, close, and communications.
  - A cycle worksheet where managers recommend raises and bonuses.
  - Health warnings, for example "A terminated employee still holds an approval seat".
- **Total Rewards:** a statement per employee showing pay, benefits and perks as one figure.

### 1.10 Time & Attendance

- **Team View (live):**
  - Clocked In, On Break, PTO Scheduled.
  - **Day's Summary:** Break Violations, Clocked-in Late, Clocked-out Early, Unscheduled Clock Ins.
  - A row per employee with status, last punch, today's hours and the week's hours.
- **Schedules:**
  - Named schedules per location, a week grid by employee, an **Open Shifts** row, and Group by
    department, division, job title or location.
  - **Shift editor:** name, colour, date, start and end, repeat (for example every weekday), assigned
    employees, "people needed".
  - Shifts start as drafts until published; "Publish 20 Updates" publishes them as a batch.
  - Edit menu: Add New Shift, Add/Remove Employees, Edit Schedule Settings, Print Schedule.
  - **Schedule Settings:**
    - Name, location, week start, schedule managers.
    - **Clock-in thresholds:** how early a shift can be started, the minutes after which a clock-in
      counts as late, the minutes before end that count as leaving early, and the minutes after end
      that count as staying late.
    - **Auto-publish** before the week begins.
- **Settings, Time & Attendance:**
  - **Groups.** Each group sets:
    - How time is logged: Time Clock, Start & End Times, or Total Hours.
    - Where people may clock in: web app, mobile app, **require location on clock in and out**.
      Kiosks and physical clocks are always allowed.
    - Clock-in restriction: anytime, or only during a scheduled shift.
    - **Timesheet approver:** a specific person or the manager, and a deadline ("12:00 PM, 2 days
      before the pay date").
    - Overtime rules: standard US & Canada, or custom; work-week start.
    - Holiday pay from the Holidays settings.
    - Per employee: overtime state and pay schedule.
  - **Project Tracking:** projects with tasks, assigned employees, billable or non-billable, and
    project pay rates.
  - **Devices:** an iPad Time Kiosk app (clock-in ID, **photo on clock-in**, project selection at
    clock-in) and physical time clocks.
  - **Meal & Rest Breaks:** a policy has a name, applies to all or to specific employees, and holds
    breaks (paid or unpaid, duration, availability window). Violations reach the Team View.
  - **Shift Differentials:** extra pay per hour by day and time window, for example weekends
    +$5/hr and weeknights 6 PM to midnight +$4/hr.
- **Import Hours** (Account settings): a CSV template of hours for accruals and payroll.

### 1.11 Performance

- **Review Cycles:** a list of configurations (for example Semi-Annual, 60-Day and 90-Day New Hire),
  each with a 3-step editor.
  - *People:* all employees, by group, or individuals.
  - *Questions:*
    - Peer Feedback: employees nominate peers, the manager approves, answers are anonymous, up to
      5 questions.
    - Upward Feedback: sent automatically to direct reports.
    - Assessment: self and manager. The standard set covers performance, engagement, value and
      work, with multiple-choice anchors such as "If [Name] got a job offer elsewhere, I would...",
      and custom questions are allowed.
  - *Schedule:*
    - **On Fixed Date** or **By Hire Date**. By Hire Date suits probation, 30/60/90-day and
      anniversary reviews.
    - The feedback window and assessment window each open N months after hire and stay open
      N days.
    - Optional repeat.
    - Reminders 10, 3 and 1 day before the due date.
- **Goals:**
  - A setting chooses who may create goals (none, all, or some).
  - Cascading company goals with % complete and due dates.
  - **AI-suggested goals**, drawn from feedback, company goals and core values.
- **1:1s:**
  - A recurring meeting page per manager-employee pair: a shared agenda ("What's on your mind?",
    press Enter to add) and private notes.
  - "Who sees 1:1s?" explainer.
- **Feedback tab:**
  - Request feedback from colleagues; the employee cannot see the requests.
  - An AI summary of feedback received.
  - Pending requests with due dates.
- **Assessments tab:** self and manager assessment per cycle window, with "Unlock Assessment" so a
  manager can resubmit.

### 1.12 Benefits administration

- **Plan years:**
  - Status, % of elections complete, eligible count.
  - Queues: "N Elections Need Approval", "N Elections are Incomplete".
  - Data notifications ("missing required information").
- **Settings, Benefits:**
  - Plan Years, Plans (medical, dental, vision and so on, each with eligibility by employment
    status and enrolled counts), enrolment Windows, Elections, Carriers, Carrier PDFs.
  - 401(k) upsell.
- **Employee flow:** Start Enrollment, choose plans and dependants, submit, then admin review and
  approval, then email confirmation. Employee and company cost per paycheck are shown on the
  profile.

### 1.13 Recognition and Rewards

- **Feed:**
  - Each post shows who recognised whom, points, message, core-value tags, emoji reactions and
    comments.
  - Filters: division, department, location.
  - All, Received and Given views.
- **Give Recognition:** recipients, message (up to 2,000 characters, with an **AI Enhance** button),
  core values, points per person from a monthly allowance, and a private (recipient-only) option.
- **Rewards:** points convert to gift cards (100 points = $10) from a large catalogue, with order
  history.
- **Settings:** post options (core values, private posts, AI suggestions), eligible employees,
  points management (monthly or one-time allowance), gift-card account, and automated **Birthday**
  and **Work Anniversary** posts.

### 1.14 Ecosystem and Apps

- A marketplace of about 208 integrations by category: performance, learning, ACA, background
  checks, SSO, time clocks, ATS, accounting/GL.
- **Settings, Apps:** one-click installs, for example Checkr, Cronofy, Google SSO, Microsoft SSO,
  JumpCloud, GT Clocks, Jobvite, LinkedIn, Mitratech (I-9/E-Verify), NetSuite.

### 1.15 Announcements

- A list with title, author, status (draft or published) and date.
- **New Announcement:** title, rich text, attachments, audience ("Send announcement to: All
  Employees", editable by group), **Publish**, **Publish & Email**, or Save Draft.
- Announcements appear in the Home feed.

### 1.16 Settings (every item)

**Account**
- Account Info and Billing.
- ACA Settings.
- **General:**
  - Allow editing and deleting of table rows.
  - Employees may upload their own photo.
  - Employees may upload to their Employee Uploads folder.
  - Expanded gender options with pronouns.
  - Date and number formats, currency, timezone, default country.
  - Display-name pattern, for example "{First name} {Last name}".
  - Industry.
- **iCalendar Feeds:** a per-user secret URL for Who's Out and Birthdays that subscribes from
  Outlook, Google or Apple. The URL can be reset.
- **Webhooks:** watch chosen fields and POST changes to a URL. "Permissioned" webhooks exist.
- Import Hours.
- **Login Settings:** SSO (Google, Microsoft, JumpCloud apps), required 2-step login, **passkeys**,
  and **mobile-app QR-code login** after a desktop login.
- **API & App Access:** API keys per user (owner, created, last used, enable or disable).

**Access Levels**
- Level types: Full Admin, Employee levels (one per country variant), Manager levels, Post-Employment
  Access, No Access.
- Per level: description and members.
- **"See About Other Employees":**
  - Scope: Direct Reports, or Direct and Indirect Reports.
  - Then per tab and per field group (Basic Info, Address, Contact, Social, Education, Visa, Pay
    Info, Job, Time Off, Documents, Training, Assets, Notes, Emergency, custom tabs), an access of
    No Access, View Only, or a mix ("Access Varies").
  - "Set all fields to No Access to hide the tab."
- **"See About Themselves":** allow or hide My Info, and which employee level applies to them.
- **"See on Home":** which widgets show, which time-off types they can request, and celebrations.
- **Level menu:** Access Level Settings, **Add a Non-Employee User** (for example an accountant),
  Duplicate, Delete.
- History, and Export of who has which level.
- Employees can **request** changes to fields they cannot edit; those requests go to the
  Information Updates approval flow.

**Employee Fields:** admin-managed picklists.
- Department, Division, Employment Status, Job Title, Location, Teams.
- Compensation Change Reason, Degree, Emergency Contact Relationship, Termination Reason, Pay
  Schedule.
- Custom list values (approval, asset category, bonus reason, shirt size, visa and so on).

**Approvals**
- Built-in: Information Updates, Time Off Requests.
- Custom request types: Compensation, Employment Status, Job Information, Promotion, Asset Request.
- Each request type has:
  - An **Edit Approval Form** (the fields the requester fills in).
  - "Who can make this type of request?"
  - An **ordered, multi-step approver chain** chosen from Manager (Reports to), Manager's Manager,
    Account Owner, Full Admins, or a specific person.
  - Email notification at each step.
- **Advanced Approvals:** different chains by Department, Division or Location.
- Warning: adding an approver may expose sensitive data to them.

**Apps:** see 1.14.

**Ask BambooHR**
- Turn the AI assistant on or off.
- Slack integration.
- **Conversation log** as a CSV download, to audit accuracy.
- **Policy documents** (handbook, benefits summary, 401k, expense, disciplinary) uploaded as
  knowledge.

**Background Checks**
- Built in, pay per report, with custom bundles. Results usually return within hours.
- Price list:
  - US Basic Criminal: SSN trace, address history, SOR, watchlists, national criminal.
  - US Enhanced: adds 7-year county courthouse records.
  - US Premium: adds federal courthouse records.
  - **Motor Vehicle Record (MVR): $9.**
  - Credential verification.
- Ordered from the person's menu: "Request Background Check".

**Benefits:** plan years, plans, windows, elections, carriers, carrier PDFs.

**Company Directory**
- Turn on the Org Chart and the Directory for chosen access-level groups.
- Choose the fields shown: location, phones, email, extension, department, direct reports, division,
  manager, teams, socials.
- A live preview card.

**Compensation and Total Rewards:** moved to the Compensation centre.

**Core Values:** up to 10 values with descriptions. They are used in recognition and AI goal
suggestions.

**Custom Fields & Tables**
- Per tab: custom **fields** (short answer, list single answer, and others) and custom **tables**
  (General layout for current-state items such as devices or uniform size; Historical layout for
  dated rows such as salary or status).
- Archive and restore fields.

**Email Alerts.** Add an alert by type:
- Benefits: eligibility, vendor discrepancies.
- Celebrations: birthday summary, birthdays, anniversaries, anniversary e-card, anniversary summary,
  birthday e-card.
- Custom: **Custom Date**, **Custom Table Date**, Employee Visa Renewal.
- Employment: termination, new employee upload, new hire.
- Tasks: task reminder.
- Time off: pending requests, approved, balance, denied, reminder, request changed, requested event.
- Training: expired, not complete, renewal.

A **Custom Table Date** alert has:
- The table and date field, and the other fields to include.
- **Reminders N days before**, which can be stacked.
- A send time and timezone.
- Recipients: Full Admins (all employees), the Employee (only themselves), the **Manager** (only
  their reports), or named others.
- The population it covers.
- A custom subject and message.

**Employee Community:** an internal social feed for "office, remote and field workers". Not in the
trial.

**Employee Satisfaction (eNPS)**
- Automated anonymous survey.
- An introduction email from a chosen leader; the survey follows one day later.
- Include contractors or not.
- Open for 6 business days; repeats every N months (default six).
- Report with benchmarks.

**Employee Wellbeing:** monthly, bi-monthly or quarterly pulse surveys on happiness, personal
motivators, company motivators and relationships.

**Global Employment:** Employer of Record and contractor management through Remote (90+ countries).

**Hiring**
- Candidate Statuses: active and disqualified sets, each linked to job pipelines.
- Candidate Sources.
- **Email Templates:** application confirmation (automatic), phone request, interview invite,
  rejection after applying, rejection after interview, international rejection, reference request.
- **Interview Templates:** preset schedules for self-scheduling links.
- **Offer Templates:** rich-text letter with drag-in **placeholders** (candidate name, hiring lead
  and contact, job title, department, division, location, address, employment status, pay rate and
  period, pay frequency, overtime status, commission and more), company files attached, and a
  separate offer email. The candidate signs to accept, which then feeds self-onboarding.
- **Calendar & Video Access:** connect Google or Microsoft calendar and video so interviewers'
  availability syncs.

**Holidays**
- Per year, with the employee count they apply to, filtered by country.
- Holiday pay is used by Time & Attendance.

**HR Consulting:** paid advisory service.

**Job Organization**
- **Job Profiles:** job families, career tracks and levels, with AI-matched job titles.
- Locations, Departments, Divisions, Teams, EEO Categories.
- **Skills** library.

**Logo & Color:** logo crop, transparent background, colour theme.

**Managed Payroll and Payroll:** BambooHR payroll products (US), sales pages in the trial.

**Onboarding**
- **Onboarding Task Lists:** for example HR, IT Setup, Manager, New Employee Paperwork.
- Each task has:
  - Name and assignee (employee, manager, a specific person or role).
  - Task list.
  - **Due date:** none, on hire date, or custom (N days before or after hire).
  - **When to send the assignment notification.**
  - Description and attachments.
  - **"Import this task when onboarding: All Employees / Only Some Employees"**, filtered by
    department, division, employment status, job title or location.
- **New Hire Packet Templates** (per office or role), containing:
  - A welcome message (500 characters) and **video URL**.
  - **When, where and other info:** arrive-by time, location, who to contact, other instructions.
  - **"Get to Know You":** questions the new hire answers (hometown, bucket list and so on). On the
    morning of their first day an email introducing them goes to chosen recipients.
  - Tasks to complete, added when the packet is created.
  - **First Day Schedule:** an optional agenda of events.
  - Preview.
- The packet also carries signature templates (I-9, W-4) and the personal-information form.

**Offboarding:** the same task-list mechanics (HR, IT, Manager lists), plus Post-Employment Access.

**Performance:** see 1.11.

**Recognition:** see 1.13.

**Retirement Savings:** 401(k) through Human Interest.

**Time Off**
- Categories: Vacation, Sick, Bereavement, FMLA, COVID-19, Comp/In Lieu, or custom.
- Each category has several policies: **Manual** (balance edited by hand), **Flexible** (unlimited,
  only tracks use), or **Accruing**.
- An accruing policy defines:
  - Accrual amount and frequency, for example twice a month on the 1st and 15th, shown as "120
    hours per year".
  - A waiting period before accrual starts.
  - A **balance cap**.
  - Carryover: none, a limit, or unlimited.
  - **Milestones by tenure** (after N years, a new rate, cap and carryover).
  - Carryover date, carryover expiry, and **reset negative balances to 0 on the carryover date**.
  - First accrual prorated or not; accrual at the start or end of the period; when milestone
    transitions happen.
- Employees are assigned per policy.

**Time & Attendance:** see 1.10.

**Training**
- A catalogue grouped by category.
- Each training has: name, description, link, "allow assigned employees to mark complete",
  category, **frequency** (one time, or renewing every N months or years), company files, and
  **"required for..."** (filtered by department, job title, location, status) with **due N days
  from hire date**.
- An EasyLlama content library of ready-made courses can be assigned.

---

## 2. Gap table

Legend:
- **EzBizi today:** HAVE, PARTIAL or MISSING.
- **Value:** usefulness to A-1 Chimney / Everdoors field-service teams (H high, M medium, L low).
- **Effort:** S is about 1 to 3 days, M is 1 to 2 weeks, L is 3 weeks or more.

| # | BambooHR feature | EzBizi today (evidence) | Value | Effort |
|---|---|---|---|---|
| 1 | Onboarding **task lists**: assignee, due relative to hire date, auto-import by role or location | MISSING. Onboarding covers the form and signatures only (`app/Models/Onboarding.php`, `app/Http/Controllers/Api/HrOnboardingsController.php`) | H | M |
| 2 | **Offboarding** task lists, End Employment dialog (type, reason, rehire-eligible, reassign reports), return-of-equipment step | PARTIAL. Deactivation plus a "left" `EmploymentEvent` (`app/Http/Controllers/Api/HrPeopleController.php:799-930`); per-item "Mark returned" (`app/Models/HeldEquipment.php`); no checklist | H | M |
| 3 | New Hire Packet: welcome message and video, arrive-by/where/contact, first-day schedule, "Get to Know You" intro email | PARTIAL. Invitation, form and signing exist (`HrInvitationsController.php`, `client/lib/screens/hr/onboarding_form.dart`); no welcome or first-day content | H | S |
| 4 | **Custom Date / Custom Table Date alerts** with stacked reminders to employee, manager or admins (licence, insurance, visa, cert expiry) | PARTIAL. Dashboard widget and `hr.alerts.expiring_days` (`app/Support/Hr/HrOverview.php`, `SettingRegistry.php:2250`); no automation trigger for staff-document expiry | H | S |
| 5 | **Custom fields and custom tables** on the person (General and Historical layouts), per tab | MISSING on User. Custom fields exist only in onboarding templates and Jobs | H | M |
| 6 | Effective-dated **Job Information**: title, department, location, reports-to history | PARTIAL. `reports_to_user_id`, role and places, `EmploymentEvent`; no job title, department or history table | M | M |
| 7 | Effective-dated compensation history with change reason, plus bonus and commission rows | PARTIAL. `PayRate` has effective dates (`app/Models/PayRate.php`); no change reason or bonus/commission rows outside weekly payroll | M | S |
| 8 | **Configurable approval chains**: multi-step, by department/location, custom request forms (asset, comp, status, promotion), approval inbox with old/new diff | PARTIAL. Single-tier PTO approval (`PtoRequestsController.php`); daily timesheet approval (`TimeClockApprovalsController.php`); a fixed 2-step payroll review | H | L |
| 9 | Employee **request-a-change** for locked fields (address, bank, emergency contact) routed to approval | PARTIAL. Self-edit of basic profile (`ProfileController.php:55-84`); no request-for-approval path; staff cannot see their own emergency contacts, certifications or documents | H | M |
| 10 | Time-off **categories and policies**: several types, accrual frequency, caps, carryover expiry, tenure milestones, flexible/unlimited, balance ledger | PARTIAL. One PTO bucket with allowance, waiting period, carryover, anniversary or 1 January reset and negative balance (`app/Support/Hr/PtoPolicy.php`); days tagged Sick/Holiday/Vacation (`TimeClockDay.php:51`) | H | M |
| 11 | **Company holiday calendar** per country/company with holiday pay; **Who's Out** calendar; iCal feed | MISSING | H | S |
| 12 | Shift **scheduling**: draft/publish, open shifts, people needed, thresholds for late, early and stayed-late, auto-publish | PARTIAL. Per-person `WorkSchedule` (`app/Support/TimeClock/WorkSchedule.php`); jobs are dispatched separately; no team shift board | M | L |
| 13 | Live **Team Pulse**: clocked in, on break, PTO; late, early, break violations, unscheduled punches | PARTIAL. Work Hours stats for on time, late and missed (`TimeClockReports.php`); live GPS (`FieldPresence.php`); no live board with break violations | M | S |
| 14 | **Meal & rest break policies** (paid or unpaid, duration, window) and violation tracking | MISSING (no `break_policy`, `BreakPolicy`, `meal_break` or `on_break` anywhere in `app/`) | M | M |
| 15 | **Shift differentials** (weekend and night premium per hour) | MISSING. Overtime has a fixed threshold only (`TimeClockPayroll.php:69-113`) | M | S |
| 16 | Project/task time tracking (billable or non-billable) | PARTIAL. Field time links to jobs through dispatch; the timesheet has no project picker | L | M |
| 17 | Kiosk clock-in with **photo**; clock-in only during a scheduled shift | PARTIAL. Lock screen and geofence exist (`client/lib/screens/lock_screen.dart`, `TimeClock.php:1006`); no photo-on-punch | M | S |
| 18 | ATS: **careers page and embed code**, job-board posting (Indeed free), application form builder, resume upload | MISSING (`RecruitingController.php` holds applicants, stages and sources only) | H | M |
| 19 | ATS: per-status **automated emails**, email templates, two-way candidate email, self-scheduling interview link | PARTIAL. Interviews exist (`ApplicantInterview.php`); no templates or automated status emails | M | M |
| 20 | **Offer letter templates** with placeholders, then e-sign, then **Hire** creates the employee and starts onboarding | PARTIAL. Contract templates with e-sign exist (`HrContractsController.php`); applicant to invitation is a manual link (`RecruitingController.php:240`) | H | S |
| 21 | Talent pools; move a candidate between jobs | MISSING | L | S |
| 22 | **Performance**: review cycles by hire date (30/60/90-day, probation, anniversary), self and manager assessment, peer and upward feedback, reminders | MISSING | H | L |
| 23 | **1:1s**: shared agenda and private notes per manager-employee pair | MISSING | M | S |
| 24 | Goals: cascading, % complete; AI suggestions | MISSING (`ReportGoal` is for reports only) | L | M |
| 25 | **Disciplinary / write-ups, safety incidents, injury reports** tables | PARTIAL. Only `HrNote` (free text) | H | S |
| 26 | Expense and **mileage reimbursement** rows with approval | PARTIAL. Tech expenses inside weekly payroll (`TimeClockPayroll.php`); no mileage | M | S |
| 27 | **Recognition** feed, core values, points to gift cards; automated birthday and anniversary posts | MISSING | M | M |
| 28 | **Birthday / work-anniversary** alerts and e-cards; Celebrations widget | MISSING. No trigger; the anniversary is used only for PTO resets (`ModuleServiceProvider.php:341`) | M | S |
| 29 | **Announcements**: targeted audience, Publish & Email, Home feed, read state | MISSING in HR. Chat exists, but there are no HR announcements | M | S |
| 30 | **eNPS** and wellbeing pulse surveys, anonymous and scheduled | MISSING | M | M |
| 31 | Staff **directory and org chart** visible to every employee, with fields configurable per audience | PARTIAL. The org chart is under Company › Ownership (`company_screen.dart:137`); Records needs `hr.view` (`UserPolicy.php:44-53`) | M | S |
| 32 | Field-level access levels (No Access, View, Edit), with scope of direct or indirect reports, and "View as" impersonation | PARTIAL. Permissions are per tab and per action (`ModuleServiceProvider.php:585-641`); pay is gated by `hr.pay.view`; no per-field-group matrix and no "view as" | M | M |
| 33 | **Post-employment access** (former staff see their own records and W-2 address) | MISSING. Deactivated means no login (Jose 11-27 rule). Do NOT adopt; noted for completeness | L | — |
| 34 | Company **files** with signature templates; bulk "send to all or some" for signature; Signed Documents report (completed versus pending) | PARTIAL. Contract signing exists per invitation; no bulk re-sign (for example an updated handbook to everyone) | H | M |
| 35 | Employee **document folders** (uploads, signed, workflow attachments); employee self-upload | PARTIAL. Onboarding documents only; User has no general attachments | H | S |
| 36 | Training: frequency renewal, **required for job title/location**, due N days from hire, completion credits and cost, "Record a training" | PARTIAL. Assignments, expiring passes and tests exist (`app/Models/TrainingAssignment.php`); verify role-based auto-assign and renewal | M | S |
| 37 | **Background checks and MVR** from the person menu (Checkr-style) | MISSING | H | M |
| 38 | I-9/W-4 generation; E-Verify | PARTIAL. W-4/W-9 and both I-9 sections exist (`HrOnboardingsController.php:737-979`); no E-Verify | M | L |
| 39 | Report builder over every HR field plus calculated fields, Point-in-Time, Change History, Audit Trail, Missing Data | PARTIAL. People resource in the report builder (`app/Support/Reports/ReportMap.php:797`); no HR audit trail or missing-data report | M | M |
| 40 | Headcount, turnover and tenure analytics; "no raise in 12 months" widget | PARTIAL. Starters and leavers widget only (`app/Support/Dashboard/Widgets/Hr/`) | M | S |
| 41 | Compensation bands/grades, benchmarks, merit-cycle planning with budgets and approvals | MISSING | L | L |
| 42 | Benefits administration (plans, windows, elections, carriers) | MISSING | L | L |
| 43 | Payroll engine or provider export (Gusto/ADP) | PARTIAL. Weekly .xlsx export (`TimeClockPayrollController.php:61`) | M | M |
| 44 | Webhooks on field changes; per-user API keys | PARTIAL. EzBizi has an MCP/API (`mcp__ezbizi`) and automations; HR field-change triggers are limited | L | S |
| 45 | **AI assistant** answering from HR data and uploaded handbook, honouring access, with a conversation log | PARTIAL. EzBizi has Grok staff Q&A (memory: "Grok staff Q&A reads everything"); add HR policy documents as knowledge | M | S |
| 46 | SSO, passkeys, QR login to the mobile app | PARTIAL. 2FA and sessions exist (`ProfileController.php`) | L | M |
| 47 | Kiosk app (iPad) for shared clock-in | PARTIAL. The lock screen covers a shared device | L | S |
| 48 | Total Rewards statement (pay plus benefits plus perks) | MISSING | L | S |

---

## 3. Top 15 recommendations (ordered)

Each spec assumes EzBizi conventions:
- **Filing:** file on the current company view, not on reach (`companiesInView`, `filingCompanyId`).
- **Permissions:** a per-tab grant (`hr.<tab>.view`) plus action grants.
- **Automations:** every new event goes into the automation-trigger registry.
- **Mobile:** mobile parity in the Flutter client, editable in the app and through MCP.

### 1. Onboarding and offboarding task lists

Add `HrTaskList` and `HrTaskTemplate` records, owned per company.

- **Kinds:** onboarding and offboarding.
- **Each template:**
  - Name and description, with attachments.
  - Assignee: new hire, manager, `reports_to`, a role (for example "Office manager"), or a named
    person.
  - Due rule: none, the start or end date, or ±N days.
  - When to notify.
  - A **filter** for which people it applies to (company, place, role, full or part time).
- **Onboarding:** when an invitation is accepted (or an onboarding starts), materialise the matching
  templates into `HrTask` rows on that person. Typical tasks: order uniform, add to truck, issue
  tablet and ladder, add to Workiz, ride-along with a senior tech.
- **Offboarding:** "End employment" materialises the offboarding templates. Typical tasks: collect
  truck keys, fuel card and tablet (auto-generated from `HeldEquipment` and `VehicleAssignment`),
  revoke the Workiz and phone seat, pay out PTO.
- **Display:**
  - A Tasks section on the person record.
  - A "My tasks" card on the Dashboard and on mobile.
  - An HR dashboard widget: "N people with overdue onboarding tasks".
- **Triggers:** `hr_task.assigned`, `hr_task.overdue`, `hr_task.completed`, `onboarding.tasks_complete`.

### 2. End Employment flow (offboarding front door)

Replace the bare Deactivate with an End Employment dialog.

- **Fields:**
  - Effective date (future dates are scheduled).
  - Type: voluntary, involuntary, end of season.
  - Reason, from a picklist.
  - **Eligible for rehire**.
  - **Reassign direct reports to**, which moves `reports_to_user_id`.
  - Comment.
- **On the effective date:** write the `EmploymentEvent`, start the offboarding tasks, list every
  held asset and vehicle as "to return", deactivate the login (Jose 11-27: no login), and stop
  automations that target the person.
- **Notifications:** emit `user.employment_ended` with type and reason so the automations can notify
  payroll and dispatch.
- **Lock:** keep the record editable for 90 days, then read-only (BambooHR's rule).

### 3. Expiring-document reminders as automations

Generalise `hr.alerts.expiring_days` into a real trigger, `person.document_expiring`.

- **Payload:** person, document kind, expires_on, days_left.
- **Sources:**
  - Certifications.
  - Onboarding expiry fields (driver licence, ID).
  - Vehicle insurance (the `vehicle.insurance_expiring` trigger already exists but is never raised).
  - Any custom date field (recommendation 4).
- **Schedule:** a daily job fires at stacked offsets (for example 60, 30, 7, 0 and −1 days), chosen
  per company.
- **Recipients:** the employee (push and SMS on mobile), their manager, HR, or named people.
- **Escalation:** an expired licence can automatically block clock-in or dispatch, using a setting
  in the same spirit as the geofence.
- **Why it matters:** field technicians drive company trucks, so an expired licence or insurance is a
  real liability.

### 4. Custom fields and custom tables on the person record

Add a per-company field registry for People.

- **Field types:** text, number, date, list, yes/no, file.
- **Custom tables:**
  - *General* layout for current items (uniform sizes, tool kit, keys).
  - *Historical* layout for dated rows (write-ups, safety incidents, injury reports, mileage).
- **Each field or table:**
  - Placed on a record section.
  - Has view and edit grants.
  - Can be marked "employee can request change".
  - Can have date alerts through recommendation 3.
- **Availability:** in the report builder and the MCP.
- **Seed per company:** Safety Incidents, Injury Reports, Disciplinary/Write-up and Uniform sizes.
  These are exactly the custom tabs A-1 Chimney set up in BambooHR.

### 5. Time-off types, policies and holiday calendar

Extend `PtoPolicy` from one bucket to **categories** (Vacation, Sick, Unpaid, Bereavement, Jury,
custom), each with policies.

- **Policy kinds:**
  - Accruing: per pay period or per hour worked, cap, carryover limit and expiry.
  - **Tenure milestones:** after N years, a new rate.
  - Flexible: tracks use only.
  - Manual.
- **Assignment:** policies attach per company, per role or per person.
- **Balance ledger:** every accrual, use and adjustment with who and why.
- **Company Holidays:** dates per company and country, a holiday-pay flag (feeds payroll and
  overtime), and an optional "floating holiday".
- **Who's Out:** a calendar (week or month) for managers and dispatch, also shown in the scheduling
  view, with an **iCal feed** per user.

### 6. Configurable approval chains and approval inbox

One `ApprovalFlow` engine with built-in kinds and custom request forms.

- **Built-in kinds:** time-off request, profile change, pay change, job change, asset request,
  expense or mileage, timesheet.
- **Custom request forms:** fields, who may request, an ordered step list (manager, manager's
  manager, role, specific person, admins), and branches by company, place or department.
- **Approvals inbox:** an HR tab plus a mobile card. Each request shows an **old versus new diff**,
  sensitive values masked until "Show", Approve or Deny with a comment, and Prev/Next.
- **Triggers:** `approval.requested`, `approval.step_approved`, `approval.completed`,
  `approval.denied`.
- **Migration:** PTO and timesheet approvals move onto this engine.

### 7. Employee self-service "request a change"

On mobile and web, a staff member can see their own:
- emergency contacts
- certifications
- documents
- pay stubs (or the summary)
- PTO ledger
- assets held
- training

Fields they cannot edit directly (bank, address, legal name, emergency contacts) get **Request
change**, which opens an approval through recommendation 6. Once approved, the change applies with
an audit row. Add a personal "Documents" folder where staff can upload (for example a new licence
photo). A new expiry date then resets the reminders in recommendation 3.

### 8. Offer letter, then Hire, then Invitation (close the ATS loop)

- **Offer template:** a contract-designer template with ATS placeholders (applicant name, position,
  place, pay rate and period, start date, manager, phone).
- **Applicant record:** "Create offer" renders the letter, sends it for e-sign through the existing
  `ContractSignature`, and tracks Offer Sent and Offer Signed stages.
- **Hire:** offer-signed (or a manual **Hire** button) creates the Invitation automatically. Role,
  place, pay and contract are prefilled from the offer, and `hired_user_id` is linked. The new hire
  lands in the existing onboarding flow plus the task lists from recommendation 1.
- **Trigger:** `applicant.hired`.

### 9. Careers page, job posts and application form

Per company:
- A public **careers page** (and an embeddable widget for the WordPress sites).
- A job opening with title, place, pay range, type and description.
- An application-form builder: standard toggles (résumé upload, licence yes/no, "can lift 75 lbs",
  availability, desired pay, how did you hear) plus custom questions.
- An **Indeed/Glassdoor free XML feed**.

Applications create `Applicant` rows with source attribution (this feeds the existing Spend report).
Add **email/SMS templates** with an automated send when the stage changes ("thanks for applying",
"interview invite", "not selected"), plus a self-scheduling link against the hiring lead's calendar.

### 10. New-hire packet content and first-day logistics

Extend the invitation or onboarding template with:
- a welcome message and video
- **arrive-by time, address (with a map link), who to contact**
- what to bring or wear
- a first-day schedule

These show on the new hire's onboarding screen and go in a reminder SMS the evening before. Add
optional "Get to know you" answers. On the start date an automation posts or emails an introduction
to the team, or to the place's crew.

### 11. Performance: probation and periodic reviews

- **Review cycles:**
  - Timing: **by start date** (30/60/90-day probation, 1-year) or fixed date (semi-annual).
  - Questions: self assessment, manager assessment, optional peer feedback.
  - Templates, with answers as scale and text.
  - Reminders 10, 3 and 1 day before the due date.
  - Results on the person record and in reports.
- **Field-service fit:** questions can pull **job metrics** (jobs completed, callbacks, review stars,
  revenue per job) from EzBizi into the manager's form. This is something BambooHR cannot do.
- **1:1s:** a recurring page per manager-tech pair with a shared agenda and private notes, on
  mobile.
- **Trigger:** `review.due`, so automations can notify.

### 12. Write-ups, safety incidents and injury reports

These are historical custom tables from recommendation 4, given first-class screens.

- **Write-up:** date, category, description, attachments (photos), **employee acknowledgement
  e-signature** (reusing contract signing), and an approver.
- **Safety incident or injury:** date, job (link to the EzBizi Job and address), severity,
  supervisor, photos, OSHA-recordable flag, and days away.
- **Mobile:** a tech can file an incident from the job screen.
- **Triggers:** `hr.incident_reported` notifies the owner and safety lead.
- **Report:** incidents per 100 jobs.

### 13. Scheduling board with thresholds and a live pulse

- **Team Pulse:** in Work Hours, a live board of who is clocked in, on break or off. Today's
  exceptions are late clock-in, early clock-out, unscheduled clock-in and missing break, measured
  against `WorkSchedule` using per-company thresholds (minutes early allowed, late after N minutes,
  early before N minutes).
- **Weekly shift board:** per place, with draft and publish, repeating shifts, open shifts with
  "people needed", and a push notification to staff when published.
- **Optional settings:** "Only clock in during a scheduled shift" and **photo on punch** for the
  shared-device lock screen.
- **Shift differentials:** weekend or night +$/hr, carried into `TimeClockPayroll`.

### 14. Celebrations, announcements and recognition

- **Triggers:** `user.birthday` and `user.work_anniversary` (daily) for automations: SMS or e-card,
  a Dashboard "Celebrations" widget, and a Chat post.
- **HR Announcements:**
  - Title, rich text, attachments.
  - Audience by company, place or role.
  - Publish, Publish & Email, or Publish & Push.
  - Optional **"require acknowledgement"** (for example a policy change). An ack report shows who
    has not read it.
- **Lightweight recognition** (phase 2): kudos with core-value tags in Chat or on the Dashboard,
  optionally linked to a job ("great 5-star review on job #123"). An automation can create kudos
  automatically when a customer review names the tech.

### 15. Bulk document signing and Signed Documents tracking

- Promote contract templates to "company documents": handbook, safety policy, vehicle-use policy,
  uniform agreement.
- **Send for signature** to everyone, or filtered by company, place or role, with a message and an
  expiry.
- Signed copies file into each person's Documents. A **Signed Documents report** shows completed
  versus pending per template, with a resend button.
- A new hire automatically receives the current version of each required document through the
  onboarding template.
- **Trigger:** `document.signature_overdue`.
- **Reuses:** `ContractSignature` (hash, IP, user agent) and amendments.

### Noted but not recommended now

- **Benefits administration, comp benchmarking/merit cycles, global employment, a payroll engine,
  wellbeing surveys:** low fit for a ~10–60-person field crew. Prefer a Gusto/QuickBooks Payroll
  export later.
- **eNPS:** cheap to build as a twice-a-year anonymous automation if wanted.
- **Post-employment access:** conflicts with Jose's "deactivated = no login" rule (11-27).
- **Background checks/MVR** (gap #37): high value for drivers, but it needs a vendor contract
  (Checkr has an API). Raise it with Jose as a business decision, not a build.

## Queued after the top 15 (Jose 12-01, via desk)

Each starts with a short design note in docs/ for the desk, then the build. Sandbox first; sign-up, billing and live keys are Jose's last step (exact clicks listed).

16. Background + MVR checks: vendor API (Checkr default; compare Certn/Sterling). Order by package from person/candidate; consent in vendor hosted flow; webhook status on record; FCRA adverse-action steps; new hr.background_checks permission; sensitive personal data + retention.
17. Payroll via embedded provider (Gusto Embedded vs Check, compare). EzBizi never holds money or files taxes. Send approved hours, rates, PTO, bonuses; show pay runs, stubs, tax docs; a human approves each run in provider flow.
18. Benefits admin: plans per company, eligibility, open enrollment, elections, dependents, deductions to payroll. Same provider as payroll preferred, else Noyo/Ease. Elections sensitive.
19. Global employment: EOR API (Remote preferred, or Deel). Contract request from EzBizi, onboarding status, invoices read-only. PHT staff.

Excluded: post-employment login (deactivated never sign in). All per company and role, automation triggers, mobile.
