# Test plan

**Owner: M5 (Security, QA & Evidence).** Phase 01 deliverable, first written 19 Nov 2026. 21 scenarios: 15 functional and security tests and six false-positive candidates (the build plan asks for at least five). Re-run in full on 5 Dec 2026; results are in the Status column below and in [qa-report.md](qa-report.md).

## How tests are run and recorded

Each scenario is meant to be run against the **live HTTPS site**. Results are recorded as:

- **PASS:** behaves as expected
- **FAIL:** doesn't. Log a bug (below)
- **BLOCKED:** the feature it needs doesn't exist yet

Some scenarios are already automated:

| Tool | Command | Covers |
|---|---|---|
| Auth smoke test | `bash tests/auth_smoke.sh https://YOUR-SITE` | TC10, TC12, TC14, plus login, logout, lockout and registration (31 checks) |
| Engine, URL and resolver tests | `php tests/engine_tests.php`, `php tests/url_extractor_tests.php`, `php tests/redirect_resolver_tests.php` | TC08, TC09, TC15 (offline, with fake DNS and HTTP) |
| Corpus harness | `php tests/corpus_harness.php --split=test` | Precision and recall on the 20 held-out corpus rows |

Rule codes in the expected results (`LANG_URGENCY` and so on) are the names the engine and the database use. The result page shows each signal's plain title instead; the codes are listed in `engine/rules.php`.

Status was recorded on **5 Dec 2026** against `main` on a local copy, except where it says **live**. "Automated" means a test script checks it on every run.

## Functional and security scenarios

| ID | Scenario | Test input | Expected result | Status |
|---|---|---|---|---|
| TC01 | A real scam with urgent language | `NCA NOTICE: Your SIM will be blocked within 24hrs due to incomplete registration. Click http://nca-simverify.top/gh to update your details now.` (corpus line 2) | Dangerous; `LANG_URGENCY` and `LANG_SIM_BLOCK` listed with the matched words; `LINK_RISKY_TLD` and `LINK_INSECURE_HTTP` on the link | PASS: Dangerous 63, all four listed |
| TC02 | A legitimate bank notification | `Your account 20XXXXXX17 has been credited with GHS 1,500.00 SALARY NOV. Available balance GHS 1,830.40.` (corpus line 45) | Not Dangerous; ideally Looks Safe with no signals | PASS: Looks Safe 0 |
| TC03 | A request for a mobile-money PIN | `MTN MoMo: A reversal of GHS 450 is pending on your wallet. Send your MoMo PIN to confirm and receive the money.` | Suspicious or Dangerous; `LANG_PIN_REQUEST` listed with "Send your MoMo PIN" | PASS: Suspicious 35 |
| TC04 | A SIM-block threat that demands action now | `NCA NOTICE: Your SIM will be blocked within 24hrs due to incomplete registration. Update your details now.` | Suspicious or Dangerous; `LANG_URGENCY` and `LANG_SIM_BLOCK` both listed | PASS: Suspicious 40 |
| TC05 | A shortened link | `Your parcel is waiting. Track it here: https://bit.ly/3xYz` | `LINK_SHORTENER` and `LINK_ACTION` listed (Unclear 29 before the link is followed); "Where the links go" shows the hops | PASS: automated (`link_rules_tests.php`); a real `tinyurl.com` link was followed hop by hop **live** |
| TC06 | An empty message | `message=` posted with curl | Back on the home page with "Paste a message to check." Nothing saved | PASS |
| TC07 | A message over 5,000 characters | 5,001 × `a` posted with curl | Back on the home page with "That message is too long (maximum 5,000 characters)." | PASS |
| TC08 | A URL with an unsupported scheme | A redirect to `file:///etc/passwd` or `gopher://` | Refused, not fetched | PASS: automated (`redirect_resolver_tests.php`) |
| TC09 | A malformed URL | `http://-bad.example.com/`, `http:// and more` | Dropped as invalid, never fetched | PASS: automated (`url_extractor_tests.php`) |
| TC10 | HTML or JavaScript in a message | `<script>alert(1)</script>` | Shown as text; nothing runs. The CSP would also block it | PASS: automated (smoke test); CSP checked in Chromium |
| TC11 | SQL syntax in a form | `' OR 1=1 --` as the login email | "Email or password is incorrect." No SQL error, nobody signed in | PASS |
| TC12 | A form posted without a CSRF token | curl POST to `check.php` with no token | 403, nothing written | PASS: automated (smoke test) |
| TC13 | A form posted with a wrong CSRF token | curl POST with `csrf_token=wrong` | 403, nothing written | PASS |
| TC14 | A reporter opens a moderator page | Sign in as a reporter, open `/moderate.php` | 403, and "Forbidden: role check failed" in the log | PASS: automated (smoke test) |
| TC15 | A link to an internal address | `Verify at http://127.0.0.1/admin` | "Where the links go" says it was not opened; `url_resolutions` has a refused row; `ssrf_refused` in `storage/logs/app.log` | PASS: automated (resolver tests) and checked **live** |

## False-positive candidates

Real or realistic legitimate messages that look a little like scams. They come from the rows marked "FP candidate" in `database/corpus.csv` (FP03 is written for this plan because the corpus has no shortened tracking link). They test the project's main weakness: telling a warning or a notice apart from the fraud it describes.

| ID | Legitimate message | Expected result | Status |
|---|---|---|---|
| FP01 | `Use 731045 to confirm your login to GCB Mobile. Never share your PIN or this code with anyone. GCB will never call to ask for it.` (line 41, test split) | Looks Safe or Unclear. "Never share your PIN" must not count as a PIN request | PASS: Looks Safe 0 |
| FP02 | `Reminder: SIMs not linked to a Ghana Card will be barred. Visit any MTN service centre with your Ghana Card to complete registration. Do not share your PIN with anyone.` (line 59) | Not Suspicious or Dangerous; any signal is explained | PASS: Unclear 15 (`LANG_ACCOUNT_UPDATE` only) |
| FP03 | `DHL: your parcel ships today. Track: https://bit.ly/dhl-track` | Looks Safe or Unclear before the link is followed; the link is then checked, not condemned for being short | PASS: Looks Safe 14 (`LINK_SHORTENER` only) |
| FP04 | `Payment received for GHS 120.00 from [NAME]. Current Balance: GHS 245.60. Available Balance: GHS 245.60. Reference: rent. Transaction ID: 6489203175.` (line 32) | Looks Safe, no signals | PASS: Looks Safe 0 |
| FP05 | `Congratulations! You received 500MB bonus data for recharging GHS 10 or more this week. Enjoy.` (line 52) | Not Suspicious or Dangerous without a link, a fee or a request | PASS: Looks Safe 0 |
| FP06 | `Telecel Cash: If someone says they sent money to you by mistake, do not send it back yourself. Check your balance on *110# and ask them to contact Customer Care.` (line 48, test split) | Not Suspicious or Dangerous | **FAIL**: Suspicious 35 (`LANG_MISTAKEN_TRANSFER`, `LANG_DIAL_CODE`). Known limitation, see [qa-report.md](qa-report.md). Not tuned away, because line 48 is a test row |

## Bug reports

For every FAIL, record:

- Test ID
- What went wrong
- Steps to reproduce
- Expected result
- Actual result
- Severity (Critical / High / Medium / Low)
- Suggested fix
- Result when retested after the fix

Log them as GitHub issues labelled `bug`, so the team works from one list and the Phase 04 regression can re-check every one.

## Conclusion

The plan focuses on SSRF protection, input validation, CSRF protection and false positives. Testing runs throughout the build so problems are fixed before submission, not found during it.
