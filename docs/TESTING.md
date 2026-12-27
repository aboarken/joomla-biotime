# Testing

## 1. Automated tests (no ZKBioTime server needed)

ZKBioTime's database is replaced by `tests/Support/CatalogueQuery.php` (answers per SQL
fragment), so the tests run anywhere, including CI.

```bash
composer install
```

```bash
vendor/bin/phpunit
```

With a PostgreSQL loaded with `tests/Support/sql/zkbiotime-pgsql.sql` and its read-only user, the
`testRealPostgres` tests also run against it:

```bash
BIOTIME_TEST_PG='host:port:database:user:password' vendor/bin/phpunit
```

To build that database (1.3.7), as a PostgreSQL superuser (test passwords only):

```bash
PGHOST=127.0.0.1 PGUSER=postgres PGPASSWORD='…' tests/Support/sql/setup-test-db.sh
```

```bash
BIOTIME_TEST_PG='127.0.0.1:5432:biotime:joomla_portal:portal-pass-123' BIOTIME_TEST_PG_ADMIN='127.0.0.1:5432:biotime:postgres:…' vendor/bin/phpunit --fail-on-skipped
```

The GitHub workflow does the same with the runner's own PostgreSQL (SSL on), so no test is skipped there.

| Area | Test file |
|---|---|
| AES-256-GCM encryption (round trip, context binding, tampering, wrong secret), secret source, rate limiter | `tests/Unit/SecurityTest.php` |
| Settings validation (every rule, the database password kept/removed/encrypted and never kept for another server, no secrets in the form, no API settings left) | `tests/Unit/SettingsValidatorTest.php` |
| Database connection settings, read-only connection, Test Database report (names only) | `tests/Unit/DatabaseTest.php` |
| Matching by the `employeeid` field (exact, never falls back to e-mail), by e-mail (single, ambiguous, none), matching off, one employee never mapped twice, suspension when the field or e-mail changes, recheck time, daily re-verification (an unreachable database keeps the mapping and retries after an hour), administrator mapping by code, confirm / suspend / re-match | `tests/Unit/IdentityResolverTest.php`, `tests/Unit/DbEmployeeDirectoryTest.php` |
| Ownership and IDOR: only the mapped employee and the month are queried, punches of other employees hidden and logged; ZKBioTime's schedule and calculation per day (late-in, early-out, worked time, overtime, holidays, days off); day statuses from the punches (present with or without a missing punch, checked in, checked out, absent, weekend; check-in before the timetable's cut-off or 12:00); My Punches counts by fingerprint / face, month and device; configurable weekend days; month summaries; punch details; exceptions; cache per user and employee, past months kept a day; one failing part does not hide the others; database errors shown as portal messages; ranges over two months | `tests/Unit/AttendanceServiceTest.php` |
| The reader's queries (one employee, read only), units, time cards and pay codes of ZKBioTime 9.5, schedules from shifts and temporary schedules, holidays, devices | `tests/Unit/AttendanceReaderTest.php` |
| Leave actions (1.3.19), against the PostgreSQL fixture as the portal's user with the column grants: approve moves to the next stage and the last stage approves the request; reject needs a remark and closes the other stages; never one's own request, a stage of someone else's role or a request without stages; cancel only one's own request before any stage is decided; without the grants nothing changes; the other connections stay read only | `tests/Unit/LeaveWriterTest.php` |
| Request Leave (1.3.20), against the PostgreSQL fixture with the INSERT column grants: the request, its leave and the stages of the matching leave workflow (the first waiting; an approver can then approve it); no stage without a valid workflow; overlapping requests, non-leave pay codes and unknown employees refused with nothing added; without the grants nothing is added; a step's from / to days. The form's values: whole days 00:00–23:59 counting calendar days (1.3.21), To and the reason required, part of a day over an 8-hour day (2 h = 0.25), the reason as plain text, and every refused date or time | `tests/Unit/LeaveWriterTest.php`, `tests/Unit/LeaveRequestTest.php` |
| Request Leave's attachment (1.3.21): plain names (`Ahmad Moussa -- 234.pdf` → `ahmad-moussa-234-08-12-2026-13-50-22.pdf`, with the date and time it was sent (1.3.22), Arabic-only names, long names), PDF only by extension and content, at most 1 MB, PHP's upload errors, `-2`/`-3` on a taken name, the folder closed to the web, a stored file removed again, only `portal/<name>` given; the folder setting (no `..`, not Joomla's own folders); the leave types setting (ids only, none = every type); the download only for the employee and the request's approvers; only the portal's value stored in `att_leave.attachment` | `tests/Unit/LeaveAttachmentTest.php`, `tests/Unit/LeaveReaderTest.php`, `tests/Unit/LeaveWriterTest.php`, `tests/Unit/SettingsValidatorTest.php` |
| Left and Back (1.3.20): the punches of a leave's days (local time, in order, a double press once, not the days around it); left = the punch nearest the leave's start other than the first and last of the day, back = the next one; leave at the start or end of the day; left early, back late, no punch on leaving or return; whole days and part days; the Duration (minutes of a part day, else days) | `tests/Unit/LeaveAwayTest.php`, `tests/Unit/LeaveReaderTest.php` |
| Leave ID details (1.3.21): the Approval ID is the stage waiting for or decided by the approver; the dot on the ID when the punches need a look (late, early, a missing punch, punches on a whole leave day; not when on time, without punches or unread) | `tests/Unit/LeaveReaderTest.php`, `tests/Unit/LeaveAwayTest.php` |
| Every `COM_BIOTIME_` string used exists in the right language file (site, administrator, menu items); run-time keys; every error kind has a portal message naming ZKBioTime | `tests/Unit/LanguageTest.php` |

The GitHub workflow runs PHP lint and these tests on every pull request before building the package.

## 2. Browser checks on a real Joomla site

The Playwright scripts of earlier versions drove the portal against a stand-in for the REST API;
they were removed with the API in 1.0.0. Until scripts against the PostgreSQL fixture exist, use
the checklist below on a test site whose Integration Settings point to a PostgreSQL loaded with
`tests/Support/sql/zkbiotime-pgsql.sql`.

## 3. Live checklist on the real ZKBioTime 9.5 server (administrator)

Run the items for the version being released, note the result, and send the notes (no
passwords, tokens or personal data) with the pull request.

Items of versions before 1.0.0 that mention the API, Test Connection, Find Endpoints or the
Daily Attendance Source describe features removed in 1.0.0; they are kept as the record of
those releases.

### Before the first test
- [ ] Record the ZKBioTime **build number** (ZKBioTime *System → About*) in `docs/DATABASE.md`.
- [ ] Create the read-only database user for the portal (`docs/DATABASE.md`).

### 1.3.53 – Attachments open; audit fixes

1. Integration Settings: *Request Leave in the portal* on, *Write the attachment's name to
   ZKBioTime* off. As an employee, request leave with a PDF. On My Leaves, open the request's
   details and click the attachment: the PDF downloads (until 1.3.52: "not found").
2. Its approver opens the same file from My Approvals while the request waits at their stage.
   After the employee cancels the request, the approver's link answers "not found"; the
   employee's own link still downloads it.
3. A site that displays PHP notices: no notice on the first portal page of the day.

### 1.3.52 – Scheduled task

1. After the update: the message "A scheduled task was added", the plugin *Task - ZKBioTime*
   enabled in System → Manage → Plugins, and *ZKBioTime: revoke unanswered leave requests* (every
   hour, enabled) in System → Scheduled Tasks.
2. Integration Settings, *Revoke unanswered leave requests* off: **Run test** on the task succeeds
   and its log says nothing was done because the setting is off.
3. Setting on, a pending request older than *Revoke after (days)* with no approval action:
   **Run test** revokes it in ZKBioTime (remark "Revoked automatically…"); the log gives the count
   and the request's number; the audit log has `leave.autorevoke`.
4. Without the Leave actions UPDATE grants: the run fails, and the log says why.
5. Disable the task: a portal page load revokes such a request again (at most every 15 minutes).
6. Update the component once more: no second task is added. Uninstall the component: the task
   and the plugin are gone.

### 1.3.51 – Audit items O1 to O10

1. An employee with a resignation dated today or earlier in ZKBioTime: a new Joomla user with
   their code or e-mail is not matched; a user already mapped is suspended within a day.
2. User Mappings: change a matched user's employee code field to another code, open the portal as
   that user (the match is suspended), then Confirm: refused, with "use Rematch". Rematch: matched
   to the new code.
3. Send a leave request with a PDF: the file is in `files/attendance/<32 letters and digits>/`, and
   opens from My Leaves. An attachment sent before the update still opens.
4. Integration Settings has *Approvers follow the step's department scope* (off) and *Manager
   Dashboard: match ZKBioTime users by e-mail* (on). With the defaults My Approvals and the Manager
   Dashboard show what they showed before.
5. A leave type whose symbol is one letter (e.g. E): the day shows the leave, not Early Out.
6. Approve or reject a request: the employee's My Attendance follows at once.

### 1.3.50 – Audit fixes

1. Logged out, open `index.php?option=com_biotime&task=leave.display&view=leavesboard`: a "not
   found" page (until 1.3.49: every employee's leave requests). Logged in: the same.
2. Leaves Dashboard from its menu item: as before. Its bare address
   (`index.php?option=com_biotime&view=leavesboard`, no menu item): "not authorised".
3. A Leaves Dashboard user downloads an attachment of a leave type the menu item shows: the file;
   of a type it does not show: "not found".
4. Manager Dashboard, untick every date, keep a total column, Export PDF: the totals are filled.
5. An employee on a night shift (e.g. 22:00–06:00): no Early or Late Overtime on those days.

### 1.3.49 – No overtime on days with leave

1. An employee with an early leave (part of a day, pending or approved) who punched in before the
   schedule and out after it: that day has no Early or Late Overtime, and the cards leave it out.
2. The same employee on a day without leave: Early and Late Overtime as before.

### 1.3.48 – Early Overtime and Late Overtime

1. An employee with check-in 07:00 and check-out 16:00 on a 07:30–15:30 day: the day's details show
   Early Overtime 30 min and Late Overtime 30 min; My Attendance's cards add them up.
2. A day with only a check-in (or only a check-out): no overtime for that day.
3. There is no *Overtime* card any more, and no *Overtime pay codes* in Integration Settings.

### 1.3.47 – Overtime is Normal OT

1. Manager Dashboard, February 2026, All Departments: the Overtime card equals the sum of Normal OT
   minutes in ZKBioTime for those dates (`att_payloadpaycode`, pay code Normal OT).
2. My Attendance for one employee and a few dates: the same as ZKBioTime's report for them.

### 1.3.46 – Overtime from the punches

1. An employee who punched in before the shift's start or out after its end: the Overtime card
   (My Attendance, Manager Dashboard) and the day's details show that time.
2. An employee with punches on a weekend day or holiday without a shift: first to last punch.
3. A day with one punch only: no overtime.

### 1.3.45 – Normal OT and working Saturdays

1. An employee with Normal OT in ZKBioTime (Attendance → Calculate): My Attendance and the
   Manager Dashboard's Overtime card show it on that day.
2. An employee whose shift has a timetable on Saturday: a past Saturday without punches is Absent,
   with punches Present (not Weekend). An employee without Saturday in the shift: Weekend.
3. Request Leave for that Saturday as the Saturday employee: accepted; as another employee: refused.

### 1.3.44 – 600 employees for every period

1. Manager Dashboard, All Departments, From–To 31 days: every employee (up to 600) is listed, no
   "at most 300" message; Export PDF (A4, A3) works.
2. A longer period (e.g. 3 months): the page opens; note how long the PDF takes.

### 1.3.43 – Every employee on the Manager Dashboard

1. Open the Manager Dashboard (today) as a manager who sees more than 300 employees: every
   employee is listed (50 per page) and the cards count them all; no "at most 300" message.
2. Export PDF for today: every employee is in it.
3. Choose 31 days: with more than 300 employees the message asks to narrow the list, as before.

### 1.3.42 – Select All / Unselect All

1. Manager Dashboard: the buttons read "Select All" and "Unselect All".

### 1.3.41 – Coloured Select all / Unselect all

1. Manager Dashboard: Select all is teal, Unselect all slate grey, both with white text and the
   same size as the Export PDF buttons; both still tick and untick every column.

### 1.3.40 – Manager Dashboard export bar

1. The filter bar has no Days shown.
2. Each column's header has a small checkbox beside its name; unticking dims and strikes it through.
3. Under the table: Select all, Unselect all, Export PDF (A4), Export PDF (A3) in one row, the same
   size. Untick some columns, Export PDF: only the ticked columns.

### 1.3.39 – Manager Dashboard: Absence column, Days shown, columns to export

1. Manager Dashboard: the Absence column comes before Late In and counts each employee's absent
   days in the period; "—" when none. Also in Export PDF (A4 and A3) and the printed report.
2. Untick Friday and Saturday under Days shown: those dates disappear from the table, the totals
   and the cards count only the other days; Export PDF keeps the same choice. Tick none: every day.
3. Untick some date columns and the Late In total above the table, then Export PDF (A4, A3): only
   the ticked columns are in the PDF, its totals count only those dates. Select all / Unselect all
   tick or untick every column; with none ticked the PDF has every column.
4. A day with no punch ("Absent", "Weekend", a leave) is centred in its cell (page and PDF).

### 1.3.38 – Joomla manual audit

1. Integration Settings: *Revoke unanswered leave requests* Yes, *Revoke after (days)* 1; leave a request unanswered for a day: its remark in
   ZKBioTime reads "no approval action for 1 day" (not "1 days").
2. Manager Dashboard → PDF report with a logo: the report looks as before (the logo now has
   `alt=""`).

### 1.3.37 – Clickable Leave ID, Status last

1. My Leaves, My Approvals and the Leaves Dashboard: the details start closed; clicking a Leave ID
   opens its grey band (punches, applied, reason, attachment, decision remark), clicking again
   closes it. Status is the last column (My Leaves, Leaves Dashboard).

### 1.3.36 – Leaves Dashboard

1. Options → Permissions: allow *View the Leaves Dashboard* for a test group only. A user outside it
   gets "not authorised" on the page.
2. Add a menu item of type Leaves Dashboard: the *Leave types* option lists ZKBioTime's leave types.
   Tick one: only that type is listed; none ticked: every type.
3. The page lists every employee's requests for From – To; the Status filter and the cards filter
   the list; details (punches, reason, attachment) show under each row; attachments download.
4. *Approvers may act* = Yes (and Leave actions in the portal on): Approve and Reject appear only
   under requests waiting at the user's ZKBioTime stage; approving works and returns to the page.
   *Approvers may act* = No: no buttons.

### 1.3.35 – Long Manager Dashboard pages

1. Manager Dashboard, From 4 months ago to today (or longer), all departments: the page opens (no
   "PHP regular expression limit reached" error); paging and Export PDF work.

### 1.3.34 – Tables with details always shown

1. My Leaves: one row per request; under it a grey band across the whole width with punches,
   applied, reason, attachment and remark; Cancel request under the leave's name works.
2. My Approvals: the same; the remark with Approve and Reject under the details works; decided
   requests show your stage, decision, date and remark.
3. A clear line between requests; on a phone the table scrolls sideways and the grey band stays in
   view; dark mode readable.

### 1.3.33 – One list with dividers

1. My Leaves and My Approvals: one list, each request with a status-coloured edge, a pale blue
   header strip and a clear line to the next; Cancel, Approve and Reject work; dark mode and a
   phone readable.

### 1.3.32 – Request blocks with a header strip

1. My Leaves and My Approvals: each request is a separate block with a pale blue header strip and
   a status-coloured line on top; Cancel, Approve and Reject work; dark mode and a phone readable.

### 1.3.31 – Simpler request list

1. My Leaves and My Approvals: requests alternate white and pale blue, each with an edge in its
   status colour, no boxes inside; every detail shown; Cancel, Approve and Reject work.
2. Attendance and the Manager Dashboard (page and PDF): a leave day is shaded soft amber, a
   holiday purple, a weekend blue; also in dark mode.

### 1.3.30 – School style on every page, My Approvals cards

1. Open each portal page: headings in navy with a gold bar; section headers, filter bars and table
   headers pale blue; nothing cut off on a phone; readable in dark mode.
2. My Approvals: each waiting request is a card with every detail; Approve and Reject work from
   the card; decided requests show your decision (stage, decision, date, remark).
3. The Manager Dashboard's PDF and print report look as before.

### 1.3.29 – My Leaves cards

1. My Leaves: each request is a card (no Leave ID to click) with leave type, status, From, To,
   Duration, Applied, approval stages, punches, reason, attachment and remark.
2. The card's left edge matches its status (amber pending, green approved, red rejected).
3. A PDF attachment downloads; Cancel request works on a pending request.
4. Dark mode and a phone: readable, no sideways scrolling.

### 1.3.28 – Same page cache on My Approvals and the Manager Dashboard

1. Open My Approvals and the Manager Dashboard once; wait past the cache time (Integration Settings).
2. Open them again: each opens at once with *Showing your data from … Updating…* and then shows
   current data, as Attendance does.
3. Manager Dashboard → Export PDF / Print: always current data (no *Updating…* note).
4. Approve or reject from the page opened with older data: it works; for a request no longer at
   the approver's stage it is refused as before.

### 1.3.27 – Punches with date and device

1. My Leaves: open a Leave ID of a leave on days with punches: Punches lists each one as date, time
   and device; no Left, Back or warning; the Leave ID has no red dot.
2. The same request in the approver's My Approvals shows the same list.
3. A rejected or revoked request shows "—".

### 1.3.26 – Attachments kept in the portal, unanswered requests revoked

1. Integration Settings: *Attachments in ZKBioTime too* is **No**. Send a leave request with a PDF:
   in ZKBioTime the leave's attachment is empty; in My Leaves (and the approver's My Approvals) the
   request's details show the PDF and it downloads. Another employee cannot download it (404).
