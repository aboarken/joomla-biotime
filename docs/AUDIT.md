# Audit of com_biotime

Four full audits are recorded here: of version 1.3.52 (fixes in 1.3.53, directly below), of
version 1.3.49 (fixes in 1.3.50), of version 1.3.7 (fixes in 1.3.8) and of
version 1.3.6 (fixes in 1.3.7, sections 1 to 7). The first audit (1.0.17) is kept at the end.

## Fourth audit: version 1.3.52, fixed in 1.3.53

**What was done.**

- The tests (239) against a real PostgreSQL 16 with the portal's read-only user: none skipped, no
  deprecation.
- PHPStan level 5 on `administrator/src` and `site/src`; `node --check` on the scripts; `composer
  audit` for the test tools and the PDF library; the package built and checked.
- The code read again where a mistake costs most: who a Joomla user is matched to, every site and
  administrator task, the statements that write to ZKBioTime, the manager's and the Leaves
  Dashboard's scope, attachments, and everything added in 1.3.50 to 1.3.52 (scheduled task,
  installer, attachment subfolder, clean-up, page limit).
- **In a browser, for the first time in these audits:** Joomla 6.0.1 installed on PostgreSQL, the
  1.3.52 package installed in it (the scheduled task and its plugin were added), connected to the
  test ZKBioTime database, and used as a guest, an unmatched user, two employees (one an approver,
  one a manager of one department), a backend Manager and a Super User. About 70 checks.

**Result.** No Critical or High finding. Two bugs and two low security points, all fixed.

| # | Severity | Finding | Status in 1.3.53 |
|---|---|---|---|
| B1 | Medium (bug) | **The PDF sent with a leave request could not be opened** when kept in the portal only (the default since 1.3.26). `LeaveAttachmentStore::get()` gives the bare file name; `LeaveReader::attachmentFor()` read only `portal/<name>`. The unit tests passed the second form, so they did not show it. Found by downloading a file just sent. | **Fixed** (`LeaveAttachment::kept()`). Test added. |
| B2 | Low (bug) | **PHP notice on the daily clean-up**: `DbAuditLog::prune()` passed an expression to `bind()`, which takes a reference. | **Fixed**. Test added. |
| S1 | Low (security) | **A finished request's attachment stayed open to the approver role of its stage** when ZKBioTime left the stage row active (a request approved as a whole, or revoked). | **Fixed**: only while the request is not finished, as My Approvals lists it. Test added. |
| S2 | Low (least privilege) | `docs/DATABASE.md` granted UPDATE on `workflow_workflowinstance.approver_instance`, which the portal never writes. | **Fixed** in the document and the test's grants. |

**Checked in the browser and found correct**

- A guest is sent to the login page; `task=leave.display` (C1 of the third audit) answers 404; a
  user without the page's permission gets 403; an unmatched user sees only the notice.
- Approve, reject and cancel change nothing without the form token, with another user's token,
  on one's own request, on someone else's request, without the approver role, without a remark
  (reject) or once a stage was decided (cancel). A valid approval moves the request to its next stage.
- Request Leave: an overtime code, dates out of range, no reason, a `.php` file, a file that is
  not a PDF inside and an overlapping request are refused; a request always belongs to the
  logged-in employee whatever the form sends; the file gets a safe name in the hidden subfolder.
- Markup in a reason or remark is stored without tags and never runs in a page.
- The `return` address of an action never leads to another site.
- A manager of one department cannot see another department's employee by typing a code or a
  department id. The report needs the form token; the PDF is a PDF.
- The Leaves Dashboard answers 403 without its menu item, cannot be opened through a menu item
  of another access level, and shows (and gives attachments of) its menu item's leave types only.
- The scheduled task, run from Joomla's command line, revoked exactly the requests without an
  approval action for the days set and wrote them in the audit log.
- Administrator pages: 403 for a backend user who is not a Super User, also through
  `task=<controller>.display`; the saved database password is not in the settings page.

**Not covered.** Microsoft SQL Server (no server to test against); a real ZKBioTime 9.5 server;
Joomla on MySQL (the test site used PostgreSQL); web servers other than PHP's own.

**Noted, not changed.** PHPStan's other reports are type comments that do not match the code
(e.g. `AttendanceReader::employee()` returns `name` too), not faults. The page limit of the
Manager and Leaves Dashboards is counted in the session (third audit, O8). A resigned employee
keeps access until the daily check (O1).

## Third audit: version 1.3.49, fixed in 1.3.50

