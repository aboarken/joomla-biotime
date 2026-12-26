# Reading ZKBioTime's database directly

The component reads everything from ZKBioTime's own PostgreSQL database, **read only**: punches,
employees, schedules, ZKBioTime's calculated attendance (late-in, early-out, worked hours,
overtime), leave and holidays. Since **1.0.0** this is the only source: the REST API integration
(server URL, API user, Test Connection, Find Endpoints, Daily Attendance Source) was removed.

0.5.0 added the connection and **Test Database**; 0.6.0 the portal pages read from it; 0.6.1
employees are matched from it too (`personnel_employee`: by the employee code field or by e-mail,
the daily re-check, and User Mappings).

What the pages then show, per day and per month:

| Value | Read from |
|---|---|
| Punches (time, state, device, area, fingerprint or face) | `iclock_transaction` |
| Schedule (timetable name, start and end) | ZKBioTime's calculation (`att_payloadbase` + `att_timeinterval`) where it exists; else the schedules: temporary schedule (`att_tempschedule`, `att_temporaryschedule`), then the employee's shift (`att_attschedule`), the attendance group's (`att_groupschedule`) or the department's (`att_departmentschedule`), with `att_attshift` + `att_shiftdetail` + `att_timeinterval`. So today and later days show their schedule too |
| Check-in and check-out | From the punches: check-in is the first punch before the cut-off, check-out the last punch from it. The cut-off is the end of the day's timetable check-in window (start + `att_timeinterval.in_above_margin`), or 12:00 on days without a timetable |
| Late in, early out, worked time | ZKBioTime's calculation, nothing is calculated by the portal: ZKBioTime 9.5 keeps it in `att_payloadpaycode` (pay codes *Late In* = L, *Early Out* = E, in `minutes`) and `att_payloadattcode` (*Worked Hours*), with the day's timetable in `att_payloadtimecard`; other builds in `att_payloadbase` (`late`, `early_leave`, `total_worked`). A day shows them once ZKBioTime has calculated it (Auto Calculate, e.g. nightly) |
| Leave | Leave pay codes (`att_payloadpaycode`, e.g. *Annual Leave*): the day shows the leave's name instead of Absent |
| Early and Late Overtime | Not read from ZKBioTime (1.3.48): calculated by the portal from the day's schedule (start and end), check-in and check-out. Early Overtime = schedule start − check-in; Late Overtime = check-out − schedule end; only when the schedule, the check-in and the check-out all exist. Not on a day with leave (1.3.49): a pending or approved request in `att_leave` covering the date, or leave in ZKBioTime's calculation. ZKBioTime's overtime pay codes (Normal OT, Holiday OT, `att_paycode.code_type` 2) are ignored, and never shown as leave |
| Absent, day off | `att_payloadbase` (`absent`, `day_off`) |
| Holidays (for everyone, the department or the attendance group) | `att_holiday`, `att_attemployee.group_id` |
| Department and position (My Dashboard) | `personnel_employee`, `personnel_department`, `personnel_position` |
| Leave requests (My Leaves, 1.1.0) | `workflow_workflowinstance` (the employee and the overall status) with `att_leave` (dates, days, reason, attachment's file name, leave type = `att_paycode`); each approval stage from `workflow_nodeinstance` (order, status, who decided, when, remark; `active` = the stage the request is at). Status 1 = pending, 2 = approved (verified on a ZKBioTime 9.5 server, 1.1.1), 3 = rejected, 4 = revoked. A finished request has no current stage; a stage of it without a decision time shows as *Not decided* (a server had such rows with status 7) |
| Requests to approve (My Approvals, 1.1.0) | Requests whose current stage (`workflow_nodeinstance.active`, not decided yet) lists one of the employee's approver roles (`workflow_workflownode_approver` + `personnel_employee_flow_role`) or was sent to them (`targeted`, `approver_employee_id`); never their own. Decided by them: stages with their `approver_employee_id` and an `approval_time` |

Shift cycles (UNVERIFIED, check with Test Database → Shifts): `cycle_unit` 0 = days (day 0 = the
schedule's start date), 1 = weeks (day 0 = Sunday), 2 = months (day 0 = the 1st). If the schedule
shown for today does not match ZKBioTime's, send the Shifts lines of the Test Database summary.

Monthly totals: total late in, total early out, both together, days late and early, worked time,
overtime, holidays. ZKBioTime does not document the unit of its duration columns: *Duration
unit = Automatic* compares each day's scheduled duration with its start and end time; set it to
Minutes or Seconds only if late-in values look 60 times too large or too small.

Reading from the database needs PostgreSQL (the database installed with ZKBioTime).

## 1. On the ZKBioTime server: a read-only user

ZKBioTime's settings file `attsite.ini` (in the ZKBioTime folder, section `[DATABASE]`) names the
engine, database name and port. With the PostgreSQL installed with ZKBioTime: port `7496`,
database `biotime`.

Back up the database first. Then, in **pgAdmin**: right-click the `biotime` database →
**Query Tool**, paste, choose your own long password, press **F5**:

```sql
CREATE ROLE joomla_portal LOGIN PASSWORD 'choose-a-long-password';
ALTER ROLE joomla_portal SET default_transaction_read_only = on;
GRANT CONNECT ON DATABASE biotime TO joomla_portal;
GRANT USAGE ON SCHEMA public TO joomla_portal;
```

Then let it read **only the tables the portal uses** (1.0.10). ZKBioTime's other tables hold
login sessions, API tokens and settings the portal never needs, and ZKBioTime's user accounts
(`auth_user`) hold password hashes: of those, only eight columns are readable, never the password.

```sql
GRANT SELECT ON personnel_employee, personnel_department, personnel_position, personnel_resign,
  iclock_transaction, iclock_terminal, iclock_terminalemployee,
  att_attemployee, att_payloadbase, att_payloadtimecard, att_payloadpaycode, att_payloadattcode, att_payloadovertime,
  att_timeinterval, att_holiday, att_attshift, att_shiftdetail, att_attschedule, att_groupschedule,
  att_departmentschedule, att_temporaryschedule, att_tempschedule, auth_user_auth_dept
  TO joomla_portal;
GRANT SELECT (id, username, email, emp_pin, is_active, is_superuser, can_manage_all_dept, del_flag) ON auth_user TO joomla_portal;
```

**My Leaves and My Approvals** (1.1.0) also read the leave requests and their approval stages.
Still read only: requests are made and approved in ZKBioTime.

```sql
GRANT SELECT ON att_leave, att_paycode, workflow_workflowinstance, workflow_nodeinstance,
  workflow_workflownode_approver, personnel_employee_flow_role
  TO joomla_portal;
```

If PostgreSQL answers *relation "…" does not exist* (another ZKBioTime version), remove that
name from the list and run it again.

### Leave actions (1.3.19, optional)

With **Integration Settings → ZKBioTime Database → Leave actions in the portal** on, approvers
**approve or reject** leave requests on My Approvals, and employees **cancel** their own pending
requests on My Leaves. The portal then changes the status columns of a request and its stages,
and nothing else: grant UPDATE on exactly these columns (no DELETE, no other table; INSERT only
for Request Leave, below):

```sql
GRANT UPDATE (approval_status, approval_time, approval_remark, approver, approver_instance)
  ON workflow_workflowinstance TO joomla_portal;
GRANT UPDATE (approval_status, approval_time, approval_remark, active, targeted, approver_employee_id)
  ON workflow_nodeinstance TO joomla_portal;
```

Keep `default_transaction_read_only = on`: every portal connection stays read only; only a leave
action opens its own short connection and makes just its transaction READ WRITE. Check the grants:

```sql
SELECT table_name, column_name FROM information_schema.column_privileges
WHERE grantee = 'joomla_portal' AND privilege_type = 'UPDATE' ORDER BY 1, 2;
```

(11 rows.) Without them, a leave action is refused and nothing changes (*The portal may not write
this to ZKBioTime yet*). To take the right away again: `REVOKE UPDATE ON
workflow_workflowinstance, workflow_nodeinstance FROM joomla_portal;`

What an action changes, as ZKBioTime 9.5 stores it (seen on a 9.5.2 server, December 2026):

| Action | Stage the request is at | Other stages | Request |
|---|---|---|---|
| Approve | status 2, time, remark, approver; no longer active | the next stage becomes active | at the last stage: status 2, time, remark, approver (employee code) |
| Reject (remark needed) | status 3, time, remark, approver | waiting stages: status 7 (closed) | status 3, time, remark, approver |
| Cancel (own request, no stage decided yet) | — | waiting stages: status 7 | status 4, time, remark, approver |

Only requests that have approval stages (an approval workflow in ZKBioTime: *Personnel → Workflow
→ Workflow Builder*, **Is Leave** on) can be decided in the portal; others are decided by an
administrator in ZKBioTime. The portal checks inside the action, with the rows locked, that the
request is still pending, that the employee approves the stage it is at (their ZKBioTime approver
role, as My Approvals lists it) and that it is not their own. ZKBioTime's own notifications and
attendance recalculation are not triggered by the portal: check one approval in ZKBioTime (the
request's stages and the employee's time card) before staff use it.

**Revoke unanswered leave requests** (1.3.26, *Integration Settings*, off by default) uses the same
UPDATE grants: a pending leave request with no approval action for the days chosen (7 by default:
since it was sent, or since its last stage was decided, `GREATEST(att_leave.apply_time,
max(workflow_nodeinstance.approval_time))`) gets the *Cancel* row of the table above, with the
remark *Revoked automatically: no approval action for 7 days.* and approver `portal`. Since 1.3.52
Joomla's scheduled task *ZKBioTime: revoke unanswered leave requests* looks for them (every hour;
System → Scheduled Tasks, added by the update); while that task is missing or disabled, a portal
page load does, at most every 15 minutes for the whole site. Up to 100 requests at a time; a
request another action holds is skipped. Each one is in the audit log.

### Request Leave (1.3.20, optional)

With **Integration Settings → ZKBioTime Database → Request Leave in the portal** on, employees
**request leave** on My Leaves (*Request Leave*: leave type, From and To date, or one date with
From and To time for part of a day, and a reason). The portal adds the request as ZKBioTime 9.5
stores one made there: a row in `workflow_workflowinstance` (pending), its leave in `att_leave`
and one row per approval stage in `workflow_nodeinstance` (the first one waiting). Grant, as
`postgres`, SELECT on the workflow set-up and INSERT on exactly the columns the portal writes:

```sql
GRANT SELECT ON workflow_workflowengine, workflow_workflownode TO joomla_portal;
GRANT INSERT (approval_status, employee_id, workflow_engine_id)
  ON workflow_workflowinstance TO joomla_portal;
GRANT INSERT (workflowinstance_ptr_id, start_time, end_time, apply_reason, apply_time, attachment, leave_day, pay_code_id)
  ON att_leave TO joomla_portal;
GRANT INSERT (node_name, order_id, approval_status, active, targeted, workflow_instance_id, workflow_node_id)
  ON workflow_nodeinstance TO joomla_portal;
GRANT USAGE ON SEQUENCE workflow_workflowinstance_id_seq, workflow_nodeinstance_id_seq TO joomla_portal;
```

The new rows get their ids from the tables' own sequences. If the last statement says a sequence
does not exist, look up its name and grant USAGE on that one:

```sql
SELECT pg_get_serial_sequence('workflow_workflowinstance', 'id'), pg_get_serial_sequence('workflow_nodeinstance', 'id');
```

Still no DELETE and no other table; `default_transaction_read_only` stays on. Check: the INSERT
grants (18 rows):

```sql
SELECT table_name, column_name FROM information_schema.column_privileges
WHERE grantee = 'joomla_portal' AND privilege_type = 'INSERT' ORDER BY 1, 2;
```

To take the right away again: `REVOKE INSERT ON workflow_workflowinstance, att_leave,
workflow_nodeinstance FROM joomla_portal;` (and turn the setting off).

How a request is made:
- **Leave types:** the pay codes of the leave kind (`att_paycode.code_type` 3); with *Leave types in
  Request Leave* (1.3.21), only the ones ticked there.
- **Whole day or Specific time** (1.3.21): a whole day runs from 00:00 on the first day to 23:59
  on the last, as ZKBioTime stores its own whole-day requests; a specific time is one date with
  both times. Every field is required except the attachment.
- **Days** (`leave_day`): whole days count calendar days, weekend days included, as ZKBioTime
  counts them (1.3.21; 1.3.20 counted working days only); weekend days only are refused. Part of a
  day is its hours over an 8-hour day, as ZKBioTime stores it (2 hours = 0.25, 2½ hours = 0.31).
  At most 60 days, starting at most 90 days ago and a year ahead.
- **Attachment** (1.3.21, optional): one PDF of at most 1 MB, renamed plainly
  with the date and time it was sent (1.3.22: `Ahmad Moussa Leave.pdf` →
  `ahmad-moussa-leave-08-12-2026-13-50-22.pdf`) and kept on the **Joomla** server in
  *Integration Settings → Attachments folder* (default `files/attendance`), which the portal closes
  to the web (`.htaccess` for Apache, `web.config` for IIS; on nginx add
  `location ^~ /files/attendance/ { deny all; }` for that folder). Since 1.3.51 the files are in a
  subfolder of it whose name (32 letters and digits, from the site's secret) nobody can guess, so
  a file's address cannot be typed on any web server. The portal records which request
  it belongs to in its own Joomla table `#__biotime_leave_attachments` (1.3.26). ZKBioTime's
  `att_leave.attachment` is left empty unless *Attachments in ZKBioTime too* is on: then it holds
  `portal/<name>` (as every portal request did in 1.3.21–1.3.25); the column is in the INSERT grant above. The file is given only through
  the portal, to the employee and the request's approvers. ZKBioTime's own screen shows the name
  but cannot open the file, which is not on the ZKBioTime server.
- **Refused** (nothing added) when it overlaps one of the employee's pending or approved requests.
- **Stages:** from the leave workflow (*Workflow Builder*, **Is Leave** on) for that leave type
  (or every type), the employee's department (or every department) and position (or every
  position), valid on the leave's first day; the most specific one wins. A step limited to a
  number of days (from / to day) is used only for leaves of that length. Without a workflow the
  request has no stage, and an administrator decides it in ZKBioTime.
- **Not in the portal:** ZKBioTime's own notifications to the approvers. Check one
  request in ZKBioTime (*Leave*, and its approval stages) before staff use it.

**Already set up with "all tables"** (before 1.0.10)? Narrow it, as `postgres`:

```sql
REVOKE SELECT ON ALL TABLES IN SCHEMA public FROM joomla_portal;
ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE SELECT ON TABLES FROM joomla_portal;
```

then run the `GRANT` statements above.

If Test Database says *read only by default: false*, the `default_transaction_read_only`
setting did not take: run `ALTER ROLE joomla_portal SET default_transaction_read_only = on;`
as `postgres` (it applies to new connections).

The user can read only those tables and change nothing: `default_transaction_read_only` refuses
every change, the component's connection is read only as well, and it sends nothing but `SELECT`.

Check it: register the server again in pgAdmin as `joomla_portal`, open the Query Tool on
`biotime` and run:

- `SELECT count(*) FROM iclock_transaction;`: a number;
- `CREATE TABLE test_x (i int);`: must fail (*cannot execute CREATE TABLE in a read-only transaction*);
- `SELECT password FROM auth_user LIMIT 1;`: must fail (*permission denied*);
- `SELECT count(*) FROM django_session;` (or any table not in the list): must fail (*permission denied*).

## 2. Network: only the Joomla server, encrypted

- `postgresql.conf` (ZKBioTime's `pgsql\data` folder): `listen_addresses` must include the
  network address (or `'*'`), then restart ZKBioTime's database service.
- `pg_hba.conf`, one line for the Joomla server's outgoing IP address only:
  `hostssl  biotime  joomla_portal  <JOOMLA-IP>/32  scram-sha-256` (older servers: `md5`).
- Firewall: forward the database port **only from the Joomla server's IP**. Never open it to
  the internet.
- Your hosting must allow outgoing connections to that port; ask them for the server's outgoing IP.
- **SSL**: across the internet the connection must be encrypted. PostgreSQL needs `ssl = on` and a
  certificate (`ssl_cert_file`, `ssl_key_file`). Copy the certificate (or its CA) to the Joomla
  server for *Verify*; without it choose *Require* (encrypted, certificate not checked).

## 3. In Joomla

*Integration Settings → ZKBioTime Database*:

| Field | Example | Notes |
|---|---|---|
| Database | PostgreSQL | |
| Server | `zkb-server.example.local:7496` | Host and port in one field. With *Verify*: the name on the database certificate. |
| Connect via | `203.0.113.10:7496` | Optional: the firewall's **public IP** and port that Joomla really connects to; the certificate is still checked against *Server*. An IP address only (PostgreSQL cannot take a name here). Empty: Joomla connects to *Server* directly, so then enter the public address there. |
| Database name | `biotime` | |
| User / Password | `joomla_portal` | |
| Encryption | Verify / Require | *Verify* needs the certificate (or CA) file on the Joomla server. |

So the local name goes in *Server* and the public address in *Connect via*,
or simply the public address in *Server* when the certificate has that name or with *Require*.
Changing *Server* or *Connect via* asks for the password again.

Save, then **Test Database**. The report shows:

- server version, whether the connection is encrypted;
- whether the user is an administrator, read only by default, or may change any table;
- the punch, employee, device, department, position and area tables, readable or not;
- every attendance (`att_…`), personnel and device table with its column names;
- a summary to copy (names only) for the next step.

The PHP extension `pdo_pgsql` (PostgreSQL) or `pdo_sqlsrv` (SQL Server) must be enabled on the
Joomla server (*System → System Information → PHP Information*).

SQL Server is supported by the test but UNVERIFIED on a real ZKBioTime server.