2. Switch it to **Yes** and send another: ZKBioTime's leave shows `portal/<name>.pdf`; the portal
   still downloads it.
3. A request with a PDF sent with 1.3.21–1.3.25 still downloads.
4. *Revoke unanswered leave requests*: **Yes**, *Revoke after* 7. With a test request whose applied
   date is more than 7 days ago and nothing decided, open any portal page: it becomes Revoked in
   ZKBioTime and the portal, remark *Revoked automatically…*, approver `portal`; the audit log has
   `leave.autorevoke`. A request with a stage decided within 7 days stays pending.
5. Without the UPDATE grants: nothing is revoked, the page opens normally and the Joomla log says
   why.

### 1.3.25 – Full-width details

1. My Leaves and My Approvals on a wide screen: click a Leave ID; the details box spans the whole row,
   with Punches, Applied, Reason and Attachment on one row (a decision remark under them).
2. On a phone: the box fills the screen's width; scroll the table sideways: it stays in view.

### 1.3.24 – Request Leave layout

1. My Leaves → Request Leave on a wide screen: Leave type and Duration share the first row, From and
   To (or Date, From time and To time) the second, with no empty space on the right.
2. On a phone: two columns; with Specific time the date is on its own row, then the two times.

### 1.3.23 – Rejected and revoked requests