**What was done.** The tests (228), PHP and JavaScript syntax checks, the package check, the
dependency audits and a static analysis (PHPStan level 5) were run; three independent reviews read
the portal pages, the database and administrator side with installer and release workflow, and the
attendance logic (the logic findings were reproduced with the test fixtures). Each finding was
checked against the code before anything changed.

**Result.** One Critical finding, fixed. No SQL injection, no missing CSRF token on an action, no
unescaped output, no way for a URL value to choose another employee.

| # | Severity | Finding | Status in 1.3.50 |
|---|---|---|---|
| C1 | **Critical** (security) | **`task=leave.display` showed pages without the portal's checks.** Joomla gives every controller a display task; the login, page permission and report-token checks were only in `DisplayController`. The Leaves Dashboard model did not check the user itself, so every employee's leave requests were readable without logging in (since 1.3.36). Other pages stayed limited to the logged-in employee's own data. | **Fixed**: `LeaveController` refuses display; the Leaves Dashboard model checks login, match and permission. Test added. |
| M1 | Medium (security) | **The Leaves Dashboard's leave types could be bypassed** by opening its address without its menu item; attachments ignored the types. | **Fixed**: only from its menu item; attachments limited to the types of the user's Leaves Dashboard menu items. Test added. |
| M2 | Medium (security) | **A manager who lost every department kept the former team** from an older cached copy, for up to 7 days. | **Fixed**: "none" is cached too. |
| M3 | Low to Medium (security) | **Approve, Reject, Cancel were not limited to leave requests**: the id of another ZKBioTime request (overtime, manual log) was accepted from an approver of its stage, or its owner. | **Fixed**. Test added. |
| M4 | Medium (correctness) | **Night shifts got up to 16 hours of Early Overtime a day.** | **Fixed**: not calculated for a schedule that ends after midnight. Test changed. |
| M5 | Medium (correctness) | **Export with only total columns ticked printed empty totals.** | **Fixed**. |
| L1 | Low | Request Leave read (and cached) months for any year typed, before validation. | **Fixed**. |
| L2 | Low | A specific-time request longer than 8 hours counted more than 1 day. | **Fixed**. Test added. |
| L3 | Low | A leave ending at 00:00 removed the next day's overtime; the leave-request filter depended on the session's time zone at a month's edge. | **Fixed**. |

**The open items, fixed in 1.3.51**

| # | Severity | Finding | Status in 1.3.51 |
|---|---|---|---|
| O1 | Medium | **Resigned employees kept portal access** while their Joomla account was enabled: `personnel_resign` was not read when matching or re-checking a user. | **Fixed**: an employee with a resignation dated today or earlier is not read; a mapped user is suspended at the daily check. Without the grant on `personnel_resign`: as before. Test added. |
| O2 | Medium | **User Mappings, "Confirm" on a suspended row re-activated the old employee**, also after the employee-code field was corrected. | **Fixed**: refused when the field holds another code. Test added. |
| O3 | Medium | **Pay codes were recognised by symbol first.** A custom leave type with the symbol `L`, `E`, `A`, `H`, `W` or `P` was read as Late In, Early Out, Absent, Holiday, Weekend or regular time; a custom overtime code was read as leave when `att_paycode` could not be read. | **Fixed**: a leave type (`code_type` 3) is leave; more overtime names. Test added. |
| O4 | Low to Medium | **A manager's scope follows ZKBioTime's user** whose e-mail or username equals the employee's e-mail: whoever can edit an employee's e-mail in ZKBioTime can give that employee another user's departments. | **Switch added** (Integration Settings, on as before): off links users by the employee ID only. Not switched off by the update: managers linked by e-mail would lose their departments. Test added. |
| O5 | Low to Medium | **The approver check used the stage's role only**, not the workflow step's scope (`approver_by_overall`). | **Switch added** (off as before): on, a step that is not "overall" is approved by role holders of the applicant's department or of one above it. Off by default: how ZKBioTime itself applies the flag could not be verified. Test added. |
| O6 | Low | **Attachments are under the web root**, closed by `.htaccess` and `web.config` only. | **Fixed**: kept in a subfolder named from the site's secret. Test added. |
| O7 | Low | Unanswered requests were looked for on page loads, once per user session and 15 minutes. | **Changed**: once every 15 minutes for the whole site. Since 1.3.52 a scheduled task (plg_task_biotime) does it; page loads only while no such task is enabled. |
| O8 | Low | The audit table was never pruned; uninstalling kept the attachments folder; the heavy pages had no limit. | **Fixed**: entries older than 365 days are deleted daily; uninstalling deletes the folder; 300 page loads an hour per user (counted in the session). |
| O9 | Low | A split shift with a part after midnight took the wrong schedule end; a leave request for a settled month changed that day's overtime up to 24 hours later. | **Fixed**. Test added. |
| O10 | Low | Release workflow: the manifest version went into shell commands unchecked; nothing checked the committed PDF library against its lock file. | **Fixed**. |

