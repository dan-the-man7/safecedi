# Security audit

**Owner: M5 (Security, QA & Evidence).** First review 30 Nov 2026 (authentication, request handling, configuration). Second review 5 Dec 2026 (M2's queries, the save path, M3's redirect resolver, security headers), as agreed at the 2 Dec meeting. This replaces the Word report that was in `Security/`.

Method: reading the source, searching it for every SQL statement, user-input source and POST handler, and running the automated tests listed in [qa-report.md](qa-report.md). It is not a penetration test, and no scanner was used.

## 1. Summary

| Area | Result |
|---|---|
| CSRF on every POST | PASS |
| SQL injection (prepared statements everywhere) | PASS |
| Login, registration, sessions, roles | PASS |
| Output escaping (XSS) | PASS |
| Redirect safety (no open redirect) | PASS |
| Health-check endpoint | PASS |
| Secrets kept out of git | PASS |
| M2's queries and the save path | PASS |
| M3's redirect resolver (SSRF) | PASS |
| Content Security Policy | **FIXED 5 Dec**: header was missing, now sent on every page |
| jQuery from a CDN without an integrity check | **FIXED 5 Dec**: `integrity` hash added |
| Phone numbers and emails on the public scam wall | **FIXED 5 Dec**: now hidden |
| Per-IP rate limit on message checks | **OPEN**: not built (see section 5) |

## 2. First review, 30 Nov 2026

| Control | Status | Evidence |
|---|---|---|
| CSRF protection | PASS | Every POST handler calls `require_post()` and `csrf_verify()` before doing anything. Forms print `csrf_field()`. Logout is POST-only. |
| SQL injection | PASS | `includes/db.php` uses PDO with real prepared statements (emulated prepares off). Every query in `includes/auth.php` passes values as parameters. The health-check `COUNT(*)` takes no input. |
| Login security | PASS | `password_hash` / `password_verify`; a dummy hash for unknown emails so timing does not reveal which accounts exist; one generic error message; failed-login counter and temporary lockout; session ID regenerated on login. |
| Registration | PASS | Email format and length, display-name length and characters, password length (bytes as well as characters) and confirmation are checked. Moderator accounts cannot be self-registered. Duplicate emails are handled. |
| Sessions and roles | PASS | The user row is re-read from the database on each request; disabled or deleted users are signed out; role checks use the stored role, not anything the browser sends. |
| Output escaping | PASS | `e()` is `htmlspecialchars` with `ENT_QUOTES | ENT_SUBSTITUTE` in UTF-8, used on every user-controlled value. |
| Input handling | PASS | `post_string()` only accepts strings and trims them; `post_raw()` keeps passwords exact. Messages are checked for empty input, valid UTF-8 and the 5,000-character limit. |
| Redirect safety | PASS | `redirect()` goes through `safe_local_path()`, which rejects schemes, `//host` paths, backslashes and control characters. |
| Health-check endpoint | PASS | Needs a configured token, compared with `hash_equals()`. Wrong or missing token gives 404. Responses are `no-store` and `noindex`. |
| Secrets | PASS | `.env` and `.env.*` are git-ignored; only `.env.example` is tracked. The Safe Browsing key lives only in the server's `.env`. Re-checked 5 Dec: `git log --all -S AIza` finds no Google API key anywhere in the history. |

| Endpoint | Notes | Status |
|---|---|---|
| `public/check.php` | POST only, CSRF checked, message validated, everything printed is escaped | PASS |
| `public/login.php` | Method and CSRF checked, generic errors | PASS |
| `public/register.php` | Method and CSRF checked, every field validated | PASS |
| `public/logout.php` | POST only, CSRF checked | PASS |
| `public/index.php` | Form carries the CSRF field | PASS |
| `public/healthcheck.php` | Token-gated, 404 otherwise | PASS |

## 3. Second review, 5 Dec 2026

### M2's queries (`includes/queries.php`) and the save path

