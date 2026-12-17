# LabPulse

LabPulse is a small semester web project: a fault-tracking web application for university computer labs built with PHP 8 (PDO), MySQL/MariaDB, plain JavaScript, HTML, and CSS without external frameworks. Students can view a live visual grid of lab workstations and submit fault reports anonymously, while lab attendants sign in to a protected dashboard to prioritize, resolve, and manage machine statuses.

---

## Features

- **Student reporting**: Interactive 4×5 CSS Grid map (`index.php`) showing live PC statuses (`OK`, `Fault`, `Maintenance`), status filters synced with the URL hash, and an accessible `<dialog>` report modal.
- **Duplicate handling**: A `STORED` generated column (`reports.open_key`) with a `UNIQUE` index allows at most one open report per PC and issue type, automatically incrementing `report_count` on concurrent or repeat student reports while preserving resolved history.
- **Rate limiting**: Server-side 60-second rate limiting per hashed client IP and PC in `submission_log`, paired with a `sessionStorage` countdown timer in the modal for immediate user feedback.
- **Staff dashboard**: Authenticated portal (`staff/dashboard.php`) displaying summary metrics, `Open`/`Resolved`/`All` filtering, and fault sorting by highest `report_count` then oldest `created_at`.
- **Status sync**: Resolving the last open report for a `needs_repair` PC automatically restores it to `working`, while manual `under_maintenance` overrides stay locked until an attendant changes them.

---

## Requirements

- **XAMPP** (or equivalent AMP stack) with:
  - **PHP 8.x** (`pdo_mysql` and `mbstring` extensions enabled)
  - **MySQL 5.7+** or **MariaDB 10.2+** (required for `STORED` generated columns)
  - **Apache** with `mod_rewrite`/`AllowOverride` support for `.htaccess`
- A modern web browser supporting HTML `<dialog>` (`Chrome`, `Edge`, `Firefox`, or `Safari`).

---

## Setup Steps

1. **Place the project in XAMPP**:
   Copy (or link) the project folder into `htdocs/labpulse` inside your XAMPP directory (for example `C:\xampp\htdocs\labpulse` or `D:\xampp\htdocs\labpulse`).

2. **Start Apache and MySQL**:
   Open the **XAMPP Control Panel** and start both **Apache** and **MySQL**.

3. **Create and import the database**:
   - Open `http://localhost/phpmyadmin` *(add your Apache port if customized, e.g. `:8080`)*.
   - Create a database named `labpulse` with collation `utf8mb4_unicode_ci`.
   - Select `labpulse`, open the **Import** tab, and import `database.sql`.

4. **Configure database credentials**:
   Copy `config/config.example.php` to `config/config.local.php` and update the host, port, database name, username, and password for your environment:
   ```powershell
   Copy-Item ".\config\config.example.php" ".\config\config.local.php"
   ```

5. **Create the first staff account**:
   Generate a bcrypt/Argon2 password hash with PHP's `password_hash()` (never store plain-text passwords):
   ```php
   <?php
   // Run once from CLI: php -r "echo password_hash('ReplaceWithAStrongPassword', PASSWORD_DEFAULT) . PHP_EOL;"
   echo password_hash('ReplaceWithAStrongPassword', PASSWORD_DEFAULT) . PHP_EOL;
   ```
   Then insert the staff account in **phpMyAdmin** (replacing `<paste_generated_hash_here>` with the output above):
   ```sql
   INSERT INTO staff (username, password_hash)
   VALUES ('attendant', '<paste_generated_hash_here>');
   ```

6. **Open the application**:
   - **Student grid**: `http://localhost/labpulse/`
   - **Attendant login**: `http://localhost/labpulse/staff/login.php`

---

## Project Structure

