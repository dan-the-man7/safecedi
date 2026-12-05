# SafeCedi

Paste a suspicious SMS or WhatsApp forward and get a risk verdict, with every piece of evidence shown, backed by a crowd-reported scam database.

**Live site:** <https://safecedi.southafricanorth.cloudapp.azure.com>

CS341 Web Technologies final group project. Plain HTML, CSS, jQuery, PHP and MySQL. No framework.

## What it does

- **Explained evidence.** Every verdict comes with the exact words and links that raised it, highlighted in the message, each with a plain-English reason and the points it added.
- **Guarded redirect chain.** Links are followed hop by hop on the server, so a `bit.ly` link is judged by where it really lands. Every hop is checked against private and internal addresses first (SSRF protection), and the final site is checked against Google Safe Browsing.
- **Rule health.** A public dashboard shows how often each rule fires and how often people said its result was wrong, so the system grades itself.
- **Crowd reports.** Signed-in users can report a scam number or website; moderators approve or reject reports from a queue.
- **Scam wall.** Recent Suspicious and Dangerous messages, with phone numbers and emails masked.

Four bands: **Looks Safe** (0–14), **Unclear** (15–29), **Suspicious** (30–59), **Dangerous** (60–100).

## Run it locally

You need PHP 8.1+ (with `pdo_mysql`, `curl`, `mbstring`, `openssl`) and MySQL or MariaDB.

```bash
# 1. Configuration
cp .env.example .env            # then fill in DB_*, and IP_HASH_SECRET (command is in the file)

# 2. Database
mysql -u root -p -e "CREATE DATABASE safecedi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p safecedi < database/schema.sql
mysql -u root -p safecedi < database/seed.sql               # starter rules and allowlist
mysql -u root -p safecedi < database/engine_rules_sync.sql  # every engine rule, at the engine's weights

# 3. Optional: fill the scam wall and charts from the corpus
php database/demo-seed.php

# 4. Check the setup
php ops/healthcheck.php

# 5. Serve
php -S localhost:8000 -t public
```

Open <http://localhost:8000>. Checking a message needs no account.

`SAFE_BROWSING_API_KEY` is optional. Without it, links are still followed and scored, and the page says Safe Browsing could not be checked. See the [deploy guide](docs/deploy-guide.md) for the key and for the live server.

## Test accounts

Anyone can check a message without an account. Signing up from the site creates a **reporter** (can file reports and answer "Was this result right?"). Moderators can only be created on the server:

```bash
php bin/create-user.php --email=reporter@safecedi.test --name="Test Reporter" --role=reporter
php bin/create-user.php --email=moderator@safecedi.test --name="Test Moderator" --role=moderator
```

The script asks for the password without echoing it. The passwords for the live site's test accounts are in [test-accounts.txt](test-accounts.txt). They exist only for marking and will be removed afterwards.

| Role | Email | Can |
|---|---|---|
| Visitor | (none) | Check messages, see the scam wall and rule health |
| Reporter | `reporter@safecedi.test` | All of the above, plus report a number or site, answer "Was this result right?", see their reports on the account page |
| Moderator | `moderator@safecedi.test` | All of the above, plus the moderation queue (`/moderate.php`) |

## Accuracy

Measured with `php tests/corpus_harness.php --split=test` on `database/corpus.csv`: 60 Ghana-reported or reconstructed messages, 30 scams and 30 legitimate. Rules were tuned only on the 40 `tune` rows. The 20 `test` rows were held back, so they are the honest number. A message counts as flagged when its band is Suspicious or Dangerous.

| Rows | Messages | Precision | Recall | Accuracy |
|---|---|---|---|---|
| **Test split (held out)** | 20 | **83.3%** | **50.0%** | **70.0%** |
| Tune split | 40 | 100.0% | 100.0% | 100.0% |
| All rows | 60 | 96.2% | 83.3% | 90.0% |

On unseen messages SafeCedi catches half the scams, and when it flags something it is usually right. The five missed test scams use tricks no rule covers yet (KYC re-verification, job fees, investment returns, approval prompts, an unusual PIN request), and the one false positive is a network's own warning that describes the scam in the scam's words. The details are in the [QA report](docs/qa-report.md). These were not tuned away, so the test number stays honest.

## Tests

