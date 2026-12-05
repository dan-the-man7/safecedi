SafeCedi

SafeCedi helps users identify potentially fraudulent SMS messages and WhatsApp forwards. Users can submit suspicious messages for analysis, receive a risk verdict, view the evidence behind the verdict, and report suspicious messages.

CS341 Web Technologies Final Group Project
Built using PHP, MySQL, and jQuery. No framework.

⸻

Features

* Scam message analysis and risk scoring
* Evidence-based verdicts
* User-submitted scam reports
* User registration and authentication
* Reporter and moderator roles
* Protected moderation functionality
* CSRF protection
* Input validation and output escaping
* Brute-force login protection
* URL safety checks and SSRF protection

⸻

Requirements

* PHP 8.1+
* PHP extensions: pdo_mysql, curl, mbstring, openssl
* MySQL or MariaDB

⸻

Run Locally

1. Configuration

Copy the example configuration file:

cp .env.example .env

Edit .env and configure your database credentials.

2. Database Setup

Create the database:

mysql -u root -p -e "CREATE DATABASE safecedi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

Import the database schema:

mysql -u root -p safecedi < database/schema.sql
mysql -u root -p safecedi < database/seed.sql               # starter rules and allowlist
mysql -u root -p safecedi < database/engine_rules_sync.sql  # every engine rule, at the engine's weights

3. Health Check

Run:

php ops/healthcheck.php

4. Start the Server

php -S localhost:8000 -t public

Open:

http://localhost:8000

⸻

Creating a Moderator Account

To create a moderator account:

php bin/create-user.php --email=you@example.com --name="Your Name" --role=moderator

⸻

Testing

Engine Tests

Run:

php tests/engine_tests.php

Latest recorded result:

* 71 passed
* 0 failed

Authentication Smoke Tests

Start the PHP server, then run:

bash tests/auth_smoke.sh http://localhost:8000

Latest recorded result:

* 28 passed
* 0 failed

The authentication tests cover registration, login, logout, session security, CSRF protection, input validation, access control, generic authentication errors, and brute-force lockout.

Corpus Evaluation

The corpus evaluation harness is:

php tests/corpus_harness.php

The corpus evaluation was not completed because the required corpus.csv dataset was not available in the repository during testing.

Therefore, corpus-based precision, recall, and classification accuracy have not been reported.

Syntax Check

php -l tests/corpus_report.php

Result: No syntax errors detected.

⸻

Security and QA

Security and QA testing included:

* Input validation
* Output escaping
* CSRF protection
* Secure session handling
* Authentication and authorization checks
* Brute-force login protection
* Prepared SQL statements
* URL safety and SSRF protection
* Security headers

See the Security/ directory for the Security Audit Report and QA Testing Report.

⸻

Known Limitations

* Corpus-based accuracy, precision, and recall have not been measured because the corpus dataset was unavailable during testing.
* Moderator-specific smoke tests were skipped because moderator test credentials were not configured for the test run.
* Testing was performed locally and does not constitute a full penetration test.

⸻

Project Structure

public/        Web-accessible files and pages
includes/      Bootstrap, configuration, database, security,
               session, authentication and helper functions
templates/     Shared page header and footer
database/      Database schema
engine/        Scam detection rules and analysis engine
bin/           Command-line utilities
ops/            Operational tools and health checks
tests/          Engine tests, authentication smoke tests
                and corpus harness
docs/           Deployment guide, authentication documentation,
                integration contract and team documentation
Security/        Security audit and QA testing reports
storage/logs/    Application logs (git-ignored)

⸻

Documentation

* Contributing Guide
* Deployment Guide
* Authentication Documentation
* Integration Contract
* Team Documentation

⸻

Technology Stack

* PHP
* MySQL / MariaDB
* jQuery
* HTML
* CSS
