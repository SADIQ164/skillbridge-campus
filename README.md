# SkillBridge Campus

**SkillBridge Campus** is a free university peer-to-peer skills sharing, open learning, and skill exchange web application built with **PHP 8+**, **MySQLi (prepared statements & transactions)**, **MySQL 8.0.16+ / MariaDB 10.4+**, **Apache**, **HTML5**, **CSS3**, **vanilla JavaScript**, and **PHPMailer**.

Every student can browse active skill offerings and submit **Open Learning** requests without owning any skill listing, or optionally publish skills to teach, participate in **Skill Exchange**, schedule multi-session learning arrangements with mutual reschedule/cancellation approval, submit immediate post-session peer reviews, request optional administrator skill verification, and report misconduct.

---

## 1. System Requirements

- **XAMPP / WAMP / LAMP Stack:**
  - **PHP 8.0+** with extensions: `mysqli` (with `mysqlnd` enabled for `mysqli_stmt::get_result()`), `fileinfo`, `mbstring`, `openssl`
  - **MySQL 8.0.16+** or **MariaDB 10.4+** (required for `CHECK` constraints and `STORED` generated columns)
  - **Apache 2.4+** with `mod_rewrite`, `mod_headers`, and `AllowOverride All` enabled
- **Composer** (for installing `phpmailer/phpmailer` when using `MAIL_MODE="smtp"`)

---

## 2. Project Directory Structure

```text
skillbridge-campus/
├── .env.example                 # Environment template (copy to .env)
├── .htaccess                    # Root Apache protection & rewrite to public/
├── README.md                    # Setup, configuration & verification guide
├── composer.json                # PHP 8 + PHPMailer dependency manifest
├── config/
│   ├── .htaccess                # Denies all direct HTTP access
│   ├── config.php               # .env loader, validation & storage initialization
│   └── database.php             # MySQLi connection, transactions & prepared helpers
├── database/
│   ├── .htaccess                # Denies all direct HTTP access
│   ├── schema.sql               # 10 tables, 15 FKs, UNIQUE & CHECK constraints
│   └── seed.sql                 # Idempotent categories & skills catalog seed
├── includes/
│   ├── .htaccess                # Denies all direct HTTP access
│   ├── auth.php                 # Session-backed user, role & status guards
│   ├── footer.php               # Shared responsive footer & progressive JS
│   ├── header.php               # Role-aware navigation, flash & unread badge
│   ├── lifecycle.php            # Multi-session lifecycle & participant helpers
│   ├── mailer.php               # PHPMailer SMTP & dev-mode preview logger
│   ├── notifications.php        # Unified in-app + non-blocking email alerts
│   ├── security.php             # CSRF, XSS escaping, input/redirect & rate limits
│   ├── session.php              # Hardened cookies, timeout & PRG flash helpers
│   └── upload.php               # Private verification upload & MIME validation
├── public/                      # Web document root
│   ├── .htaccess                # Security headers, -Indexes, script upload block
│   ├── index.php                # Public landing page & active category explorer
│   ├── browse.php               # Search & filter active skill listings
│   ├── skill_details.php        # Listing details, Verified badge & request trigger
│   ├── provider_profile.php     # Public-safe student profile & reviews
│   ├── register.php             # University-domain-restricted student registration
│   ├── login.php                # Rate-limited student login
│   ├── logout.php               # CSRF-protected POST logout
│   ├── css/style.css            # Responsive campus UI stylesheet
│   ├── js/app.js                # Navigation toggle, confirmations & mode toggle
│   ├── admin/
│   │   ├── setup_admin.php      # One-time initial admin bootstrap (locks after 1st admin)
│   │   ├── login.php            # Dedicated administrator login
│   │   ├── dashboard.php        # Platform metrics, queues & admin alerts
│   │   ├── students.php         # Student moderation & authorized admin creation
│   │   ├── categories.php       # Categories & catalog skills management
│   │   ├── listings.php         # Skill listings oversight & suspension
│   │   ├── verifications.php    # Skill verification review & decision queue
│   │   ├── evidence.php         # Admin-only private evidence viewer/downloader
│   │   ├── learning_monitor.php # Requests & sessions oversight monitor
│   │   └── reports.php          # Misconduct report investigation & resolution
│   └── student/
│       ├── dashboard.php        # Student overview, sessions & recent alerts
│       ├── profile.php          # Profile editing & secure password change
│       ├── my_listings.php      # Manage, deactivate & reactivate own listings
│       ├── listing_form.php     # Create/edit/reactivate skill listings
│       ├── request_skill.php    # Request missing skills from administrators
│       ├── request_create.php   # Submit Open Learning or Skill Exchange requests
│       ├── outgoing_requests.php# Track sent requests & cancel Pending ones
│       ├── incoming_requests.php# Accept or reject incoming learner requests
│       ├── sessions.php         # Schedule sessions & confirm overall completion
│       ├── session_details.php  # Start/complete session & mutual change/cancel flow
│       ├── review_create.php    # Immediate post-session peer review (1–5 rating)
│       ├── verification_request.php # Optional evidence upload & status history
│       ├── report_user.php      # Submit & track student misconduct reports
│       └── notifications.php    # In-app alerts center with mark-read controls
└── storage/                     # Private writable runtime files (outside public/)
    ├── .htaccess                # Denies all direct HTTP access
    ├── logs/                    # PHP runtime error logs
    ├── mail_logs/               # Dev-mode HTML email previews & dispatch log
    ├── rate_limits/             # File-locked brute-force rate-limit buckets
    └── verifications/           # Private verification evidence uploads
```

