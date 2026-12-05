# Input validation table

**Owner: M5 (Security, QA & Evidence).** Phase 01 deliverable, first written 19 Nov 2026. In Phase 02, M5 signs off every POST handler against this table, field by field.

Browser checks (HTML attributes, jQuery) are only for convenience. **Every rule below is enforced in PHP on the server**, because anyone can send a request without using our form.

## Rules every form follows

- Every input is validated on the server.
- Required fields that are empty are rejected.
- Lengths are capped so nobody can send huge submissions.
- Values from a fixed list (votes, statuses, roles) must match the list exactly. Anything else is rejected.
- Reading `$_POST` goes through `post_string()` (trimmed) or `post_raw()` (passwords, never trimmed). If someone sends an array instead of a string, both return `''`, so it can't crash the page.
- Every state-changing form carries a CSRF token, checked with `csrf_verify()` before anything else.
- Every database query uses prepared statements.
- Every user-supplied value is escaped with `e()` when printed.
- URLs pass the SSRF guard before anything fetches them.

## The table

**Status** says where each rule stands:
- **Enforced:** it is in the code now, and the file is named.
- **Not built:** the feature has no page, so there is nothing to validate yet.

| Field | Page | Expected data | Server-side rule | On failure | Status |
|---|---|---|---|---|---|
| Email (register) | `register.php` | Email address | Required; valid format (`FILTER_VALIDATE_EMAIL`); at most 254 characters; stored lowercase | "Enter a valid email address." | Enforced: `validate_registration()` |
| Email (login) | `login.php` | Email address | Required; lowercased before lookup | Generic "Email or password is incorrect." (never says which) | Enforced: `attempt_login()` |
| Display name | `register.php` | Text | 2 to 60 characters; no `<`, `>` or control characters | "Display name must be 2 to 60 characters." | Enforced: `validate_registration()` |
| Password | `register.php` | Text | At least 10 characters; at most 72 bytes (bcrypt ignores anything after byte 72, so longer passwords are refused, not silently cut); never trimmed | "Password must be at least 10 characters." / "Password is too long" | Enforced: `validate_registration()` |
| Confirm password | `register.php` | Text | Must equal the password (`hash_equals`) | "The two passwords do not match." | Enforced |
| Password (login) | `login.php` | Text | Required; at most 72 bytes; 5 failures lock the account for 15 minutes | Generic error; "Too many failed attempts" when locked | Enforced: `attempt_login()` |
| Submitted message | `check.php` | SMS or WhatsApp text | Required; valid UTF-8; at most 5,000 characters (`MESSAGE_MAX_LENGTH`); null bytes removed | "Paste a message to check." / "That message is too long" | Enforced: `public/check.php` |
| URL found in a message | engine | Web address | `http` or `https` only; no `user:pass@`; ports 80 and 443 only; no numeric-encoded hosts; every resolved IP must be public | Not fetched; refusal reason recorded | Enforced: `SsrfGuard::check()` (M3) |
| Report type | `report.php` | `number` or `host` | Must be one of the two values exactly; signed-in users only (`require_login()`) | "Choose whether you are reporting a number or a website." | Enforced: `public/report.php` |
| Reported phone number | `report.php` | Phone number | Required; at most 255 characters; digits, spaces, `()`, `-` and an optional leading `+`; `233XXXXXXXXX` is stored as `0XXXXXXXXX` so both spellings group together | "That does not look like a phone number." | Enforced: `public/report.php` (`normalise_reported_number()`) |
| Reported website | `report.php` | Link or hostname | Required; at most 255 characters; a pasted link is reduced to its hostname; must be an IP address or look like `name.tld` | "That does not look like a website address." | Enforced: `public/report.php` (`normalise_reported_host()`) |
| Report note | `report.php` | Text | Optional; at most 255 characters | "Keep the note under 255 characters." | Enforced: `public/report.php` |
| Feedback ("Was this result right?") | `check.php` → `feedback.php` | Yes/no and optional comment | Answer must be exactly `0` or `1`; comment at most 255 characters; the verdict must be one this browser session was shown, and can be answered once | 422 for a bad answer or comment, 409 for an unknown or already-answered verdict (JSON for jQuery, a flash message otherwise); 403 for a bad token | Enforced: `public/feedback.php` |
| Moderator decision | `moderate.php` | Status | Must be `approved` or `rejected`; report ID a positive whole number; moderator role required (`require_role()`); only a still-pending report changes | "That decision was not understood"; 403 for non-moderators; "already ruled on" if someone got there first | Enforced: `public/moderate.php`, `review_report()` |
| Report vote | scam wall | Vote | Table exists (`report_votes`) | n/a | Not built: no voting page |
| Rule pattern and weight | rules admin | Regex, whole number | Rules are edited in `engine/rules.php` and synced with `tools/export_rules_sql.php` | n/a | Not built: no web form, so nothing to validate |
| Logout | `logout.php` | — | POST only (`require_post()`), with a CSRF token | 405 for GET; 403 for a bad token | Enforced |

Checked against the code on 5 Dec 2026: every form that exists has every rule enforced on the server. The two rows marked Not built have no page to attack.

## CSRF protection and output escaping: how every page uses them

These helpers are in `includes/security.php` and are loaded on every page by `includes/bootstrap.php`. Use them as they are. Don't write a second version.

**In every form that changes something:**

```php
<form method="post" action="check.php">
    <?= csrf_field() ?>
    <textarea name="message" required></textarea>
    <button type="submit">Check message</button>
</form>
```

**At the top of every handler that changes something, before any write:**

```php
require __DIR__ . '/../includes/bootstrap.php';
require_post();   // anything but POST gets 405
csrf_verify();    // missing or wrong token gets 403, nothing is written
```

**Whenever a value from a user is printed:**

```php
<p><?= e($submission['text']) ?></p>
```

`e()` turns `<script>alert("Hacked")</script>` into text the browser shows rather than runs.

## Conclusion

Validation keeps bad data out, and escaping on output makes any that slips through harmless. Browser checks help honest users. The server checks protect us from everyone else.