## Second audit: version 1.3.7, fixed in 1.3.8

**What was done.** Three independent reviews read the code again, with the first audit's report in
hand and the instruction to report only what it had missed: the employee and manager pages, the
administrator side with installer, schema, manifest and release workflow, and the data layer. Each
finding was checked against the code (the data-layer findings H1 to M4 were also measured against
the PostgreSQL fixture) before anything changed.

**Result.** No Critical finding. No new way for a request to reach another employee's data. Two
High findings, both about wrong figures rather than access, and both fixed.

| # | Severity | Finding | Status in 1.3.8 |
|---|---|---|---|
| H1 | High (correctness) | **A month that could not be read became a month of absences.** After a failed read (outage, timeout, permission) every past working day was "Absent" and the rate 0%, on cards, charts and the manager's printed and PDF reports. | **Fixed**: days of such a month have no status. Test added. |
| H2 | High (correctness) | **Days before the hire date were Absent.** A new employee had every earlier working day of the school year counted as absent, also in the manager's reports. | **Fixed**: the hire date is read with the daily rows; earlier days have no status. Test added. |
| M1 | Medium | **No memory of a failed connection.** Each month and type connected again: 9 attempts for 4 months, about 25 connect timeouts for a school year, far more on the Manager Dashboard. | **Fixed**: one failure per page is remembered. Test added. |
| M2 | Medium | **The month that just ended was frozen for 24 hours** from its first view. | **Fixed**: the long time applies once the month ended 7 days ago. Test added. |
| M3 | Medium | **Cached months were not tied to the settings that shaped them** (server, database, time zone, duration unit). | **Fixed**: the cache is emptied when one of them changes. |
| M4 | Medium (security) | **Stale form state in User Mappings.** After a failed save for user A, opening user B showed and posted A's id: B's code would be mapped to A. | **Fixed**: the kept values are used only for the same user. |
| M5 | Low to Medium (security) | **An unconfirmed match reserved the employee.** A user who set a colleague's e-mail on their own account got a waiting row that made the colleague "ambiguous" and the administrator's mapping fail ("already mapped"). No data was exposed. | **Fixed** for the administrator: mapping by code removes another user's waiting or suspended row (audited as `mapping.release`). Automatic matching still treats the first waiting row as owner (**open**, see below). Test added. |
| L1 | Low (security) | **Attendance was read by employee code without checking the mapped employee id.** A code reissued in ZKBioTime showed the new holder's data until the daily re-check. | **Fixed** on the user's pages and for the manager's departments. Test added. |
| L2 | Low | **Database "Off" could not be saved with a stored password.** | **Fixed**. Test added. |
| L3 | Low | **A unique-key race in mapping gave an error page.** | **Fixed**: "already mapped". |
| L4 | Low | **Diagnostics**: success message after a failed run; failure detected by the word FAILED anywhere; downloads counted against the table-check limit. | **Fixed**. |
| L5 | Low | **User Mappings search was case-sensitive on PostgreSQL-hosted Joomla.** | **Fixed**. |
| L6 | Low | **The report quota was spent before the report was known to be producible.** | **Fixed**. |
| L7 | Low | **The read-only guard refused SQL Server `[bracketed]` names that are keywords** (error page in Find Tables). | **Fixed**. Test added. |
| L8 | Low | **A time zone alias stopped the readers** (the 1.3.7 fix C7 passed aliases the reader then refused). | **Fixed**. |
| L9 | Low (supply chain) | **The package job held a write token while running the test tools.** | **Fixed**: read-only build job; a separate upload job that runs no repository code. First real run is the 1.3.8 release. |
| I1 | Info | Settings audit rows lacked the actor; rematch audited "ok" without a mapping; the log file stayed after uninstall; any non-html format passed the report gate; a variable name in this document. | **Fixed**. |

**Open after this audit** (in addition to S2, S3, S10, S11, S12, C4, C10, C11, J4 and J8 below):