---

## 3. Installation & Setup Guide (XAMPP)

### Step 1: Place Project & Configure Apache
1. Copy `skillbridge-campus/` into your web directory (e.g., `C:\xampp\htdocs\skillbridge-campus` on Windows, `/opt/lampp/htdocs/skillbridge-campus` on Linux, or `/Applications/XAMPP/htdocs/skillbridge-campus` on macOS).
2. In Apache `httpd.conf`, confirm the following are enabled:
   - `LoadModule rewrite_module modules/mod_rewrite.so`
   - `LoadModule headers_module modules/mod_headers.so`
   - `AllowOverride All` on the `htdocs` directory block
3. **Recommended Production-Style Setup:** Configure an Apache VirtualHost with `DocumentRoot` pointing directly to `.../skillbridge-campus/public`, and set `APP_URL="http://skillbridge.local"` (or your domain) in `.env`.
4. **Standard XAMPP Subfolder Setup:** Keep the default `htdocs/skillbridge-campus/` layout and leave `APP_URL="http://localhost/skillbridge-campus/public"`. Root `.htaccess` blocks internal directories and rewrites requests cleanly into `public/`.

### Step 2: Install Composer Dependencies (PHPMailer)
From inside `skillbridge-campus/`, run:
```bash
composer install
```
*(In `MAIL_MODE="dev"`, email previews are written locally to `storage/mail_logs/` without requiring SMTP connectivity, though installing `vendor/` is recommended before switching to `MAIL_MODE="smtp"`.)*

### Step 3: Import the MySQL Database Schema & Seed Data
Start **Apache** and **MySQL** in the XAMPP Control Panel, then import the SQL scripts in order via **phpMyAdmin** (`http://localhost/phpmyadmin`) or the MySQL CLI:
```bash
mysql -u root -p < database/schema.sql
mysql -u root -p < database/seed.sql
```
- `database/schema.sql` creates the `skillbridge_campus` database and all **10 tables**, **15 foreign keys**, **7 `UNIQUE` constraints**, and **18 `CHECK` constraints** safely without destructive `DROP TABLE` statements.
- `database/seed.sql` idempotently seeds initial `skill_categories` and `skills` without creating any administrator accounts or hardcoded passwords.

### Step 4: Configure `.env`
Copy `.env.example` to `.env`:
```bash
cp .env.example .env
```
Update the required settings in `.env`:
- **`ALLOWED_EMAIL_DOMAIN`**: Set your permitted university domain(s), e.g., `ALLOWED_EMAIL_DOMAIN="university.edu,student.university.edu"`. Student registration stays disabled while this value is empty.
- **`ADMIN_BOOTSTRAP_KEY`**: Replace the placeholder with a strong random secret of **at least 24 characters** (e.g., output of `php -r "echo bin2hex(random_bytes(24));"`).
- **`DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS`**: Match your MySQL credentials.
- **`MAIL_MODE`**: Keep `"dev"` for local HTML preview logs in `storage/mail_logs/`, or set `"smtp"` along with `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USER`, `SMTP_PASS`, and `SMTP_FROM_EMAIL`.
- **`VERIFICATION_STORAGE_PATH`** *(optional)*: Leave unset to store private evidence in `storage/verifications/` (outside `public/`), or provide an absolute directory completely outside `htdocs`.

