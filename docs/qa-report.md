# QA report

**Owner: M5 (Security, QA & Evidence).** First run 30 Nov 2026; re-run in full on 5 Dec 2026 against `main` after the link checker, Safe Browsing, report form, moderation queue and feedback were merged. This replaces the Word report that was in `Security/`.

All results below are from a local copy (PHP 8 built-in server, MariaDB) unless marked **live**. Every command can be repeated from the repo root.

## 1. Summary, 5 Dec 2026

| Suite | Command | Result |
|---|---|---|
| Engine | `php tests/engine_tests.php` | 94 passed, 0 failed |
| URL extractor | `php tests/url_extractor_tests.php` | 54 passed, 0 failed |
| Lookalike domains | `php tests/lookalike_tests.php` | 40 passed, 0 failed |
| Redirect resolver (SSRF) | `php tests/redirect_resolver_tests.php` | 29 passed, 0 failed |
| Link following + Safe Browsing | `php tests/link_follow_tests.php` | 27 passed, 0 failed |
| Link rules | `php tests/link_rules_tests.php` | 25 passed, 0 failed |
| Result-page wording, wall masking | `php tests/ui_tests.php` | 32 passed, 0 failed |
| Reputation cache | `php tests/reputation_tests.php` | 12 passed, 0 failed |
| Crowd signal | `php tests/crowd_signal_tests.php` | 9 passed, 0 failed |
| Re-scoring | `php tests/rescore_tests.php` | 7 passed, 0 failed |
| File paths | `php tests/require_paths_test.php` | 50 passed, 0 failed |
| Auth smoke test, with moderator | `MOD_EMAIL=… MOD_PASSWORD=… bash tests/auth_smoke.sh http://localhost:8000` | 31 passed, 0 failed |
| Content Security Policy | every page loaded in Chromium (Playwright) | 0 violations, scripts still run |
| Corpus, test split | `php tests/corpus_harness.php --split=test` | precision 83.3%, recall 50.0%, accuracy 70.0% |

On 30 Nov the corpus had not been merged and no moderator account was set up, so those two were not run then. Both are run now.

## 2. Corpus accuracy

The corpus (`database/corpus.csv`, owned by M2) has 60 Ghana-reported or reconstructed messages: 30 scams and 30 legitimate. Each row is marked `tune` (40 rows) or `test` (20 rows). Rules were only ever adjusted while looking at the `tune` rows, so the `test` rows are the honest measure of how SafeCedi does on messages it has not seen.

"Flagged" means the band is Suspicious or Dangerous.

| Rows | Messages | Precision | Recall | Accuracy |
|---|---|---|---|---|
| **Test split (headline number)** | 20 (10 scam, 10 legit) | **83.3%** | **50.0%** | **70.0%** |
| Tune split | 40 (20 scam, 20 legit) | 100.0% | 100.0% | 100.0% |
| All rows | 60 (30 scam, 30 legit) | 96.2% | 83.3% | 90.0% |

The gap between tune and test is the point of having a test split: 100% on tuning rows only shows the rules fit the examples they were written for.

### What the test split gets wrong

| Line | Kind | Message (start) | Result | Why |
|---|---|---|---|---|
| 3 | Missed scam | "Dear customer, your MTN line has been flagged for deactivation… reply with your Ghana Card number and MoMo PIN." | Looks Safe 0 | "flagged for deactivation" and "reply with … PIN" are phrasings no rule covers |
| 6 | Missed scam | "Telecel Cash: KYC re-verification required. Send your full name, Ghana Card number…" | Looks Safe 0 | No rule for "KYC" or a request for ID details |
| 23 | Missed scam | Job offer asking for a GHS 150 fee | Looks Safe 0 | No rule for job or advance-fee scams |
| 28 | Missed scam | "Invest GHS 500 today and receive GHS 1,500 in 7 days, guaranteed." | Looks Safe 0 | No rule for investment-return promises |
| 31 | Missed scam | "…just approve the prompt on your phone…" | Looks Safe 0 | No rule for approval-prompt (push payment) fraud |
| 48 | False positive | Telecel's own warning about the mistaken-transfer scam, mentioning `*110#` | Suspicious 35 | The warning describes the scam in the scam's own words and includes a dial code |

These are left unfixed on purpose: changing rules to pass the test rows would make the test number meaningless. They are the first things to add rule coverage for after submission, measured on new test rows.

## 3. Moderator and reporter flows

Covered by the smoke test with a moderator account (`MOD_EMAIL`, `MOD_PASSWORD` set):

- A reporter is refused `moderate.php` (403) and the attempt is logged.
- A moderator sees the **Moderate** link and the queue.
- Checked by hand on 5 Dec with two moderator sessions: the first approves a report and it leaves the queue; the second, acting on the same report from a stale page, gets "That report had already been ruled on, so nothing changed." and the first decision stands.

## 4. Live site

Checked on <https://safecedi.southafricanorth.cloudapp.azure.com> on 5 Dec 2026:

- A real `tinyurl.com` link was followed hop by hop and `LINK_REDIRECT_CROSS_DOMAIN` fired. **(live)**
- "Was this result right?" answers show up in the Rule health "Marked wrong" column. **(live)**

Still to confirm on the live site: a Google Safe Browsing match on a known test URL. The key is set only in the server's `.env`, which this report does not record.

## 5. Evidence

The commands above print their own pass and fail counts. To regenerate the corpus table:

```bash
php tests/corpus_harness.php --split=test
php tests/corpus_harness.php --split=tune --quiet
php tests/corpus_harness.php --quiet
```
