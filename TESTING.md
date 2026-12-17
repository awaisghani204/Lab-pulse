# LabPulse — Manual Test Checklist

Results recorded against local XAMPP (`Apache/2.4.58` on `http://localhost:8080/labpulse/`, `PHP 8.2.12`, `MariaDB 10.4.32`) and headless Chrome.

*(Note: XAMPP Apache is configured on port `8080` on this machine, so HTTP tests below ran against `http://localhost:8080/labpulse/`.)*

---

## Database

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 1 | Database | Import `database.sql` in phpMyAdmin or via `mysql` CLI into an empty database. | Imports with zero errors; creates `lab_rooms`, `machines`, `reports`, `staff`, and `submission_log`. | Pass | Imported cleanly into `labpulse` (exit code 0); re-seeded `attendant` afterward. |
| 2 | Database | Run the grid layout query (`SELECT row_pos, col_pos, pc_number FROM machines ORDER BY row_pos, col_pos;`). | Returns 4 rows of 5 PCs each (`1–5`, `6–10`, `11–15`, `16–20`), all `working`. | Pass | Verified 4 rows: `1..5`, `6..10`, `11..15`, `16..20`. |
| 3 | Database | Insert an open report for PC `1` (`keyboard`), then try to insert a second open report for PC `1` (`keyboard`). | Second insert fails with duplicate-key error `1062` on `uq_reports_open_key`. | Pass | Failed with MySQL error `1062` (`Duplicate entry '1|keyboard'`). |
| 4 | Database | Update the first report for PC `1` (`keyboard`) to `resolved` with `resolved_at = NOW()`, then insert a new open report for PC `1` (`keyboard`). | New open report succeeds while the resolved report remains in history. | Pass | Verified `1` resolved and `1` open row coexist. |

---

## Config

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 5 | Config | Open `http://localhost:8080/labpulse/config/`, `.../config/db.php`, and `.../config/config.local.php` in a browser. | Apache blocks access and shows HTTP `403 Forbidden` via `config/.htaccess`. | Pass | All three returned HTTP `403`. |
| 6 | Config | Verify `config/db.php` connects to MySQL/MariaDB (for example, via a quick PDO check or `api/machines.php`). | Connects with no error and queries the `20` machines cleanly. | Pass | Returned `machines = 20`. |

---

## Grid API

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 7 | Grid API | Send `GET http://localhost:8080/labpulse/api/machines.php` in browser or Postman. | Returns HTTP `200` JSON with a `machines` array of `20` objects and a `generated_at` timestamp. | Pass | HTTP `200`, 20 machine objects returned. |
| 8 | Grid API | Send `GET .../api/machines.php?room_id=abc` (and compare against `?room_id=1`). | `?room_id=1` returns the 20 machines; `?room_id=abc` returns HTTP `422` with a JSON `error`. | Pass | `?room_id=1` → `200` (20 rows); `?room_id=abc` → `422`. |
| 9 | Grid API | Ensure PC `3` has one `open` report in `reports`, then call `GET .../api/machines.php`. | PC `3` in the JSON response has `"open_reports": 1` (integer). | Pass | PC `3` returned `open_reports: 1`. |
| 10 | Grid API | Send `POST http://localhost:8080/labpulse/api/machines.php`. | Returns HTTP `405 Method Not Allowed` with header `Allow: GET`. | Pass | HTTP `405` with `Allow: GET`. |

---

## Submission API

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 11 | Submission API | Send `POST .../api/submit_report.php` with `pc_number=3`, `issue_type=mouse`, `description=Wheel stuck`. | Returns HTTP `201` JSON with `"action": "created"` and `"report_count": 1`. | Pass | HTTP `201`, `action: "created"`, `report_count: 1`. |
| 12 | Submission API | Wait 60+ seconds (or backdate `submission_log.submitted_at` by 61s), then resend the same `POST` for PC `3` / `mouse`. | Returns HTTP `200` JSON with `"action": "incremented"` and `"report_count": 2`. | Pass | HTTP `200`, `action: "incremented"`, `report_count: 2`. |
| 13 | Submission API | Send another `POST` for `pc_number=3` immediately within 60 seconds. | Returns HTTP `429` JSON containing `retry_after` in seconds. | Pass | HTTP `429` with `retry_after`. |
| 14 | Submission API | Call `GET .../api/machines.php` after submitting a fault for a `working` PC. | That PC's `status` is now `"needs_repair"` in the grid API. | Pass | PC `3` updated to `needs_repair`. |
| 15 | Submission API | Send `GET http://localhost:8080/labpulse/api/submit_report.php`. | Returns HTTP `405 Method Not Allowed` with header `Allow: POST`. | Pass | HTTP `405` with `Allow: POST`. |
| 16 | Submission API | Send `POST .../api/submit_report.php` with `pc_number=3` and `issue_type=broken_chair`. | Returns HTTP `422` JSON with an `errors.issue_type` validation message. | Pass | HTTP `422` with `errors.issue_type`. |

---

## Student Interface

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 17 | Student interface | Open `http://localhost:8080/labpulse/` in a browser. | Loads the 4×5 grid of 20 PCs with status colors and visible labels (`OK`, `Fault`, `Maintenance`). | Pass | Verified in headless Chrome: 20 PC tiles rendered. |
| 18 | Student interface | Click `Needs Repair` (or `Working`), note the URL hash, then refresh the page. | Grid updates immediately, URL becomes `#filter=...`, and the active filter persists after reload. | Pass | `#filter=needs_repair` persisted after `Page.reload`. |
| 19 | Student interface | Click a `working` PC tile, choose an issue type, enter a short description, and submit. | Modal closes, success message appears, and the tile updates to `Fault`. | Pass | Modal closed; `"Thanks. New report created."` + PC `1` updated to `Fault`. |
| 20 | Student interface | Reopen the modal for the same PC immediately after submitting. | Submit button is disabled and shows a live countdown blocking repeat submission. | Pass | Submit button disabled (`Wait 60s`) with countdown notice. |
| 21 | Student interface | Open any PC tile modal using keyboard or mouse, then press `Escape`. | Modal closes cleanly and keyboard focus returns to the tile button that opened it. | Pass | `Escape` closed dialog; `activeElement` returned to `BUTTON` PC `1`. |