- **Attendance rate and weekend work.** A worked weekend day counts as a working day in "Days
  Present" (18 of 22 instead of 16 of 20 in the reviewer's example). Left as it is: it is a
  definition, not an error, and changing a figure managers already read needs the owner's decision.
- **My Approvals** applies its limit of 200 before removing repeated requests, and leaves out
  requests whose status is NULL. Not changed without a live server to check the statuses against.
- **Mappings of deleted Joomla users** stay in the table (labelled in the list). Since 1.3.8 they
  no longer block the administrator unless they are active; *Re-match* removes them.
- **Cache minutes = 0** makes every Manager Dashboard page a full team read. Keep the cache on.
- **Resigned employees** leave the manager's team list on the resignation date, also for reports
  of earlier months.
- **Keyboard use:** filters submit when a select changes, and the background update replaces the
  page content, which moves keyboard focus to the top. Not changed without browser testing.
- **Column look-ups** for `auth_user` do not filter by schema; **error classification** reads the
  driver's text before the SQLSTATE. Both can only hide data, not expose it.
- **Replacing a release:** a manual run for a version that already has a release replaces its
  files. Never re-run a release after changing code without raising the version.
- **Audit table:** never purged (C10). No retention period was chosen for the owner.
- **S3** (password not bound to the server) was looked at again and left open: the attack needs
  write access to Joomla's database, and a failed migration of the stored password would stop
  the portal.

**Tests (1.3.8).** `phpunit --display-deprecations --fail-on-deprecation --fail-on-skipped` against
the PostgreSQL 16 fixture: 145 tests, 965 assertions, all passed, none skipped (PHP 8.3.6). PHP lint
clean. `composer audit` for both lock files: no advisories. Package built and verified.
**Not run:** PHPStan (its download is not reachable from this environment), PHP 8.4/8.5 (CI only),
a live Joomla or ZKBioTime, a browser, SQL Server.

# First full audit: version 1.3.6, fixed in 1.3.7

## 1. Executive summary

**What was done.** Four independent reviews covered the whole repository:
- the employee and manager pages (`site/`);
- the administrator side (settings, mappings, Find Tables, installer);
- the database layer and performance;
- Joomla conventions, build and CI.

Every finding was checked against the code before anything changed. One finding turned out to
be wrong and was left alone (C12 in §4). Then I ran the dependency audits, the full test suite
against a real PostgreSQL fixture, and the package build.

**Result.**
- **No Critical or High finding.** Every page requires login and its Joomla permission.
- **No request value can select another employee:** the employee is always the server-side
  mapped identity, and manager filters only narrow what ZKBioTime allows.
- **Every value is escaped where it is output.** All SQL is bound or uses quoted catalogue
  identifiers.
- **The ZKBioTime database connection is read-only and encrypted.** The stored password is
  AES-256-GCM.

That no finding was rated Critical or High does not mean the portal is free of vulnerabilities.
This was a code review, not a penetration test of a live site.

**Fixed in 1.3.7.**
- One Medium security issue: **Confirm** could turn a user-typed employee code into a mapping.
- Three Medium correctness or performance issues:
  - leave days shown as Absent;
  - raw language keys shown instead of database error messages;
  - hundreds of cache queries per Manager Dashboard page.
- One installer bug: the date format was reset on every update.
- Several Low items.
- CI now runs the PostgreSQL tests and a dependency audit.

## 2. Architecture