```bash
php tests/engine_tests.php            # rules, scoring, SSRF guard (94 checks)
php tests/url_extractor_tests.php     # finding links in messy text (54)
php tests/lookalike_tests.php         # fake MTN / Telecel / bank domains (40)
php tests/redirect_resolver_tests.php # redirect chain and SSRF, offline (29)
php tests/link_follow_tests.php       # following links + Safe Browsing, offline (27)
php tests/link_rules_tests.php        # link rules (25)
php tests/ui_tests.php                # result-page sentences, wall masking (32)
php tests/corpus_harness.php --split=test

# Against a running server (31 checks with a moderator account):
MOD_EMAIL=moderator@safecedi.test MOD_PASSWORD='…' bash tests/auth_smoke.sh http://localhost:8000
```

All pass on `main` as of 5 Dec 2026. The [test plan](docs/test-plan.md) has the 21 manual scenarios with their results.

## Security

- CSRF token on every form; every POST checks it before doing anything
- Prepared statements for every query; no user text is ever joined into SQL
- Every printed value escaped with `e()`; Content Security Policy blocks inline scripts
- Passwords hashed with `password_hash`; login lockout after 5 failures; session ID regenerated on login; role re-read from the database on every request
- Links followed by hand: every hop checked against private, loopback, link-local and metadata addresses, the checked IP pinned for the request, at most 5 hops, 5 seconds and 256 KB each, at most 3 links and 8 seconds per check
- Visitor IP addresses stored only as a keyed hash; phone numbers and emails hidden on the public scam wall; secrets only in the server's `.env`

See the [threat model](docs/threat-model.md), [security audit](docs/security-audit.md) and [validation table](docs/validation-table.md).

## Known limitations

- **Recall on unseen messages is 50%.** Rules match known wording; new phrasings get through until a rule is added for them.
- **Warnings about scams can be flagged as scams**, because they use the same words (corpus line 48).
- **No per-IP rate limit on message checks.** Login is rate-limited; checks are only bounded by the 3-link, 8-second cap per check.
- **Login lockout is per account**, so someone could lock a real user out for 15 minutes on purpose.
- **Safe Browsing depends on Google.** Without a key, or if Google is slow, the verdict still comes back but says the lookup could not be done. Answers are cached for an hour.
- **Approved crowd reports do not change scores yet.** The crowd-signal code exists (`engine/crowd_signal.php`) but is not connected to the check page.
- English only. Twi, Ga or Ewe messages are not understood.

## Database schema

The full diagram is in [docs/erd.md](docs/erd.md) (GitHub draws it). In short:

```mermaid
erDiagram
    users ||--o{ submissions : submits
    users ||--o{ reports : files
    users ||--o{ feedback : gives
    submissions ||--o{ verdicts : "scored into"
    verdicts ||--o{ verdict_signals : "evidenced by"
    rules ||--o{ verdict_signals : "fires as"
    submissions ||--o{ extracted_urls : contains
    extracted_urls ||--o{ url_resolutions : "redirects through"
    verdicts ||--o{ feedback : "challenged by"
    reports ||--o{ report_votes : "corroborated by"
```

## Layout

```
public/        the only folder served to the web (document root)
includes/      bootstrap, config, errors, db, security, session, auth, queries, UI helpers
templates/     shared header, footer and gauge
engine/        rule engine, URL extractor, lookalike check, SSRF guard, redirect resolver, Safe Browsing
database/      schema, seed, rule sync, corpus, demo seed
bin/ ops/      command-line tools: create-user, healthcheck
tests/         test scripts and the corpus harness
docs/          threat model, security audit, QA report, test plan, deploy guide, ERD
storage/logs/  application log (git-ignored)
```

## Docs

- [Working in this repo](CONTRIBUTING.md): branch names, PR rules, commit rules
- [Deploy guide](docs/deploy-guide.md): hosting, HTTPS, MySQL, secrets, Safe Browsing key
- [How auth works](docs/auth.md): registration, login, sessions and roles
- [Threat model](docs/threat-model.md), [security audit](docs/security-audit.md), [QA report](docs/qa-report.md), [test plan](docs/test-plan.md)
- [Integration contract](docs/integration-contract.md): which slice provides which function
- [Team](docs/TEAM.md)