Ensure `storage/logs`, `storage/mail_logs`, `storage/rate_limits`, and `storage/verifications` are writable by Apache/PHP.

### Step 5: Bootstrap the Initial Administrator
1. Open `http://localhost/skillbridge-campus/public/admin/setup_admin.php`.
2. Enter your `.env` `ADMIN_BOOTSTRAP_KEY`, full name, administrator email, and password.
3. Once submitted, the initial Administrator is created and `admin/setup_admin.php` **permanently locks itself (HTTP 403)** for all future visits.
4. Sign in at `http://localhost/skillbridge-campus/public/admin/login.php`. Additional administrators can only be created from the authenticated **Students & Administrators** console (`admin/students.php`).

---

## 4. Email Testing Guide

- **Development Mode (`MAIL_MODE="dev"`, default):** Every lifecycle notification (new request, accept/reject/cancel, session schedule/start/complete/reschedule/cancel, peer review, verification decision, report alert) creates an in-app `notifications` row **and** writes a full HTML email preview to `storage/mail_logs/mail_*.html` plus an entry in `storage/mail_logs/mail_dispatch.log`.
- **SMTP Mode (`MAIL_MODE="smtp"`):** Configure an SMTP test server (such as Mailpit or Mailtrap) or your university SMTP relay in `.env`. Any SMTP error is logged to `storage/logs/php_errors.log` without rolling back database changes or in-app notifications.

---

## 5. End-to-End Verification Checklist (XAMPP Walkthrough)

1. **Private File Protection:** Attempt direct browser access to `/.env`, `/config/config.php`, `/database/schema.sql`, `/includes/auth.php`, and `/storage/verifications/`. All must return **403 Forbidden** (or 404).
2. **Initial Admin Bootstrap Lock:** Create the first admin via `admin/setup_admin.php`, reload the URL, and confirm HTTP **403** ("Setup Locked").
3. **Domain-Restricted Student Registration & Role Lock:** Attempt registering with a non-university domain (blocked), then register two active students with `ALLOWED_EMAIL_DOMAIN` emails. Confirm students cannot log into `admin/login.php` and admins cannot log into `login.php`.
4. **Open Learning Without Skill Listings:** Log in as Student A (0 skill listings), browse `browse.php`, open a listing from Student B, and submit an **Open Learning** request (`offered_listing_id = NULL`). Confirm success.
5. **Duplicate Active Request Lock & Terminal Re-Request:** Attempt a second request from Student A to the same listing while `Pending` (blocked via `active_lock_key`). Reject or cancel the request, then submit a new request (allowed).
6. **Skill Exchange Ownership Validation:** Attempt Skill Exchange using one of Student B's listings (`Accept` -> `Sessions`).
7. **Listing Uniqueness & Reactivation:** Create a listing, deactivate it in `student/my_listings.php`, and either click **Reactivate** or select the same skill in `student/listing_form.php` to verify in-place reactivation without duplicate-key errors.
8. **Multi-Session Lifecycle & Mutual Change Approval:**
   - Schedule Session 1 -> **Start Session** (parent request becomes `In Progress`) -> **Mark Session Completed** (parent request stays `In Progress`).
   - Submit an immediate peer review on Session 1 via `student/review_create.php` while parent request is still `In Progress`.
   - Schedule Session 2 -> Propose a **Reschedule** or **Cancel** -> Confirm the proposer cannot approve their own proposal and the original schedule remains until the partner approves.
   - Finish all sessions, then verify **only the skill provider** sees and can submit **"Mark Learning Request Completed"** (`learning_requests.status = 'Completed'`).
9. **Optional Skill Verification & Private Evidence:** Upload a PDF/JPG/PNG via `student/verification_request.php`, confirm unverified listings remained usable beforehand, attempt duplicate `Pending` upload (blocked), open `admin/evidence.php?verification_id=...` as Student (redirected/denied) vs Admin (loads file), and test Reject -> Resubmit -> Approve (`Verified` badge appears only when latest record is `Approved`).
10. **Misconduct Reports & Account Suspension:** Report a peer in `student/report_user.php` (confirm self-report blocked), update status and `admin_notes` in `admin/reports.php`, and verify suspending a student in `admin/students.php` immediately prevents login and invalidates their active session.
11. Practicing my first cloning on README
12. reviewing the database tables