- Every value reaches SQL as a bound parameter. No query is built by joining user text into the SQL string.
- `LIMIT` and `OFFSET` are written into the SQL as numbers, because MySQL will not bind them as parameters on every version. Each comes from a PHP `int` argument and is clamped first (`max(1, min(100, $limit))`), so only a number can ever appear there.
- The scam wall filters build their `WHERE` from fixed strings. The band filter is checked against the list of allowed bands in `public/wall.php` before it reaches the query, and the day filter is cast to `int` and bound.
- `review_report()` only changes a report that is still `pending` and checks that exactly one row changed, so two moderators cannot both act on the same report.
- `save_check()` writes the submission, verdict, signals, URLs and redirect hops inside one transaction, so a failure leaves no half-saved check. Visitor IPs are stored only as a keyed hash (`ip_hash`), never the address itself.
- Feedback (`public/feedback.php`) only accepts a verdict ID that this browser session was shown, and only once, so nobody can mark other people's results as wrong.

Result: PASS.

### M3's redirect resolver (`engine/redirect_resolver.php`, `engine/ssrf_guard.php`)

- Redirects are followed by hand (`CURLOPT_FOLLOWLOCATION` is off), at most 5 hops (`SsrfGuard::MAX_HOPS`).
- `SsrfGuard::check()` runs before **every** hop, not just the first. It refuses non-HTTP schemes, private, loopback, link-local (including `169.254.169.254`), carrier-grade NAT, IPv6 private and IPv4-mapped IPv6 ranges, and hosts written as decimal, hex or octal numbers.
- The IP that passed the check is pinned with `CURLOPT_RESOLVE`, so DNS cannot be switched to an internal address between the check and the request (DNS rebinding).
- cURL is limited to HTTP and HTTPS, with a 5-second timeout per request. It asks for only the first 1 KB of a page and aborts any response over 256 KB.
- A whole check follows at most 3 links within an 8-second total budget (`LINK_FOLLOW_MAX`, `LINK_FOLLOW_BUDGET` in `engine/evaluate.php`).
- Every refusal is logged (`ssrf_refused` in `storage/logs/app.log`) and saved as a refused hop in `url_resolutions`.

Result: PASS. Covered by `tests/redirect_resolver_tests.php` (29 checks) and `tests/engine_tests.php`.

### Security headers

Before 5 Dec the site sent `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy` and HSTS, but no Content Security Policy. `send_security_headers()` in `includes/security.php` now also sends:

```
Content-Security-Policy: default-src 'self'; script-src 'self' https://code.jquery.com;
  style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com;
  img-src 'self' data:; media-src 'self'; connect-src 'self'; object-src 'none';
  base-uri 'self'; form-action 'self'; frame-ancestors 'none'
```

Scripts can only come from this site and the jQuery CDN, so even if escaping were missed somewhere, an injected `<script>` or `onclick=` would not run. `style-src` keeps `'unsafe-inline'` only because a few templates print `style="--i: 3"` attributes; they only ever contain numbers the server worked out. jQuery is now loaded with an `integrity` hash, so a tampered CDN copy is refused by the browser.

Checked by loading every page (home, check result, feedback, wall, rule health, login, register, report, moderate, account) in Chromium and confirming there were no CSP violations and the page scripts still ran.

## 4. Issues found and fixed

| # | Issue | Severity | Fix |
|---|---|---|---|
| 1 | No Content Security Policy | Medium | Header added, 5 Dec |
| 2 | jQuery CDN script had no integrity check | Low | `integrity` and `crossorigin` added, 5 Dec |
| 3 | The scam wall (and the home page's wall cards) printed submitted messages in full, including any phone numbers and email addresses in them. The 2 Dec meeting decided these must be hidden | Medium (privacy) | `mask_contact_details()` in `includes/ui.php`, used by `templates/wall-card.php`: `0241234567` shows as `024 XXX XXXX`, emails as `[email hidden]`; USSD codes are kept. Tested in `tests/ui_tests.php`, 5 Dec |

## 5. Open issues and recommendations

- **No per-IP rate limit on message checks.** Login has a lockout, but `check.php` does not limit how often one visitor can submit. Each check can follow up to 3 links, so a script could make the server send many outbound requests. The 8-second budget and the SSRF guard limit the damage. The fix is to count recent rows in `submissions` by `ip_hash` and refuse politely above a limit.
- Keep `HEALTHCHECK_TOKEN` empty on the live server except while checking a deploy.
- Use a database user with only the rights the app needs, not root.
- Repeat this audit after any change to the engine, the resolver or the write path.