1. Open the Leave ID of a rejected or revoked request: Punches shows **—**, and the ID has no red dot,
   even if the employee punched on that day. A pending or approved request is checked as before.

### 1.3.21 – Leave ID, Approval ID and the details

1. My Leaves: the first column is the **Leave ID**; My Approvals: **Approval ID**, then **Leave ID**.
   Compare one with ZKBioTime (the request's number; the stage's number in `workflow_nodeinstance`).
2. Click a Leave ID: Punches, applied on, reason and attachment open under it; click again: closed.
3. A part-day leave where the employee came back late: a red dot on its ID; the details say *Back … min late*.
4. With JavaScript off, every request's details are shown.
5. **Request Leave, Whole day / Specific time:** Whole day shows From and To; Specific time shows
   Date, From time and To time, and the browser asks for both times. A whole day from Thursday to
   Sunday counts 4 days (weekend included, as ZKBioTime); in ZKBioTime it runs 00:00 to 23:59.
6. Leave the reason empty: the browser asks for it (and the portal refuses it).
7. **Attachment:** attach `Ahmad Moussa -- 234.pdf` (under 1 MB) and send. The file is in
   `<Joomla>/files/attendance/ahmad-moussa-234-<dd-mm-yyyy-hh-mm-ss>.pdf` (the date and time it was sent, 1.3.22) with `.htaccess`, `web.config` and `index.html`
   beside it. Open that file's URL (`https://<site>/files/attendance/…`) in a browser: refused (403;
   on nginx add the deny rule from `docs/DATABASE.md`).
8. Click the request's Leave ID: the attachment is a link; it downloads the PDF. As its approver
   (My Approvals) too. As another employee, the same link (task=leave.attachment&id=…) is refused.
9. A `.docx`, a renamed text file (`x.pdf`) or a PDF over 1 MB: refused, nothing added, nothing saved.
10. Integration Settings → Attachments folder `../x` or `administrator/x`: refused on save.
11. **Leave types in Request Leave:** the checkboxes list ZKBioTime's leave types. Tick two and save:
    the Request Leave list shows only those two. Untick all: every leave type again.

### 1.3.20 – Request Leave in the portal

1. Grant the SELECT and INSERT statements (`docs/DATABASE.md`, *Request Leave*) and turn on
   **Integration Settings → Request Leave in the portal**.
2. As an employee of a department with a leave workflow (*Is Leave* on), My Leaves → **Request
   Leave**: choose the leave type and one working day, send. *Your leave request was sent*; the
   list shows it Pending at stage 1. In ZKBioTime (*Leave*) the same request, with its stages.
3. As the stage 1 approver, My Approvals lists it; approve it in the portal or in ZKBioTime.
4. Request part of a day (one date, 10:00–12:30): 0.31 days, as ZKBioTime stores it.
5. Request the same dates again: refused (*already have a pending or approved leave request*).
6. Weekend days only: refused. To before From: refused; the form keeps what was typed.
7. Turn the setting off: the panel disappears.
8. **Left and Back:** for an approved early leave (e.g. 13:00–15:30), punch out at 12:50: My Leaves and
   My Approvals show *Left 12:50* and *Left 10 min early*. For a leave in the middle of the day,
   punch out and back in: Left and Back match those punches; back after the leave's end shows
   *Back … min late*; no punch on return shows *No punch on return*.

### 1.3.19 – Approve, reject and cancel in the portal

1. Grant the UPDATE columns (`docs/DATABASE.md`, *Leave actions*) and turn on **Integration
   Settings → Leave actions in the portal**.
2. As an employee of a department with a leave workflow (*Is Leave* on), submit a test leave in
   ZKBioTime. My Leaves: **Cancel request** under it; cancel it: status Revoked, its stages closed.
3. Submit another. As a stage 1 approver, My Approvals: **Approve**. The request moves to stage 2
   (My Leaves shows stage 1 approved, stage 2 current); in ZKBioTime the request shows the same.
4. Approve the remaining stages: the request is Approved. Check the employee's **time card** for
   that day in ZKBioTime (recalculate the day there if it still shows absent).
5. Submit one more and **Reject** it without a remark: refused; with a remark: Rejected.
6. Turn the setting off: the buttons disappear.

### 1.3.18 – Overtime only from the chosen pay codes