---

## Attendant Login

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 22 | Attendant login | Open `http://localhost:8080/labpulse/staff/login.php`. | Login page renders username, password, CSRF hidden field, and submit button. | Pass | HTTP `200` with form and CSRF token. |
| 23 | Attendant login | Submit a valid or unknown username with a wrong password. | Redirects back to `login.php` and displays `"Invalid username or password."`. | Pass | Redirected `302` and displayed generic flash error. |
| 24 | Attendant login | Submit wrong passwords 5 times in a row in the same browser session. | After the 5th failure, login locks for 5 minutes and shows `"Too many failed login attempts. Please try again later."`. | Pass | 5th failure triggered lockout banner. |
| 25 | Attendant login | Sign in with valid attendant credentials (using a fresh/unlocked session). | Redirects (`302`) to `staff/dashboard.php` and rotates `PHPSESSID`. | Pass | Redirected `302` to `dashboard.php`. |
| 26 | Attendant login | Inspect the logout control on the dashboard and test `GET .../staff/logout.php`. | Logout uses `<form method="post" action="logout.php">` with a CSRF token; `GET` returns HTTP `405`. | Pass | Dashboard uses POST logout form; `GET logout.php` returned `405`. |

---

## Dashboard

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 27 | Dashboard | Open `http://localhost:8080/labpulse/staff/dashboard.php` in a logged-out browser/incognito window. | Redirects (`302`) to `staff/login.php`. | Pass | Redirected `302` to `/labpulse/staff/login.php`. |
| 28 | Dashboard | Compare the 3 summary cards on `staff/dashboard.php` against `reports` and `machines` in phpMyAdmin. | Open reports, needs-repair machines, and under-maintenance machines match database counts. | Pass | Summary cards matched seeded DB (`3`, `3`, `1`). |
| 29 | Dashboard | Click `Open`, `Resolved`, and `All` filter tabs on `staff/dashboard.php`. | Table rows update to match the selected status and active tab shows `aria-current="page"`. | Pass | Verified `open`, `resolved`, and `all` filter tabs. |
| 30 | Dashboard | Ensure open reports exist with different `report_count` and `created_at` values and view `Open`. | Rows sort by `report_count` descending first, then oldest `created_at` first. | Pass | Ordered PC `3` (`3`, `09:00`) → PC `2` (`3`, `10:00`) → PC `1` (`1`, `08:00`). |

---

## Resolve and Status

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 31 | Resolve and status | Click `Mark resolved` on the only open report for a `needs_repair` PC. | Report becomes `resolved` with `resolved_at` set, flash displays, and PC returns to `Working`. | Pass | Flash confirmed and PC `1` restored to `working`. |
| 32 | Resolve and status | Submit `staff/resolve.php` twice for the same `report_id` (double-click or replay POST). | Second request makes no DB changes and flashes `"That report was already resolved."`. | Pass | Second POST returned `302` with harmless already-resolved flash. |
| 33 | Resolve and status | Set a PC to `Under maintenance` via the Workstations table, then resolve an open report for that PC. | Report resolves, flash omits PC working message, and PC remains `Under maintenance`. | Pass | PC `2` stayed `under_maintenance`. |
| 34 | Resolve and status | Send `POST .../staff/resolve.php` while logged out. | Blocked and redirected (`302`) to `staff/login.php`. | Pass | Redirected `302` to `/labpulse/staff/login.php`. |
| 35 | Resolve and status | While logged in, submit `POST .../staff/resolve.php` with an empty or tampered `csrf_token`. | Returns HTTP `403 Forbidden` plain-text error. | Pass | Returned HTTP `403`. |

---

## Security

| # | Area | Test steps | Expected result | Result | Notes |
|---|------|------------|-----------------|--------|-------|
| 36 | Security | Submit `' OR 1=1--` or `1 OR 1=1` in `pc_number` (`submit_report.php`) or `status` (`dashboard.php` / `update_machine.php`). | Rejected with HTTP `422` or safely ignored/defaulted (`open`); no SQL error or extra data leaked. | Pass | `pc_number` rejected (`422`); `status` fell back safely to `open`. |
| 37 | Security | Submit `<script>alert('xss')</script>` in report `description`, then open `staff/dashboard.php`. | Displays literally as text (`<script>alert('xss')</script>`) and no alert dialog executes. | Pass | Rendered escaped `&lt;script&gt;alert(&#039;xss&#039;)&lt;/script&gt;`. |
| 38 | Security | Visit `staff/dashboard.php`, `staff/resolve.php`, and `staff/update_machine.php` while logged out. | All three redirect (`302`) to `staff/login.php` without running action logic. | Pass | All three redirected `302` to `/labpulse/staff/login.php`. |
| 39 | Security | Trigger an invalid API request or temporarily point `config/config.local.php` to a bad DB name. | User sees a generic error message (`"Server error. Please try again later."` / `"Could not load reports..."`) with no SQL or file paths. | Pass | Generic errors returned; no DB name, SQL, or paths leaked. |

---

## Summary

| Metric | Count |
|--------|-------|
| Total tests | 39 |
| Passed | 39 |
| Failed | 0 |
| Not tested | 0 |