```text
labpulse/
├── .gitignore                  # Excludes config/config.local.php from Git
├── database.sql                # Schema, generated open_key index, seed data, and check queries
├── index.php                   # Public student lab grid page and fault report <dialog>
├── README.md                   # Project overview, setup instructions, and API documentation
├── TESTING.md                  # Manual test checklist across all features and security checks
├── api/
│   ├── machines.php            # GET endpoint returning lab workstations and open report counts
│   └── submit_report.php       # POST endpoint validating, rate-limiting, and saving fault reports
├── assets/
│   ├── css/
│   │   └── style.css           # Responsive styles for student grid, modal, login, and dashboard
│   └── js/
│       └── grid.js             # Vanilla JS grid loader, hash filter, modal, and cooldown timer
├── config/
│   ├── .htaccess               # Denies direct HTTP requests to config files on Apache
│   ├── config.example.php      # Template database configuration array
│   ├── config.local.php        # Local DB credentials (gitignored; created from example)
│   └── db.php                  # Returns shared PDO instance with strict security attributes
├── includes/
│   └── auth.php                # Session cookie setup, auth guard, CSRF helpers, flash, and h()
└── staff/
    ├── dashboard.php           # Protected staff overview, report table, and status controls
    ├── login.php               # Staff login form with CSRF, timing-safe check, and lockout
    ├── logout.php              # POST-only CSRF-protected logout handler
    ├── resolve.php             # POST-only report resolution and machine status sync handler
    └── update_machine.php      # POST-only manual workstation status override handler
```

---

## API Reference

| Endpoint | Method | Parameters | Success response & code | Error responses & codes |
|---|---|---|---|---|
| `api/machines.php` | `GET` | Optional query `room_id` (positive int) | `200`: `{ "machines": [{ "pc_number", "room_id", "room_name", "row_pos", "col_pos", "status", "open_reports" }], "generated_at": "<ISO-8601>" }` | `405` (non-`GET`, sets `Allow: GET`), `422` (invalid `room_id`), `500` (`{"error": "Server error. Please try again later."}`) |
| `api/submit_report.php` | `POST` | Form fields (`$_POST`): `pc_number` (required int > 0), `issue_type` (`keyboard`, `mouse`, `monitor`, `compiler_missing`, `internet`, `other`), `description` (optional, 0–300 chars) | `201` (new report) or `200` (incremented): `{ "report_id", "pc_number", "report_count", "action", "machine_status" }` | `405` (non-`POST`, sets `Allow: POST`), `422` (`{"error", "errors": {...}}`), `429` (`{"error", "retry_after": <seconds>}`), `500` (`{"error": "Server error. Please try again later."}`) |

---

## Security Notes

- **Prepared statements**: `config/db.php` disables `PDO::ATTR_EMULATE_PREPARES` and sets `PDO::ERRMODE_EXCEPTION`; every database query binds parameters rather than interpolating user input.
- **Output escaping**: All PHP-rendered database/session values pass through `h()` (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`), and `assets/js/grid.js` exclusively uses `textContent` (never `innerHTML`).
- **CSRF protection**: Every state-changing staff route (`login.php`, `logout.php`, `resolve.php`, `update_machine.php`) requires `POST` and verifies a 256-bit random token via `hash_equals()`.
- **Password hashing**: Passwords are hashed with `password_hash(..., PASSWORD_DEFAULT)` and checked with `password_verify()`, using a dummy hash fallback so unknown usernames do not leak via timing.
- **Rate limiting**: `api/submit_report.php` hashes `REMOTE_ADDR` with SHA-256 and enforces a 60-second per-PC cooldown in MySQL (`submission_log`), rather than trusting browser storage or sessions.
- **Production requirements**: Ensure `session.cookie_secure` is active over **HTTPS** (`secure` is `false` only on plain HTTP localhost), set `display_errors = Off` and `log_errors = On` in `php.ini`, disable directory listings (`Options -Indexes`), and block direct HTTP access to `database.sql` and `includes/` (or move non-public folders outside the web root).

---

## Known Limitations

- **Shared localhost IP**: On `localhost`, every browser shares `127.0.0.1`, so `submission_log` treats two browsers on the same computer as one client. Test multi-student submissions using two different devices on the LAN or by adjusting `client_key` temporarily during testing.
- **No automated test suite**: Verification currently relies on the manual checklist in `TESTING.md`.
- **Session-scoped login lockout**: The 5-failure login lockout (`login_failures`, `login_locked_until`) is stored per PHP session rather than by IP/username in the database.

---

## Future Improvements

- Multi-room support with a room selector dropdown on the student grid and staff dashboard.
- Email or webhook notifications when high-priority or repeated faults cross a threshold.
- Dedicated report history and maintenance audit log view for resolved faults.
- Automated integration and end-to-end test suite (PHPUnit / Playwright).

---

## Team Members & Credits

- **[Team Member 1]** — Database schema, backend APIs, and staff authentication
- **[Team Member 2]** — Student grid UI, accessibility, and styling
- **[Team Member 3]** — Staff dashboard, QA testing, and documentation