| Part | What it is |
|---|---|
| Platform | Joomla 6 component (`com_biotime`), PHP 8.3–8.5, namespaced MVC (`BiotimePortal\Component\Biotime`), service provider (`administrator/services/provider.php`), `MVCComponent` with a `RouterView` SEF router, web assets in `media/joomla.asset.json`. |
| Data source | ZKBioTime 9.5's PostgreSQL database, read with PDO by a dedicated read-only user (`default_transaction_read_only`, SELECT grants, a column grant on `auth_user`), over TLS. Nothing is written to ZKBioTime. |
| Identity | Joomla user → ZKBioTime employee mapping (`#__biotime_usermap`): by an admin-only profile field, by e-mail (waiting for approval by default), or by an administrator. |
| Pages | My Dashboard, My Attendance, Calendar, Day, My Punches, My Leaves, My Approvals, Manager Dashboard (team scope from ZKBioTime's user/department permissions), print page and server-side PDF (bundled mPDF 8.3.1). |
| Cache | Per user and employee in `#__biotime_cache` (plain JSON, no secrets). It may be served past its time for up to 7 days while the page reloads itself in the background (`refresh.js`); team scope and approver lists never are. |
| Administrator | Integration Settings (password encrypted with AES-256-GCM, key from `BIOTIME_PORTAL_SECRET` or Joomla's `secret` through HKDF), User Mappings, Find Tables (read-only schema explorer and Diagnostics). Super user only (`core.admin`). |
| Audit and limits | `#__biotime_audit` (identity events, admin actions, PDF exports), rate limits on Test Database, Find Tables and PDF exports. |

The design keeps the separation it had: readers (SQL) → `AttendanceService` (rules, cache) → models → views and templates. The audit added no new layers.

## 3. References used

- **Joomla 6.2.0 core source** was the authority for every API claim: MVC base classes,
  `BaseController::checkToken()`, `WebAssetManager`/`ScriptsRenderer` versioning,
  `Installer::update()` (no `flushAssets()`), `InstallerAdapter` (preflight before
  `storeExtension()`), and the `@deprecated` tags.
  - [Joomla Manual](https://manual.joomla.org/)
  - [Joomla coding standards](https://developer.joomla.org/coding-standards.html)
- **OWASP:**
  - [OWASP Top 10 (2021)](https://owasp.org/Top10/): A01 broken access control, A03 injection, A04 insecure design, A05 misconfiguration, A06 vulnerable components, A07 identification and authentication, A09 logging.
  - [OWASP ASVS 4.0.3](https://owasp.org/www-project-application-security-verification-standard/): V4 access control, V5 validation and encoding, V6 cryptography, V7 errors and logging, V13 API.
- **PostgreSQL:**
  - [GRANT](https://www.postgresql.org/docs/current/sql-grant.html) (column privileges)
  - [AT TIME ZONE](https://www.postgresql.org/docs/current/functions-datetime.html#FUNCTIONS-DATETIME-ZONECONVERT) (POSIX offsets read the other way round)
  - [libpq SSL modes](https://www.postgresql.org/docs/current/libpq-ssl.html)
- **PHP:**
  - [`#[\SensitiveParameter]`](https://www.php.net/manual/en/class.sensitiveparameter.php)
  - [DateTimeZone](https://www.php.net/manual/en/class.datetimezone.php)

## 4. Findings and what was done

The severity scale is Critical, High, Medium, Low and Informational. In the Status column, **Fixed**
means changed in 1.3.7, **Open** means a remaining risk (see §6), and **Invalid** means the finding
was checked and is not a problem.

### Security

| # | Severity | Finding | Affected | Status |
|---|---|---|---|---|
| S1 | Medium | **Confirm accepted a user-typed code.** When the employee code profile field is editable by users, matching refuses it but keeps the typed code on a "Not found" row. An administrator who ticked that row and clicked **Confirm** mapped the user to that employee and gave them the employee's attendance and leave (IDOR through the approval flow). | `Identity/MappingManager::confirm()` | **Fixed**: only *pending* or *suspended* rows with a found employee can be confirmed, and only for the same ZKBioTime employee (`COM_BIOTIME_MAPPING_ERR_CHANGED` otherwise). Tests added. |
| S2 | Medium (config) | **Approve automatically restores matching by e-mail.** With *New users → Approve automatically*, a user who sets their Joomla e-mail to a colleague's ZKBioTime e-mail before the colleague's first visit is matched at once. Joomla does not verify e-mail changes. | `IdentityResolver`, setting `auto_approve_matches` | **Open by design**: the default is *Wait for administrator approval*, and the setting's description warns about this. |
| S3 | Medium (needs DB write) | **The encrypted password is bound only to the context `db-password`, not to the server.** Someone who can write to `#__biotime_settings` (another extension's SQL injection, a restored backup) could point the host elsewhere and receive the password. The settings form already refuses this. | `Security/KeyVault`, `Settings::dbConfig()` | **Open**: binding the encryption to host, port, user and SSL mode needs a migration of stored passwords. Recommended for a later version. |
| S4 | Low | **PDF and print exports were reachable by a plain GET.** Another page could make a manager's browser request reports, using up their 30-per-hour limit and loading the server (CSRF on a costly action). | `DisplayController`, `tmpl/manager/default.php` | **Fixed**: the Export PDF links carry the form token, and the report needs it (403 `COM_BIOTIME_REPORT_EXPIRED` otherwise). |
| S5 | Low | **My Approvals could show the previous waiting list** (other employees' requests) for one visit after the approver's ZKBioTime role was removed, while the page updated. | `ApprovalsModel` | **Fixed** in 1.3.7; **accepted** in 1.3.28, at the owner's request: My Approvals and the Manager Dashboard (departments, team) open at once with the last data like the other pages, and the update that follows replaces it with the current data within seconds. Approve, Reject and attachment downloads always check the current role, and the report and PDF never use older data. |
| S6 | Low | **The read-only SQL guard let through functions that change settings**: `set_config`, `pg_terminate_backend`, `lo_*`, `dblink`, `pg_read_file`. A persistent connection would keep such a change. | `Database/Query::rows()` | **Fixed**: these functions and SQL comments are refused. The database grant remains the real boundary. Tests added. |
| S7 | Low | **The no-JavaScript reload URL was trimmed of `/` but not `\`.** `/\host` can read as another site. | `DisplayController::updateInBackground()` | **Fixed**. |
| S8 | Low | **The password parameter could appear in exception traces** (`zend.exception_ignore_args=Off`). | `DbConnector` | **Fixed**: `#[\SensitiveParameter]`. |
| S9 | Low | **Settings changes were audited without detail.** Failed saves and failed Diagnostics were not recorded as such. | `SettingsController`, `TablesController` | **Fixed**: the names of changed settings are recorded (never their values); invalid saves are recorded as denied, failed Diagnostics as error, and downloads are recorded. |
| S10 | Low | **Super users can point Test Database or Find Tables at any host, and the CA file at any readable path.** Both need `core.admin` and a token and are rate limited. | `SettingsValidator`, `DbConfig` | **Open**: acceptable for super users; restrict if `core.admin` is delegated. |
| S11 | Low | **Rate limits count before they record**, so parallel requests can pass the limit. | `RateLimiter` | **Open**: low impact, admin and manager only. |
| S12 | Info | **A manager is linked to a ZKBioTime user by `emp_pin`, username or e-mail.** A shared mailbox or a username equal to an employee code can grant another account's departments. | `TeamReader::userScope()` | **Open**: site owner's decision (also noted in 1.0.17). |
| S13 | Info | **A raw report for an unmatched user gave a 500** ("view not found"). | `DisplayController` | **Fixed**: 403. |
| S14 | Info | **`sslmode=require` does not check the certificate.** | settings | **Open**: the default is *verify*; the README explains the modes. |

### Correctness and performance

| # | Severity | Finding | Affected | Status |
|---|---|---|---|---|
| C1 | Medium | **Leave days showed as Absent** when a leave pay code's name lacks the English word "leave" (custom or Arabic names). The older builds' `leave` flag was read but not used. | `AttendanceReader`, `AttendanceService::build()` | **Fixed**: any pay code that is not one of ZKBioTime's built-in codes (late, early, absence, holiday, weekend, regular) is leave, under its own name. The leave flag is used too. Cache version raised to 5. Tests added. |
| C2 | Medium | **Database errors on My Leaves, My Approvals and the Manager Dashboard showed raw keys** such as `COM_BIOTIME_ERROR_UNREACHABLE`. | 3 views | **Fixed**: mapped to the portal's messages (`SourceException::kindOf()`). |
| C3 | Medium | **The Manager Dashboard made one cache query per employee, month and type**: hundreds per page. | `ManagerModel`, `AttendanceService`, `DbUserCache` | **Fixed**: one query for the whole team (`getMany()`, chunks of 500). Tests added. |
| C4 | Medium | **Night shifts (end before start) are split at the wrong point.** | `AttendanceService`, `AttendanceReader` | **Open**: needs a design for shifts crossing midnight. The school has none today. |
| C5 | Low | **Every update reset the date format** YYYY-MM-DD to DD/MM/YYYY. | `script.php` | **Fixed**: only when updating from before 0.4.2 (the installed version is read in preflight). |
| C6 | Low | **The Day page accepted any year from 2000 to 2099** and cached months that cannot have data. | `DayModel` | **Fixed**: from the portal's first year to today. |
| C7 | Low | **A time zone alias (e.g. `Asia/Calcutta`) became UTC in the readers** but not in the service. | `provider.php` | **Fixed**: named zones are kept; only numeric offsets (POSIX sign) fall back to UTC. |
| C8 | Low | **A profile not found was cached for a day** (plus up to 7 days of stale copies). | `AttendanceService::profile()` | **Fixed**: kept only for the cache time; the same applies to an empty device list. |
| C9 | Low | **The attendance group was picked without ORDER BY** (two paths could differ). | `AttendanceReader` | **Fixed**: `ORDER BY id`. |
| C10 | Low | **Cache write race** (DELETE then INSERT), the user index unused, and the audit table never purged. | `DbUserCache`, `DbAuditLog` | **Open**: errors are logged and harmless; housekeeping for later. |
| C11 | Low | **Team list capped at 2000 employees without a notice.** | `TeamReader` | **Open**. |
| C12 | Info | **"Sort by status" in User Mappings does nothing.** | `UsermappingsModel` | **Invalid**: `m.status` is in `filter_fields`. |
| C13 | Info | **Duplicate assignment, orphan docblock, stale comments and menu description.** | various | **Fixed**. |

### Joomla conventions, build and CI

| # | Severity | Finding | Status |
|---|---|---|---|
| J1 | Medium | **The installer's delete lists were not checked against the package.** This is how `media/js/admin.js` was deleted after every update (1.3.0–1.3.3). | **Fixed**: `ObsoleteFilesTest` fails if a shipped file is on a delete list. |
| J2 | Medium | **CI never ran the queries against PostgreSQL** (about 10 tests skipped). | **Fixed**: CI starts the runner's PostgreSQL (with SSL), builds the fixture with `tests/Support/sql/setup-test-db.sh`, and runs the tests with `--fail-on-skipped`. |
| J3 | Medium | **No dependency audit in CI.** | **Fixed**: `composer audit` for the test tools and the bundled mPDF; Dependabot also watches the test tools. |
| J4 | Medium | **No static analysis.** | **Open**: PHPStan could not be run here (downloading and running it was not allowed in this environment). Recommended as a CI job with Joomla's libraries as scan paths. |
| J5 | Low | **The package could be released when PHP 8.4 or 8.5 failed**, and a manual run could release from any branch. | **Fixed**: `needs: php`; releases from `main` only. |
| J6 | Low | **The PDF temp folder was left after uninstall.** | **Fixed**. |
| J7 | Low | **README said Joomla 6.2, the installer checks 6.0.** | **Fixed**: the README says 6.0 or later, tested on 6.2. |
| J8 | Info | **`Factory::getApplication()` is used where `getCurrentUser()` or injection exist.** Duplicate helpers ("boot com_biotime", identity). `zkb.*` ACL prefix. The package zip is not reproducible. | **Open**: not deprecated in Joomla 6.2; a refactor without a functional gain. |
| J9 | Info (1.3.3) | **Joomla's extension update does not renew the media version.** | Fixed earlier: every asset carries the component version (`AssetVersionTest`). |

No deprecated Joomla 6.2 API is used. No implicit nullable parameter exists (PHP 8.4). The
`.sql` update files exist for every version in both drivers.

## 5. Tests performed (1.3.7)

| Check | Result |
|---|---|
| `vendor/bin/phpunit --display-deprecations --fail-on-deprecation --fail-on-skipped`, against a PostgreSQL 16 fixture (TLS 1.3, read-only user, column grant on `auth_user`) built by `setup-test-db.sh` | **137 tests, 942 assertions, all passed, none skipped** (PHP 8.3.6) |
| New tests | Confirm refuses a typed code or another employee; the SQL guard (functions, comments, words in literals); leave in any language and the leave flag; the batched cache read; the team-wide uncached lookup; the installer delete lists |
| `php -l` on every PHP file outside the bundled vendor folder | No errors (PHP 8.3) |
| `composer audit --locked`, root and `build/pdf` (mPDF 8.3.1) | No advisories |
| Template render harness (site and administrator pages) | All pages render; no missing language string; the export links carry the token |
| `build/build-package.sh` + `build/verify-package.py` | Package OK |
| PHP 8.4 / 8.5 | Run by CI only (not installed here) |
| PHPStan / PHPCS | **Not run** (see J4) |
| A live Joomla site | **Not available here.** Setting one up needed a new database account, which was not allowed. The TESTING checklist for 1.3.7 covers what to check on the real site. |

## 6. Remaining risks

- **S2:** *Approve automatically* trusts unverified Joomla e-mail changes. Keep *Wait for
  administrator approval*.
- **S3:** Bind the encrypted database password to the connection settings (with a migration),
  so someone with write access to the Joomla database cannot redirect it.
- **S12:** How managers are linked to ZKBioTime users (`emp_pin`, username or e-mail) is the
  weakest part of the Manager Dashboard's access model. Prefer `emp_pin`, and avoid shared
  mailboxes on ZKBioTime users.
- **C4:** Night shifts.
- **J4:** Static analysis in CI.
- **Leave statuses:** values other than 1 to 4 on the request (cancelled or withdrawn) are not
  verified against a live server. Find Tables' Diagnostics lists the values actually in use.

## 7. Recommendations

1. Add PHPStan (level 5 or higher, Joomla 6 libraries as scan paths) and PHPCS (Joomla standard)
   as CI jobs.
2. Bind the stored password to the connection settings (S3), with a one-time re-encryption.
3. Restrict the CA file to a folder, and hide driver error text from non-super-users, if
   `core.admin` is ever delegated (S10).
4. Make rate limits atomic (record first, then count) and purge old audit rows (S11, C10).
5. Use an upsert for cache writes, and delete a user's cache rows when the user is deleted (C10).
6. Design night-shift handling before a school with such shifts uses the portal (C4).

## Earlier audit: version 1.0.17, fixed in 1.0.18

Two independent reviews of the whole component, by reading the code (nothing was run against a
live site): one against the Joomla Manual and extension conventions, one for security. Every
finding was checked against the code before it was changed.

### Result

- **Security: no critical, high or medium finding.** No cross-site scripting, SQL injection,
  request forgery, secret leak, or way to see another employee's data was found.
- **Structure: no high finding.** The component follows Joomla's service-provider structure
  (namespaced MVC, `services/provider.php`, `InstallerScriptInterface`, a `RouterView` router,
  web assets through `joomla.asset.json`, language keys for every string).

### Fixed in 1.0.18

| # | Finding | Change |
|---|---|---|
| S1 | The PDF report reads the whole team (up to 300 employees × 31 days) without the cache and could be requested without limit. | At most 30 reports per manager and hour; each report is recorded in the audit log (`manager.pdf`). |
| S2 | A manager's departments and team were kept for the cache time (up to 60 minutes), so a permission removed in ZKBioTime kept showing that long. | Kept for at most 5 minutes. |
| S3 | Any `layout` could be asked for on any page (only an error page resulted). | Only the Manager Dashboard's `print` layout can be chosen; anything else is the page itself. |
| S4 | The stored logo path and colour were checked with `$`, which accepts a trailing line break. | Checked with `\z`. |
| J1 | The setting *Modules → Charts* did nothing since 0.9.0. | Removed (field, default, strings); its stored row is deleted on update. |
| J2 | `style=""` attributes (month arrows, chart legends and bars) need `'unsafe-inline'` under a strict Content Security Policy. | A CSS class and SVG attributes instead; no portal page has a `style` attribute. |
| J3 | The User Mappings filters used inline `onchange="this.form.submit();"`. | Joomla's `js-select-submit-on-change` class. |
| J4 | A session clean-up for versions before 0.4.6 still ran on every page. | Removed. |
| J5 | 17 language strings were no longer used. | Removed. |
| J6 | The release workflow used the runner's PHP, not the PHP 8.3 the component requires. | PHP 8.3 set up explicitly (action pinned to a commit). |
| J7 | Manifest and `access.xml` comments were misplaced or missing. | Corrected. |

### Not changed: decisions for the site owner

- **How a manager is linked to a ZKBioTime user.** The link uses the employee ID (`emp_pin` or
  username) or the e-mail of the employee record. Someone who can edit employee records in
  ZKBioTime, and who also has the Manager Dashboard permission, could set their own employee
  e-mail to an administrator's and see every department. Whether that matters depends on who may
  edit employees in ZKBioTime. Linking by `emp_pin` only would close it, but would break managers
  whose ZKBioTime user is linked by e-mail or username today, so it was left as it is.
- **Framing.** The component sets no `X-Frame-Options` itself; enable Joomla's *System – HTTP
  Headers* plugin for that. The portal has no state-changing action a frame could trigger.
- **Administrator-only inputs.** The CA file path and Test Database accept any path or host; both
  need Super User rights and a token, and Test Database is limited to 20 an hour.

### Noted, left for later (low)

- Portal CSS uses physical `left`/`right` in places and the month arrows are fixed: a right-to-left
  language would need logical properties.
- The date filter is always DD/MM/YYYY, whatever *Date format* is set to.
- The day details page has no clean URL of its own (`?view=day&date=…` under the menu item).
- Models and views call `Factory::getApplication()`; Joomla's `getCurrentUser()` is preferred.
- The Test Database summary for support requests is English only, on purpose.
