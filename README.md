# ScholarLocal

**ScholarLocal: A Web-Based Research Repository with TF-IDF and Cosine Similarity for PUP Institute of Technology Students**

This package is a clean, standalone **HTML, CSS, JavaScript, PHP, and MySQL/TiDB/SQLite** implementation of ScholarLocal aligned with **ISO/IEC 25010:2023** (SQuaRE Product Quality Model) and **Republic Act No. 10173** (Data Privacy Act of 2012).

## Directory Structure

```text
scholarlocal/
├── index.php                  # Home page (hero search, filters, archive stats)
├── browse.php                 # TF-IDF & Cosine Similarity search + sidebar filters
├── study.php                  # Study details, watermarked PDF.js viewer, download requests
├── account.php                # Student/Faculty profile & download request tracker
├── about.php                  # About PUP ITECH ScholarLocal & ISO/IEC 25010:2023 alignment
├── login.php                  # Student/Faculty login & registration (PUP email + OTP + RA 10173)
├── verify.php                 # 6-digit PUP email OTP verification page
├── logout.php                 # Strict CSRF-protected session logout
├── 404.php                    # Branded 404 Not Found page
├── admin/
│   ├── index.php              # Admin & Super Admin dashboard (requests, studies, users, settings, audit logs)
│   └── login.php              # Repository staff portal login
├── api/
│   ├── health.php             # ISO/IEC 25010:2023 JSON health probe (DB, storage, SMTP readiness)
│   ├── search.php             # JSON TF-IDF search endpoint (with metadata & filters)
│   ├── download-request.php   # Submit & review PDF download requests (with review notes)
│   ├── download-pdf.php       # RBAC-protected PDF download streamer
│   ├── view-pdf.php           # RBAC-protected inline PDF streamer for PDF.js viewer
│   ├── study-save.php         # Admin study create/edit + validated PDF text/OCR extraction
│   ├── study-action.php       # Admin study status update, deletion & global IDF rebuild
│   └── extract-pdf.php        # Admin AJAX PDF/OCR metadata extractor
├── includes/
│   ├── security.php           # ISO/IEC 25010:2023 HTTP security headers & fail-safe exception guard
│   ├── auth.php               # Session, CSRF, RBAC, redirect guard, and audit log helpers
│   ├── db.php                 # PDO connector (MySQL/TiDB TLS + SQLite) with idempotent auto-migrations
│   ├── mailer.php             # Env-based PHPMailer SMTP helper (Render/Docker + optional local config)
│   ├── verification.php       # 6-digit OTP generation, TTL, cooldown, and attempt limiting
│   ├── rate_limit.php         # Sliding-window per-session/IP rate limiter
│   ├── settings.php           # System settings reader/writer helper
│   ├── tfidf.php              # TF-IDF + Cosine Similarity engine (unigrams + bigrams)
│   ├── pdf_parser.php         # PDF digital + Tesseract OCR text & metadata extraction helper
│   ├── header.php             # Shared accessible header (skip-link, meta tags, aria-current)
│   └── footer.php             # Shared footer
├── config/
│   ├── config.php             # App & database configuration (dynamic BASE_URL)
│   └── mail.example.php       # Local SMTP override template (copy to mail.local.php if not using env vars)
├── database/
│   ├── schema.mysql.sql       # MySQL / MariaDB / TiDB schema + idempotent seed data
│   └── schema.sqlite.sql      # SQLite schema + indexes + triggers + seed data (zero-config default)
├── assets/
│   ├── css/style.css          # Responsive PUP ITECH stylesheet (WCAG 2.2 focus/skip/motion support)
│   ├── js/app.js              # PDF.js viewer controls, OCR auto-fill, filter auto-submit
│   └── images/                # Optimized logos & campus hero WebP/JPG
└── uploads/
    └── studies/               # Protected PDF storage (blocked from direct HTTP access)
```

## Quick Setup & Render Deployment

### Render + TiDB Cloud Environment Variables
Set these environment variables in your Render Web Service:

- **Database (TiDB Cloud Starter MySQL)**:
  - `SCHOLARLOCAL_DB_DRIVER=mysql`
  - `SCHOLARLOCAL_DB_HOST=<your-tidb-host>.tidbcloud.com`
  - `SCHOLARLOCAL_DB_PORT=4000`
  - `SCHOLARLOCAL_DB_NAME=scholarlocal_db`
  - `SCHOLARLOCAL_DB_USER=<your-tidb-user>`
  - `SCHOLARLOCAL_DB_PASS=<your-tidb-password>`
  - `SCHOLARLOCAL_DB_SSL=true`
- **SMTP Email Verification (PR 3)**:
  - `MAIL_HOST=smtp.gmail.com`
  - `MAIL_PORT=587`
  - `MAIL_ENCRYPTION=tls`
  - `MAIL_USERNAME=<your-smtp-email>`
  - `MAIL_PASSWORD=<your-16-char-app-password>`
  - `MAIL_FROM_ADDRESS=<your-sender-email>`
  - `MAIL_FROM_NAME=ScholarLocal`

> **Zero-downtime schema migration**: On first request after deployment, `includes/db.php` automatically adds any missing PR 3 verification columns (`email_verified`, `verify_code_hash`, `verify_expires_at`, `verify_sent_at`, `verify_attempts`) to your existing TiDB/MySQL or SQLite database and preserves active status for existing accounts.
>
> **Health check**: Configure Render's Health Check Path to `/api/health.php`.

## Seed Test Accounts
- **Super Admin** (`/admin/login.php`): `director@pup.edu.ph` / `Admin@2026!`
- **Content Admin** (`/admin/login.php`): `repo.admin@pup.edu.ph` / `Admin@2026!`
- **Faculty** (`/login.php`): `prof.payra@pup.edu.ph` / `Faculty@2026!`
- **Student** (`/login.php`): `juan.delacruz@iskolarngbayan.pup.edu.ph` / `Student@2026!`