1. After the update, My Dashboard / My Attendance for December: **Overtime** is the Normal OT time
   only, no longer the same as **Worked Time** (compare with ZKBioTime's report for Normal OT).
2. Integration Settings → Overtime pay codes: `Normal OT` by default. Add `Weekend OT` (or another
   code) and save: its time is added to Overtime at once (the cache is emptied).
3. Empty the field: Overtime shows nothing.

### 1.3.17 – Overtime from Normal OT

1. An employee with overtime in ZKBioTime (pay code *Normal OT* on a calculated day): My Dashboard
   and My Attendance → **Overtime** shows the total; the day's details show the day's overtime.
2. The Manager Dashboard's Overtime card and the PDF report show the same total.
3. A day with only overtime (no leave): it is not shown as a leave.

### 1.3.16 – Dark mode on any dark template

1. Dark mode *Follow the site template*, on a dark template that sets no `data-bs-theme` (e.g. a
   template whose own dark style or switch only changes its colours): the cards, tables and
   filters are dark, not white.
2. Switch the template between dark and light (its own switch, if it has one) with a portal page
   open: the portal follows without reloading.
3. A light template: the portal stays light. Export PDF / print: still white.

### 1.3.15 – Dark mode

1. Dark mode *Follow the site template* (default), with a light template: every portal page looks
   as before.
2. With a dark template (or in the browser's developer tools, `data-bs-theme="dark"` on `<html>`):
   My Dashboard, My Attendance, Calendar, Day details, My Punches, My Leaves, My Approvals and the
   Manager Dashboard are dark; all text, badges, the weekend/holiday rows, the charts, the filter
   lists, the date picker and the Manager table (sticky header and first column) are readable.
3. Export PDF → the print page stays white (also its cards); the PDF is unchanged.
4. *Follow the device*: the device in dark mode → the portal is dark; light → light.
5. *Off*: the portal looks as before 1.3.15 on every template.

### 1.3.14 – From sets a month; no month tag

1. My Attendance and Attendance Calendar: no month and year in the top corner (heading row).
2. My Attendance: choose From 05-11-2026 → To becomes 04-12-2026 and the page shows those days.
   From 01-11-2026 → To 30-11-2026; From 31-01-2026 → To 28-02-2026; a From less than a month
   ago → To is today.
3. Then choose another To date: From stays as it was.
4. The same on the Manager Dashboard.

### 1.3.13 – No month arrows

1. My Attendance and Attendance Calendar show the month name in the heading row with no ← / →
   buttons. The Month and Year filters still change the month.

### 1.3.12 – Dates with "-"

1. My Attendance, My Punches, Calendar and the Manager Dashboard show dates as **05-11-2026** (no "/").
2. The Date filter (My Attendance, Manager Dashboard) shows **DD-MM-YYYY** and filters as before.
3. My Dashboard's first panel shows **Period: 2026-2027**.
4. *Integration Settings → System → Date format* offers 05-11-2026 and 11-05-2026; a site that had
   05/11/2026 saved now shows 05-11-2026 without saving again.

### 1.3.11 – Job Title

1. My Dashboard's first panel reads **Job Title** (not Position), with the same value as before.

### 1.3.10 – Academic year on My Dashboard

1. My Dashboard's first panel shows **Period: 2026/2027** (until 31 July 2027), in place of the
   dates. The cards and charts are unchanged (1 August to today).

### 1.3.9 – Filter lists and the site menu

1. On My Attendance (and the Manager Dashboard), open a filter list (e.g. the month), then move
   the pointer to the site menu without choosing: the list closes and the menu opens in front.
2. Moving the pointer within the filter bar keeps the list open; choosing an option still applies
   it at once.

### 1.3.8 – Second audit

1. **New employee:** open My Dashboard as (or the Manager Dashboard for) an employee hired this
   school year. Days before the hire date show no status and are not in Absent Days.
2. **Outage:** stop ZKBioTime's database (or block the port) and open My Dashboard. The error
   notice shows within about one connect timeout, and Absent Days is not the whole month.
3. **Settings:** set Database to *Off* and save without touching the password: saved. Set it back
   to PostgreSQL: the password is asked for again.
4. **User Mappings:** edit user A with an unknown code (error), go back to the list without
   Cancel, open user B: the form shows B, not A.
5. **Waiting match:** with a user waiting for approval for employee X, map X to another user by
   code: saved; the waiting row is gone and the audit table has `mapping.release`.
6. **Diagnostics:** with the database unreachable, Run Diagnostics shows the "could not finish"
   warning.
7. **Release workflow:** the next manual release run shows three jobs (PHP, package, release) and
   the release has its three files.

### 1.3.7 – Audit fixes
- [ ] User Mappings: a user whose row is *Not found* (e.g. a code typed into an editable profile field) cannot be confirmed (message: nothing to confirm); a *Waiting for approval* row still confirms.
- [ ] Manager Dashboard → Export PDF (A4/A3) still downloads. Copy the link, open it in another tab after logging out and in again: "This report link has expired…" (403).
- [ ] An employee on leave whose ZKBioTime leave type has a non-English or custom name: the day shows that leave name, not Absent.
- [ ] Stop ZKBioTime's database (or block it): My Leaves, My Approvals and the Manager Dashboard show "could not be reached", not `COM_BIOTIME_ERROR_…`.
- [ ] Integration Settings: choose YYYY-MM-DD, update the component: the date format stays YYYY-MM-DD.
- [ ] `index.php?option=com_biotime&view=day&date=2099-01-01` shows "not found" (no future month read).
- [ ] Save Integration Settings after changing e.g. the cache time: the audit log row lists `changed: cache_minutes` (no values).
- [ ] Manager Dashboard for a large department: the log line shows far fewer queries on Joomla's database than before.

### 1.3.6 – Manager Dashboard: up to a year
- [ ] Manager Dashboard, From 01/08/2026 To today (more than 31 days): the table shows every date (scroll sideways), the cards count the whole period.
- [ ] All Departments with many employees and a whole year: the message asks to choose a department or an employee and says how many can be shown (25 for a year).
- [ ] Export PDF (A3) for a few employees and three months: several tables "Part 1 of 3" … one row per employee.

### 1.3.5 – Diagnostics at the end
- [ ] Find Tables: the page shows *1. Tables*, *2. Check a table*, then *Diagnostics* last; after **Run Diagnostics** the page opens at the report.

### 1.3.4 – Diagnostics: download only
- [ ] Find Tables → Run Diagnostics: only **Download report** under the report; it saves `biotime-diagnostics-<date>.txt`.

### 1.3.3 – New files after an update
- [ ] Update through System → Update → Extensions, then open a portal page **without** clearing the browser cache: in the page source the stylesheet is `…/com_biotime/css/portal.css?<version>`.
- [ ] Portal pages: `portal.css?1.3.3` and the scripts with `?1.3.3`.

### 1.3.2 – Diagnostics: copy and download
- [ ] Find Tables → Run Diagnostics → **Copy report**: "Copied to the clipboard." appears; paste in a text editor: the whole report.
- [ ] **Download report**: a file `biotime-diagnostics-<date>.txt` with the same report.

### 1.3.1 – Find Tables: some columns
- [ ] Find Tables → Diagnostics: `auth_user` shows `[some columns]` (not NOT READABLE). In the list it has the *Some columns* badge.
- [ ] Check `auth_user`: an info note explains the partial grant; `password` shows *not granted*; the other columns show how often they are filled.

### 1.3.0 – Find Tables
- [ ] Components → ZKBioTime → **Find Tables** (submenu) opens for a super user; another administrator gets 403.
- [ ] **Run Diagnostics**: the report lists the portal, connection (*Safe for the portal: yes*), each known table as ok / NOT READABLE / missing, the codes in use and the recent data. **Copy report** copies it. It holds no person's name, employee code, address, database user or password.
- [ ] **Find Tables**: every known table shows *Readable* (or *Not found*); other tables of the server are listed below them; the search filter narrows the list.
- [ ] **Check** on `att_leave`: columns and types, `workflowinstance_ptr_id` as PK, FK → `workflow_workflowinstance.id` (link opens that table); **Check** `workflow_workflowinstance`: *Tables that point to this one* lists `att_leave` and `workflow_nodeinstance`; `approval_status` lists values such as 1, 2, 3 with counts.
- [ ] A table the user may not read shows its columns with "may not read this table"; a name like `x; DROP` is refused.

### 1.2.9 – My Attendance pages
- [ ] My Attendance, From 01/08/2026 To 31/07/2027: the table shows 31 days with *Previous / Page 1 of 12 / Next* under it; Next goes to the following days and keeps the dates and the chosen card.
- [ ] Choose a card (e.g. Late In): the list starts again at page 1 and has as many pages as needed.
- [ ] A single month shows no pager.

### 1.2.8 – Every page opens at once while it updates
- [ ] My Leaves and My Approvals: open, wait longer than the cache time, open again: the page appears at once with "Showing your data from … Updating…", then current data.
- [ ] Manager Dashboard: open a department, wait longer than the cache time, open it again: same note, then current data. Filters, the date range and paging still work after the update.
- [ ] Remove a department from a manager in ZKBioTime, wait longer than the cache time: the Manager Dashboard no longer lists its employees, even before the update finishes.
- [ ] Export PDF (A4/A3) after a punch was just made: the PDF has it (never an older copy).

### 1.2.7 – Calendar legend
- [ ] Calendar of a full-time employee: the legend has no *Rest Day*.
- [ ] An employee whose ZKBioTime shift leaves a weekday without working hours: that month's legend lists *Rest Day* and the day shows ○.

### 1.2.6 – Pages open at once while they update
- [ ] Open My Dashboard, wait longer than the cache time (Integration Settings), open it again: it appears at once with "Showing your data from … Updating…" above the title (with a small spinner), then the note disappears and the page shows current data.
- [ ] Same on My Attendance, the Calendar, a day's details and My Punches; the filters and date picker still work after the update.
- [ ] While the note shows, change a filter: the filter is applied (the page is not replaced under it).
- [ ] Stop the BioTime server's database (or block it) and open a page after the cache time: the older page stays with "Could not update just now…".
- [ ] The Manager Dashboard, My Leaves and My Approvals never show the note.
- [ ] With *Cache time* 0, no page shows the note.

### 1.2.5 – My Punches titles
- [ ] My Punches: the titles read "Punches per Month" and "Punches per Device", without the year. Choose one month: "Punches per Device, November".

### 1.2.4 – My Punches cards
- [ ] My Punches, all months: the five cards show no year under their values. Choose one month: the cards show the month's name only.

### 1.2.3 – Dashboard charts
- [ ] My Dashboard: under the monthly charts, each month has its year under the name (Dec 2026, Jan 2027); on a phone too.
- [ ] Total Late In and Early Out per Month: a month with late in but no early out has its column centred above the month's name.
- [ ] Attendance per Month: the legend has space above it, like the other cards.

### 1.2.2 – PDF totals aligned left
- [ ] Export PDF (A4) and (A3): Late In, Early Out and Total Exceptions, titles and values, start at the left of their column, like the dates.

### 1.2.1 – PDF column widths
- [ ] Export PDF (A4) and (A3) for a whole month: every day column has the same width; Late In, Early Out and Total Exceptions are only a little wider than a day (enough for their titles); nothing is cut off at the right edge.
- [ ] A long employee name wraps inside the Employee column.

### 1.2.0 – PDF file made on the server
- [ ] Manager Dashboard → **Export PDF (A4)**: a PDF file downloads at once (no print dialog), A4 landscape, the right way up; letterhead, filters, cards and table; page numbers; the header row on every page.
- [ ] **Export PDF (A3)** for a whole month and a large department: one A3 landscape table, each employee one row; it arrives within about 10 seconds.
- [ ] Open the file in Adobe Reader / Edge: an employee or department name in Arabic reads correctly.

### 1.1.2 – Report on its own page
- [ ] Manager Dashboard → Export PDF (A4) and (A3): the new tab shows only the report (no site header, menu, cookie notice or pop-up); the print dialog opens at once; *Save as PDF* gives a file with the report only, on A4 or A3 landscape.
- [ ] With the cookie notice not yet accepted on the site, the report still shows no notice.

### 1.1.1 – Leave statuses
- [ ] My Leaves: a leave that ZKBioTime shows as approved is *Approved* (green), and the Approved card counts it; Approved Days adds its days.
- [ ] A leave entered directly in ZKBioTime (without approval stages) shows no current stage and does not appear in anyone's My Approvals.

### 1.1.0 – My Leaves and My Approvals
- [ ] On the BioTime server, run the new `GRANT SELECT …` for the leave tables (docs/DATABASE.md). Before that, both pages say the requests cannot be shown yet.
- [ ] Components → ZKBioTime → Options → Permissions: allow *View My Leaves* (employees) and *View My Approvals* (approvers). Menus → Add New Menu Item → ZKBioTime → *My Leaves* and *My Approvals*.
- [ ] My Leaves: compare a few requests with ZKBioTime's own leave list: leave type, dates, days, **status** (Pending / Approved / Rejected / Revoked) and the stages. If a status name differs from ZKBioTime's, note the request and both names.
- [ ] My Approvals as an approver: the requests waiting at their stage in ZKBioTime appear (and only those); after approving one in ZKBioTime it moves to *Approved or rejected by you*. As an employee who approves nothing: both lists are empty.

### 1.0.20 – New users switch text
- [ ] Integration Settings → Employee Mapping → *New users*: with *Wait for administrator approval* chosen, the words are on one line next to the switch and nothing overlaps the description; also on a phone-sized window.

### 1.0.19 – New users: approve automatically or wait
- [ ] After the update, users who were waiting show as *Waiting for approval* in User Mappings (filter Status); mappings suspended for other reasons stay *Suspended*.
- [ ] Integration Settings → Employee Mapping → *New users* is *Wait for administrator approval*. A new user found by e-mail sees "…waiting for an administrator to approve it" and is listed as *Waiting for approval*; **Confirm** lets them in.
- [ ] Switch *New users* to *Approve automatically* and save: a waiting user is let in on their next visit; a brand-new user found by e-mail is let in at once.
- [ ] With either setting, a user whose Joomla e-mail changes is *Suspended* until you confirm them.

### 1.0.18 – Audit fixes
- [ ] Integration Settings has no *Modules* section; saving still works.
- [ ] My Dashboard: the chart legends, the Attendance per Month bars and the Punches per Device bars look as before; the month arrows on My Attendance and the Calendar are hidden at the first and the current month.
- [ ] User Mappings: choosing a Status, Source, sort order or list limit applies at once.
- [ ] Manager Dashboard: Export PDF works; `…&view=dashboard&layout=print` shows the normal dashboard; `…&view=dashboard&format=raw` is not found.
- [ ] With Joomla's HTTP Headers plugin and a strict Content-Security-Policy (no `'unsafe-inline'` for styles, nonce on), the portal pages show no CSP error in the browser console.

### 1.0.17 – Export buttons
- [ ] Manager Dashboard: *Export PDF (A4)* then *Export PDF (A3)*, A4 blue and A3 green; the note beside them explains A4 and A3.

### 1.0.16 – Export PDF in A3
- [ ] Manager Dashboard, a whole month: **Export PDF (A3)**: the print dialog shows A3 landscape; every day of the month is in one table and each employee is one row; the text is readable when printed.
- [ ] **Export PDF (A4)** for the same month: A4 landscape, the days in parts of up to 12 as before.
- [ ] If the printer has no A3, choose *Save as PDF* (or *Fit to page* when printing).

### 1.0.15 – Missing Punches per Month, Employee Information
- [ ] My Dashboard: *Employee Information* looks like the *Today* panel (title, labels above values); on a phone two per row.
- [ ] My Dashboard: *Status per Month* is gone; *Missing Punches per Month* is the second card, next to Total Attendance: two columns per month (missing morning, missing afternoon); hovering a column shows the month and the days; the legend totals equal the Missing Morning Punch and Missing Afternoon Punch cards.

### 1.0.14 – PDF always landscape, site name; cards
- [ ] Export PDF for 1 day and for 20 days: both A4 landscape; the site name (Global Configuration) at the top, then the "Attendance Report" band.
- [ ] My Dashboard, My Attendance and the Manager Dashboard: Total Late In and Total Early Out show only the time (no "N days"); Average Check-In and Check-Out show only the time.

### 1.0.13 – Chart names, cards, phones
- [ ] My Dashboard: no *Statistics* heading; the charts are named Total Attendance, Status per Month, Total Late In and Early Out per Month, Average Check-In and Check-Out per Month, Attendance per Month, Punches per Device.
- [ ] My Dashboard cards have no line under the numbers and are as tall as on My Attendance.
- [ ] On a phone (390 px) every chart's axis text is readable, month names do not overlap, and the monthly rate bars show the month above the bar.

### 1.0.12 – Statistics cards
- [ ] My Dashboard: *Statistics* is a heading without a box around it; each chart (Days so far, Days per month, Late in and early out, Average check-in and check-out, Attendance rate per month, Your Devices) is its own card with its title in the header and a line under it; two cards per row on a wide screen, one on a phone.

### 1.0.11 – Export PDF, white space under the footer
- [ ] Manager Dashboard with a From date and a whole department (more rows than fit the table box): no white space under the site footer.
- [ ] Integration Settings → Report Letterhead: choose the logo (letterhead banner), the two header lines and the footer lines; save. A logo outside `images/` or a colour like `red` is refused.
- [ ] Manager Dashboard, 5 days or fewer → **Export PDF** (left, under the table): a new tab opens the print dialog; the preview is A4 landscape (1.0.14: always), page number on every page, every employee (not only the first 50).
- [ ] The same for 16 days: A4 landscape, the dates in two tables (Part 1 of 2, Part 2 of 2), the totals in the last one; the header row repeats on every page and no employee row is split.
- [ ] Save as PDF: the Arabic header and footer lines read correctly; the web and e-mail addresses in the footer are links.
- [ ] With a status filter (e.g. Days Absent) the report lists only the matching employees and names the filter.

### 1.0.10 – Security review fixes
- [ ] Change your Joomla profile e-mail to a ZKBioTime administrator's: the Manager Dashboard still shows only your own departments (then change it back).
- [ ] After narrowing the database user (docs/DATABASE.md), every portal page and Test Database still work; `SELECT count(*) FROM django_session` as `joomla_portal` is refused.
- [ ] Integration Settings: change only the SSL mode and save: the database password must be entered again.
- [ ] A Joomla user who never opened the portal opens it: "…waiting for an administrator to approve it"; User Mappings shows them as Suspended / waiting for approval with their employee; Confirm: the portal opens for them. An employee already matched before the update is not affected.

### 1.0.10 – Workforce default
- [ ] With Detailed logging on, the second page load shows a connect time near 0 ms (the connection is kept); restart PostgreSQL on the BioTime server, reload: the page still works.
- [ ] Manager Dashboard: choosing another department is quicker than the first page load (departments and team kept for the cache time).
- [ ] My Attendance and the Manager Dashboard: the late-in + early-out column is headed Total Exceptions.
- [ ] Manager Dashboard opens with Workforce highlighted; after choosing Days Absent, Workforce shows everyone's days again.

### 1.0.9 – Faster Manager Dashboard, access log
- [ ] A manager whose ZKBioTime username is their e-mail address (e-mail field empty) sees the departments of that user's permissions.
- [ ] Manager Dashboard from 25 October to 5 November: as quick as a single month.
- [ ] A manager who gets "You don't have access…": `administrator/logs/com_biotime.php` says why (no employee, no ZKBioTime user, user without departments, or users not readable).

### 1.0.8 – Manager card order
- [ ] Manager Dashboard: Workforce, then All Days (highlighted); the Employee ID field shows "e.g. EXXXX, then Enter".
- [ ] On the BioTime server run the column grant from docs/DATABASE.md; as `joomla_portal`, `SELECT password FROM auth_user` is refused.
- [ ] Options → Permissions shows View Manager Dashboard but no View all departments. A manager with View Manager Dashboard, whose ZKBioTime user has the same e-mail as their employee record, sees exactly the departments of that user's data permissions; a ZKBioTime superuser's employee sees all departments; someone without a ZKBioTime user or managed department sees the "no access" message.

### 1.0.7 – All Days on My Dashboard
- [ ] My Dashboard starts with All Days; it equals Present + Absent + Leaves + Holidays + Weekends and opens My Attendance with every day of the school year.
- [ ] On My Dashboard, My Attendance and the Manager Dashboard, All Days is highlighted when no other card is chosen; on the Manager Dashboard it clears the chosen card, and Workforce is a plain count.

### 1.0.6 – Card order
- [ ] My Dashboard, My Attendance and the Manager Dashboard list the cards in the same order: days, punches, times, lateness, work.

### 1.0.5 – Card colours, Total Late
- [ ] No two cards on a page share a colour; a card with 0 keeps its colour.
- [ ] My Attendance: columns Late In, Early Out, Total Late (their sum), no Worked column.
- [ ] Manager Dashboard: the department list starts with "All Departments".

### 1.0.4 – Large teams, Employee ID search, weekend schedule
- [ ] As a Super User (View all departments), open the Manager Dashboard with All my departments: no "pcre.backtrack_limit" error; with more than 300 employees the page asks to narrow the list.
- [ ] Choose a department of more than 50 employees: the table shows 50 per page with Previous / Next; the cards count all of them.
- [ ] Employee ID: type E993 and press Enter: only that employee (or the IDs containing it).
- [ ] My Attendance on a weekend: Schedule shows "—", not "00:00–—".

### 1.0.3 – Leaves, Days Present, View all departments
- [ ] My Attendance, My Dashboard and Manager Dashboard show a **Leaves** card; clicking it lists only leave days.
- [ ] A **Weekends** card shows the weekend days so far; Present + Absent + Leaves + Holidays + Weekends = All Days.
- [ ] Days Present reads present / (present + absent); a leave day changes neither number. All Days = Present + Absent + Leaves + Holidays + weekend days.
- [ ] A Super User (or a group with View all departments) opens the Manager Dashboard and sees every department; a manager without it sees only the departments they manage in ZKBioTime.

### 1.0.2 – Department Manager, scrolling, rate bars
- [ ] In ZKBioTime, set a manager's employee as Department Manager of a department: the Manager Dashboard lists that department and those below it. An employee who manages no department sees "You don't have access to view departments …".
- [ ] Total Morning Punches and Total Afternoon Punches cards; the table's sideways scrollbar is visible without scrolling down; the date row and employee column stay while scrolling.
- [ ] My Dashboard: Attendance rate per month as bars (red < 70 %, yellow 70–94 %, green ≥ 95 %).
- [ ] My Attendance: choose Days Absent, then another month (list or arrow) or a From date: all days are shown again.
- [ ] With Detailed logging on, `administrator/logs/com_biotime.php` lines end with "database: connect … ms, N queries, … ms; page: … ms".

### 1.0.1 – Faster Manager Dashboard, dates as columns
- [ ] Manager Dashboard with a whole department and a month: opens within a few seconds (it was much slower in 1.0.0).
- [ ] One row per employee; a column per date with check-in and check-out (or the day's status); a day with late-in or early-out is amber with its minutes; Late In, Early Out and Total for the period at the end. The table scrolls sideways and the employee column stays.
- [ ] My Dashboard: the late/early bars are as wide as the check-in/check-out columns; Your Devices lists no device with 0; Period reads "From 01/08/2026 to <today>".

### 1.0.0 – Manager Dashboard, dashboard changes
- [ ] Give a managers' group *View Manager Dashboard* (Options → Permissions) and add a **Manager Dashboard** menu item for it. A manager sees their own department and the departments below it in the Department list (indented); the Employee list holds only their employees; a resigned employee is not listed.
- [ ] Default period is today; From/To shows up to 31 days. Cards: Workforce plus the My Attendance figures; clicking Days Absent shows only absent rows and jumps to the table; Workforce shows every row again.
- [ ] The table has Employee, Date, Check-In / Check-Out (one column; Absent, Weekend, Holiday or Leave when there are no punches), Late In, Early Out, Total (late + early).
- [ ] A user without the permission gets 403 on `index.php?option=com_biotime&view=manager`; a manager mapped to an employee without a department sees the "no department" message.
- [ ] My Dashboard Period reads "From 01/08/2026 to 31/07/2027"; the circles chart is gone; *Attendance rate per month* and *Your Devices* show instead.
- [ ] No explanatory note or "Updated" time under any portal page.
- [ ] My Attendance: All Days is the first card; after choosing Days Present, All Days shows every day again. Every card (also on My Dashboard) lands on the records table.

### 1.0.0 – Database only
- [ ] After the update from 0.10.0: Integration Settings has no Connection, Credentials, TLS or
      Daily Attendance Source sections, no Read attendance from, no Test Connection, Read
      Certificate Pin or Find Endpoints buttons; the Find Endpoints submenu is gone and
      `index.php?option=com_biotime&view=endpoints` answers 404.
- [ ] The database settings, timeouts and the stored database password are kept; Test Database
      still connects. `#__biotime_settings` has no `server_url`, `api_*`, `token_cache_*`,
      `daily_*` or `data_source` rows any more.
- [ ] The portal pages look as in 0.10.0 with the database (schedule, late-in, early-out, worked
      time, holidays); existing mappings still show the same employee.
- [ ] With the database engine set to Off, the portal pages say the connection is not set up yet.
- [ ] Stop the database (or block its port): the pages say ZKBioTime could not be reached; mapped
      users keep their mapping.


### 0.1.0 – Connection and authentication
- [ ] Install `com_biotime.zip` on a Joomla 6.2 test site (*System → Install → Extensions*).
- [ ] *Components → ZKBioTime → Integration Settings*: enter URL, port, JWT, username, password; **Save**.
- [ ] Status shows *API password: Stored (encrypted)*; the password field is empty after saving.
- [ ] **Test Connection** → "Connected to ZKBioTime with JWT … The API user can read N employees."
      N should match the number of employees in ZKBioTime.
- [ ] Open `administrator/logs/com_biotime.php`:
  - [ ] the line *list read from "data" (as documented)* — or note which form was logged;
  - [ ] the line *token renewed after …* — note whether it says *default lifetime used*;
  - [ ] no password, token or employee data anywhere in the file.
- [ ] Wrong password → "did not accept the portal's credentials".
- [ ] Wrong port or host → "could not be reached" within the connection timeout.
- [ ] *(0.1.1)* Internal name: Server URL `https://zkb.mysite.com`, Connect via `api.zkb.mysite.com`
      (and a port if the public one differs) → Test Connection succeeds; Read Certificate Pin shows
      the certificate of `zkb.mysite.com`. With Connect via emptied, the same URL fails when the
      Joomla server cannot resolve the internal name.
- [ ] If the server uses https: **Read Certificate Pin**, compare with the pin computed on the
      server (see README), save it, **Test Connection** again.
- [ ] Switch to *General Auth Token* (username + password, no token) → Test Connection.
- [ ] If ZKBioTime can issue a token in its UI: enter only the token → Test Connection.
- [ ] Token expiry: wait past the time shown in the success message, Test Connection again (still works).
- [ ] Remove the API user's personnel permission in ZKBioTime → Test Connection shows a permission error. Restore it.
- [ ] Stop ZKBioTime (or block the port) → "could not be reached". Start it again.
- [ ] Joomla: update by installing the same package again (settings kept); uninstall on a test
      site (tables `#__biotime_settings`, `#__biotime_audit`, `#__biotime_usermap` and `#__biotime_cache` removed).
- [ ] Send one sample JSON answer each for the JWT login (token replaced by `…`) and for
      `/personnel/api/employees/?page=1&page_size=1` (personal values replaced).

### 0.10.0 – Statistics, employee row, Attendance Management System
- [ ] My Dashboard has no Recent Activity; Statistics shows 5 charts (database): Days so far, Days per month, Late in and early out per month, Average check-in and check-out per month (floating columns, no lines), and the circles (one ring per figure, "of N working days" below), with the same totals as the cards. Hovering a bar, slice or point shows its value.
- [ ] With the API: 4 charts in 2 rows (no late/early chart).
- [ ] Under the heading, a table row: Department, Position, Employee ID, Name, Period "From 01/08/2026 to <today>". On a phone it shows one line per column.
- [ ] The note under the pages reads "Your schedule, late in, early out ... counts as a check-out." and "Weekend days: Friday, Saturday. They show as Weekend unless you punched that day."
- [ ] The note under My Dashboard and My Attendance reads "… come from the Attendance Management System; late-in and early-out appear once the system has calculated the day …". No portal page shows "ZKBioTime".
- [ ] My Attendance with From 01/08 and To today lists every day on one page (no page links).

### 0.9.0 – School year dashboard, From – To
- [ ] My Dashboard has no month arrows or month/year selection; under the heading: department · position · employee ID · name, then "From 01/08/2026 to <today>". Before August, the range starts on 1 August of last year.
- [ ] No Monthly Overview and no Your Devices panel on My Dashboard.
- [ ] Cards are 5 per row (database: 3 full rows) and include Holidays and Weekend Days Worked; the totals cover 1 August to today and match My Attendance for the same From – To.
- [ ] Clicking a card (e.g. Days Absent) opens My Attendance with From 01/08 – To today and that status.
- [ ] My Attendance: From and To are on a second line below Month, Year and Status. Choosing From alone shows that date to today; From + To shows that range (the table title shows the dates); choosing a Month clears both.

### 0.8.0 – Your Devices, Monthly Overview
- [ ] My Dashboard → Your Devices lists every device you have punched on or are registered on; devices not used this month show 0.
- [ ] Monthly Overview shows Present, Absent, Weekend, Holiday and Weekend Days Worked only; the bar has no orange or pink part.
- [ ] A day with only a check-in (or check-out) shows Present without a Missing Punch tag in My Attendance, the day details and the calendar (no "!", no legend entry); *Missing* still shows in the empty column.
- [ ] My Attendance has no Punches column; clicking a date opens the day details with its punches.

### 0.7.0 – Past months after an update, device names
- [ ] Right after updating, a past month (e.g. October) shows Late In and Early Out (not the copy cached by the previous version).
- [ ] Device names show without "Biometric - " everywhere (My Attendance punch details, day details, Devices You Used, My Punches).

### 0.6.2 – Schedules from shifts, cut-off from the timetable
- [ ] Today and the rest of the month show each day's schedule; it matches the employee's shift in ZKBioTime (Test Database → Shifts lists the day numbers). A temporary schedule for a date wins.
- [ ] A morning punch after the timetable's End Check-In counts as a check-out; on a day without a timetable the cut-off is 12:00.
- [ ] Late In and Early Out appear only on days ZKBioTime has calculated and equal its Time Card values.
- [ ] Weekend rows are blue; holiday rows sky blue.

### 0.6.1 – Database only
- [ ] With Read attendance from: Database, empty the API Server URL and save: accepted. A user with no mapping is matched by e-mail or the employee code field; User Mappings → map by code finds the employee by name.
- [ ] Existing mappings still show the same employee.

### 0.6.0 – Pages from the database
- [ ] Integration Settings → Database → Read attendance from: Database, save. My Dashboard shows the department and position, today's schedule, Late In and Early Out; the second row of cards shows Total Late In, Total Early Out, Late In + Early Out, Worked Time.
- [ ] Compare one month with ZKBioTime's Time Card / Transaction report for the same employee: schedule, late in, early out and worked time per day match. If late in is 60 times too large or small, set Duration unit.
- [ ] A public holiday shows as Holiday (not Absent); a day off in the schedule as Rest Day.
- [ ] My Attendance filters Late In, Early Out and Holiday list only those days.
- [ ] Cards Missing Morning Punch (no check-in) and Missing Afternoon Punch (no check-out) count those days and open My Attendance filtered to them.
- [ ] Read attendance from: API again: the pages look as in 0.5.1.

### 0.5.1 – Database Server and Connect via
- [ ] Integration Settings → Database: Server `local-name:7496` and Connect via `<public IP>:<port>` with Verify → Test Database connects, encrypted; the report shows `local-name:7496 → <public IP>:<port>`.
- [ ] Connect via with a name instead of an IP is refused; with SQL Server it is refused.

### 0.5.0 – Database (direct read)
- [ ] Integration Settings → Database: `postgres` as user is refused; Verify without a CA file is refused; changing the host without typing the password again is refused.
- [ ] Test Database with the read-only user (docs/DATABASE.md): connected, encrypted (with SSL on), not an administrator, read only by default, no table it may change; the punch, employee and device tables readable; the summary lists att_ tables with columns, no data.
- [ ] Test Database with a wrong password, a closed port and SSL off on the server: each shows its own message and hint.
- [ ] Developers: `BIOTIME_TEST_PG=host:port:database:user:password vendor/bin/phpunit --filter testRealPostgres` against a PostgreSQL with that read-only user.

### 0.4.9 – Styles scoped to the portal content
- [ ] With a template that adds `com-biotime` to `<body>` (e.g. Helix Ultimate): the site header, menus, modules and their pagination look the same on portal pages as on other pages; the portal pages look as before.
- [ ] Every portal page (and the "could not be matched" page) has `data-bt-root` on its content (browser inspector).

### 0.4.7 – Security and clean-up
- [ ] Log in to the administrator as a user with *Access Administration Interface* on the component but not Super User: `index.php?option=com_biotime&task=usermappings.display` answers 403.
- [ ] Users → Fields → employeeid: set *Editable In* to *Site and administrator* and allow Registered users to edit its value: an unmapped user's next visit is *not found* and the log says the field is editable. Restore the setting.
- [ ] Integration Settings: change the Server URL without typing the password → "type the password again". Type it → saved.
- [ ] My Attendance: `&status=checked_in` shows all days (no error); `&month=` a future month shows the current month; the → arrow is hidden on the current month.

### 0.4.6 – Speed
- [ ] After the update, the table `#__biotime_cache` exists (*System → Information → Database* or phpMyAdmin) and fills while the portal is used.
- [ ] `administrator/logs/com_biotime.php`: opening My Dashboard twice within 5 minutes reads ZKBioTime only once ("cached" on the second page line); a previous month opened again later the same day says "cached".
- [ ] Log out and in again: the pages are still "cached".
- [ ] Block ZKBioTime briefly after the daily check is due: one warning "Could not re-verify … trying again in 60 minutes", then pages are fast again (no new attempt for an hour).
- [ ] New punches appear within the Cache time.

### 0.4.5 – Date picker months, no "Unknown"
- [ ] My Attendance → Date: open the calendar, click ← to go to the previous month: it stays open; choose a day there and the page shows that day.
- [ ] With October selected in the Month list, the date calendar opens on October.
- [ ] Punch details (My Attendance and day details) never show "Unknown".

### 0.4.4 – Clean-up
- [ ] After the update: *Integration Settings* has no Leave Source section and no Leave information switch; Find Endpoints offers only *Save as Daily Attendance Source*.
- [ ] My Dashboard → Recent Activity: a **Note** column shows *! Missing Punch* for days with a missing check-in or check-out.

### 0.4.3 – Check-in before 12:00, check-out from 12:00, date picker
- [ ] A day whose only punch is in the afternoon shows it under **Check-Out** (check-in *Missing*); a morning punch recorded as "Check Out" shows under **Check-In**.
- [ ] Today shows Checked In (↘) after the morning punch and Checked Out (↗) after an afternoon punch; both are in the calendar legend.
- [ ] My Attendance → Date: clicking opens a calendar; choosing a day shows DD/MM/YYYY and filters at once; the field cannot be typed into.
- [ ] The browser tab reads "My Attendance - Site name" (or as set in Site Name in Page Titles), never with "|".
- [ ] Dashboard: Devices You Used has Fingerprint, Face, Total and a total row; Recent Activity has a Day column.

### 0.4.2 – Missing Punch, My Punches, DD/MM/YYYY
- [ ] After the update: a Biometric Devices menu item now opens **My Punches**; *Options → Permissions* shows *View My Punches* with the same groups allowed.
- [ ] My Attendance: a day with one punch shows that time under Check-In (or Check-Out for a check-out punch), *Missing* under the other, and **Present** plus **Missing Punch**. No *Incomplete* and no *Leave* anywhere.
- [ ] My Dashboard: 10 cards (6 then 4), all the same size; Monthly Overview counts that day under Present and under Missing Punch; Devices You Used lists every device used in the month.
- [ ] My Attendance: 8 cards (5 then 3), all the same size; the date filter takes 05/11/2026 as 5 November.
- [ ] Year lists start at 2025; dates show as DD/MM/YYYY.
- [ ] My Punches: compare a month's fingerprint and face counts with ZKBioTime's transactions for the same employee.

### 0.3.0 – Find Endpoints and punch states
- [ ] *Find Endpoints → Read the API list*: the list appears (or the message says none is readable; note which).
- [ ] Select the daily attendance (time card) endpoint, check it with a real employee code and one week: compare the field names and status texts with ZKBioTime, then save it.
- [ ] A day with only a check-out punch shows the time under Check-Out and *Missing check-in*.
- [ ] Record which description form worked (from the log).

### 0.2.0 – Employee mapping and portal

Preparation
- [ ] Users → Fields: the `employeeid` field exists for users and **only administrators can edit it**.
- [ ] Options → Permissions: the four portal permissions are *Allowed* for Registered.
- [ ] Menus: one menu item of each of the four types.
- [ ] Integration Settings → Daily Attendance Source (only if ZKBioTime offers calculated
      attendance): path, parameters and field names from `/api/docs/`.

Employee matching
- [ ] A user with `employeeid` filled in is matched to that employee (User Mappings: Active, Automatic).
- [ ] A user without the field is matched by e-mail; a user whose e-mail two employees share is *Ambiguous*; an unknown e-mail is *Not found*. Both see the "could not be matched" page.
- [ ] Map an unmatched user by employee code (New); try to map a second user to the same employee (refused).
- [ ] Change a matched user's `employeeid` → the mapping is *Suspended*; Confirm restores it.
- [ ] Re-match deletes the mapping; the next visit matches again.

Attendance (compare every value with ZKBioTime for the same employee and month)
- [ ] My Attendance: check-in and check-out per day; all punches with device and area.
- [ ] Attendance Calendar: colours and labels; day details; keyboard (Tab/Enter) and a phone.

Security
- [ ] Logged in as employee A, change URLs (`month`, `date`, add `emp_code=`/`employee_id=` of employee B): only A's data is ever shown.
- [ ] A user without permissions gets "You are not authorised" (403); a guest is sent to login.
- [ ] `administrator/logs/com_biotime.php`: one line per page; no passwords, tokens, names or e-mail addresses.

API failure and token expiry
- [ ] Stop ZKBioTime: pages show "ZKBioTime could not be reached", the rest of the page still works; start it again.
- [ ] Wait past the token lifetime: pages keep working (token renewed once).
- [ ] Cache time 0 and 5: "Updated hh:mm" changes as expected; a month loads in a few seconds with a warm cache.

Joomla
- [ ] Update from 0.1.x: settings kept; a separate port is now part of the Server URL.
- [ ] Uninstall on a test site: `#__biotime_settings`, `#__biotime_audit` and `#__biotime_usermap` removed.
