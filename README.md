# ScholarLocal

**ScholarLocal: A Web-Based Research Repository with Full-Document TF-IDF and Cosine Similarity for PUP Institute of Technology Students**

This package is a standalone **HTML, CSS, JavaScript, PHP, Python, and MySQL/TiDB/SQLite** implementation of ScholarLocal aligned with **ISO/IEC 25010:2023** (SQuaRE Product Quality Model) and **Republic Act No. 10173** (Data Privacy Act of 2012).

## Key Features (v1.2.0)

- **Full-Document PDF Search & TF-IDF Ranking**: Extracts text across all pages of uploaded digital PDFs (and OCR for scanned PDFs), indexes the entire document, and surfaces matches with highlighted context snippets even when a name or term appears only inside the PDF body.
- **Role-Based Access Control (RBAC)**: Student, Faculty, **Librarian**, and Super Admin roles.
- **Enhanced Registration & OTP Security**: Separate First, Middle (optional), and Last Name fields; Student/Faculty toggle at signup; 6-digit OTP email verification; 6-digit OTP **Forgot Password** recovery.
- **Account Settings for All Roles**: Add/update/remove a verified **Secondary Recovery Email** (for OTP codes and password recovery only — never sign-in) and OTP-verified **Change Password** form.
- **Super Admin User Governance & Activity Telemetry**: Create Student, Faculty, Librarian, or fellow Super Admin accounts; inspect any user's **Activity Log** (IP address, location, device info, timestamps) with automated **Unusual Activity Detection**; change user roles with mandatory audit reasons; suspend/activate or permanently delete accounts.
- **Native-App Responsive UI**: Adaptive mobile bottom tab navigation, slide-in Admin navigation drawer, collapsible mobile search filters, and touch-friendly layouts across mobile, tablet, and desktop.

## Directory Structure

```text
scholarlocal/
├── index.php                  # Home page (hero search, filters, archive stats)
├── browse.php                 # Full-document TF-IDF search + excerpts + responsive filters
├── study.php                  # Study details, watermarked PDF.js viewer, download requests
├── account.php                # All-role Account Settings (secondary email, OTP password change) & requests
├── about.php                  # About PUP ITECH ScholarLocal & ISO/IEC 25010:2023 alignment
├── login.php                  # Institutional login & signup (split names, Student/Faculty toggle)
├── forgot-password.php        # 2-step 6-digit OTP password recovery
├── verify.php                 # 6-digit PUP email OTP verification page
├── logout.php                 # Strict CSRF-protected session logout
├── 404.php                    # Branded 404 Not Found page
├── admin/
│   ├── index.php              # Librarian & Super Admin dashboard (requests, studies, users, settings, audit)
│   ├── user-activity.php      # Super Admin User Activity Log, Unusual Activity Detection, Role Editor & Actions
│   └── login.php              # Librarian & Super Admin sign-in portal
├── api/
│   ├── health.php             # ISO/IEC 25010:2023 JSON health probe
│   ├── search.php             # JSON full-document TF-IDF search endpoint
│   ├── download-request.php   # Submit & review PDF download requests
│   ├── download-pdf.php       # RBAC-protected PDF download streamer
│   ├── view-pdf.php           # RBAC-protected inline PDF streamer for PDF.js viewer
│   ├── study-save.php         # Admin study create/edit + full-document PDF/OCR extraction
│   ├── study-action.php       # Admin study status update, deletion & global IDF rebuild
│   └── extract-pdf.php        # Admin AJAX PDF/OCR metadata extractor
├── includes/
│   ├── security.php           # ISO/IEC 25010:2023 HTTP security headers & fail-safe exception guard
│   ├── activity.php           # Device/location telemetry & Unusual Activity Detection engine
│   ├── auth.php               # Session, CSRF, RBAC, role labels, and audit log helpers
│   ├── db.php                 # PDO connector (MySQL/TiDB TLS + SQLite) with automatic migrations
│   ├── mailer.php             # HTTPS Gmail Webhook & PHPMailer SMTP multi-purpose OTP mailer
│   ├── verification.php       # Multi-purpose 6-digit OTP issuance, TTL, cooldown & lockout
│   ├── rate_limit.php         # Sliding-window per-session/IP rate limiter
│   ├── settings.php           # System settings reader/writer helper
│   ├── tfidf.php              # Full-document TF-IDF + Cosine Similarity + phrase/snippet engine
│   ├── pdf_parser.php         # Full-document PDF digital + Tesseract OCR extractor
│   ├── header.php             # Shared accessible header
│   └── footer.php             # Shared footer + mobile native-app bottom navigation
├── algo/
│   ├── pdf_ocr_extract.py     # All-pages Python PDF digital + Tesseract OCR extractor
│   └── TF-IDF.py              # Standalone Python TF-IDF reference implementation
├── config/
│   ├── config.php             # App & database configuration
│   └── mail.example.php       # Local SMTP/webhook override template
├── database/
│   ├── schema.mysql.sql       # MySQL / MariaDB / TiDB schema + seed data
│   └── schema.sqlite.sql      # SQLite schema + indexes + triggers + seed data
├── assets/
│   ├── css/style.css          # Native-app responsive PUP ITECH stylesheet (WCAG 2.2)
│   ├── js/app.js              # Interactive controls, OTP, mobile drawer, PDF.js viewer
│   └── images/                # Logos & campus hero imagery
└── uploads/
    └── studies/               # Protected PDF storage (blocked from direct HTTP access)
```

## Quick Setup & Render Deployment

### Render Environment Variables
- **Database (TiDB Cloud Starter MySQL)**:
  - `SCHOLARLOCAL_DB_DRIVER=mysql`
  - `SCHOLARLOCAL_DB_HOST=<your-tidb-host>.tidbcloud.com`
  - `SCHOLARLOCAL_DB_PORT=4000`
  - `SCHOLARLOCAL_DB_NAME=scholarlocal_db`
  - `SCHOLARLOCAL_DB_USER=<your-tidb-user>`
  - `SCHOLARLOCAL_DB_PASS=<your-tidb-password>`
  - `SCHOLARLOCAL_DB_SSL=true`
- **Email Delivery (Recommended on Render — Gmail HTTPS Webhook)**:
  - `MAIL_WEBHOOK_URL=<your-apps-script-webapp-url>`
  - `MAIL_WEBHOOK_SECRET=<your-shared-secret>`
  - `MAIL_FROM_NAME=ScholarLocal`
- **Optional Full-Document Extraction Limits**:
  - `SCHOLARLOCAL_MAX_TEXT_CHARS=2000000`
  - `SCHOLARLOCAL_OCR_MAX_PAGES=60`

> **Zero-downtime schema migration**: On first request after deployment, `includes/db.php` automatically adds all v1.2.0 columns and tables (`first_name`, `middle_name`, `last_name`, `secondary_email`, `secondary_email_verified`, `pending_secondary_email`, `otp_purpose`, `audit_logs.location/device_info/user_agent`, and `role_change_logs`) to your existing TiDB/MySQL or SQLite database.

## Seed Test Accounts
- **Super Admin** (`/admin/login.php`): `director@pup.edu.ph` / `Admin@2026!`
- **Librarian** (`/admin/login.php`): `repo.admin@pup.edu.ph` / `Admin@2026!`
- **Faculty** (`/login.php`): `prof.payra@pup.edu.ph` / `Faculty@2026!`
- **Student** (`/login.php`): `juan.delacruz@iskolarngbayan.pup.edu.ph` / `Student@2026!`