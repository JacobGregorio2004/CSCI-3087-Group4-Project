# MyPlanner+ password reset — installation and test guide

This is a patch, not a replacement for the whole application. It was built from the seven files supplied on December 1, 2026. Merge it into a **new branch** of the repository. Keep unrelated files and any newer teammate edits.

## 1. Files to merge

Replace/merge these four existing files:

- `login.html` — adds the Forgot password? link.
- `css/auth.css` — appends styles; original styles remain.
- `api/auth.php` — adds two reset actions, records the password fingerprint on login/registration, and checks it on session lookup.
- `api/bootstrap.php` — verifies existing authenticated sessions against the current password hash, including on endpoints that call `current_user_id()`.

Add these five application files:

- `forgot-password.html`
- `reset-password.html`
- `js/password-reset.js`
- `api/password-reset.php`
- `database/password_reset.sql`

Add the following test and documentation files:

- `.github/workflows/password-reset.yml` (new workflow, not a replacement for your existing `tests.yml`)
- `tests/password-reset.test.cjs`
- `tests/password_reset_integration.py`
- `docs/PASSWORD_RESET.md`
- `docs/password-reset-config.example.php`

Do not replace `js/api.js`, `js/auth.js`, or `database/upgrade_existing.sql`: the uploaded versions already work with this patch without changes. No planner, finance, calendar, or signup page files need to be replaced. The zip includes the hidden `.github` directory; make sure it is copied as well.

## 2. Test on GitHub first

1. Make a branch such as `password-reset` from the current main branch. Compare the four replacement files with the current repository versions before copying them; preserve changes made after the uploaded snapshot.
2. Extract the zip into a temporary folder and copy the listed files into their corresponding paths in the repository root. Commit and push to the new branch.
3. Open GitHub's Actions tab. Check **Password reset tests** and the existing workflow(s) for regressions. Do not merge a failing run.
4. The new workflow uses a fresh MariaDB 10.11 container with a minimal `users` fixture, PHP 8.2, Node 22, and a local fake sendmail executable. It never sends email or connects to your actual Turing database. The database passwords in the test are intentionally disposable CI-only values. No repository secrets are needed.
5. GitHub Pages cannot execute PHP or connect to the MySQL database. A successful workflow tests the API using a temporary PHP server; it does not deploy or prove the live site can deliver mail.

Local test results when this patch was prepared:

- PHP lint passed for all three PHP application files and the config example (local PHP 8.4).
- JavaScript syntax check passed; all six Node form tests passed (mock DOM/API, not a real browser).
- Python integration-test source compiled; workflow YAML parsed.
- Local PHP HTTP smoke tests passed: anonymous session/CSRF, rejecting wrong CSRF, rejecting malformed email, disabled reset config (503), unknown action (400), logout (200), and serving both reset pages and assets.
- Full database-backed integration tests were **not run locally**: this environment lacks MariaDB and `pdo_mysql`. The supplied workflow is intended to run those tests on GitHub. The existing repository test suite, full actual schema, live PHP configuration, and real mail delivery were not available for verification.

## 3. Configure a separate staging site

Use a separate disposable database and PHP deployment with test accounts, not a copy that writes to the live `group4f26` database. Your existing private DB helper must point at that staging database. If you cannot create an isolated staging environment, use GitHub Actions first and coordinate with the team/instructor before changing the live site.

Back up the selected database and deployed files before any deployment. Check the actual user table:

```sql
SHOW CREATE TABLE users;
```

The new migration assumes `users.user_id` is a signed `INT` and that `users` is InnoDB, based on the foreign keys in the uploaded `upgrade_existing.sql`. If the real schema differs, adjust the new table's user_id type before running the migration. Do not run the old upgrade file again just to add password reset.

Run the new migration against the staging database (replace the example names):

```sh
mariadb -u STAGING_USER -p STAGING_DATABASE < database/password_reset.sql
```

The migration creates only `password_reset_tokens` and `password_reset_limits`. It does not change existing tables. Confirm both are present and their schema matches the file. `CREATE TABLE IF NOT EXISTS` makes repeat application safe when the tables already match, but does not repair a table with a conflicting schema. Do not put your real DB password into a command, code, or GitHub.

Deploy the three PHP files together, both new pages, the JavaScript, CSS and login page. Prefer deploying all files together or during a maintenance period. New `auth.php` depends on new `bootstrap.php` and `password-reset.php`.

### Email configuration (required for real delivery)

The new reset-request action is disabled unless an explicit private config is present and enabled. Existing login, signup and logout do not depend on the email config or new reset tables.

For production the default path is:

```
/home/group4f26/MyPlannerPHP-private/password-reset-config.php
```

Copy the example `docs/password-reset-config.example.php` into the private folder (outside `public_html`) and rename it to `password-reset-config.php`. Set the exact HTTPS base URL of the intended application, without the filename; replace `from_email` with a sender address approved by the university's mail administrator. Set `enabled` to `true` only after testing the mail setup. Keep the private config readable by PHP but not public. For staging use a separate config path via the server-side environment variable `MYPLANNER_RESET_CONFIG`, with a staging URL and staging database; do not reuse the production config for staging. Ask the server administrator if configuring the environment or mail relay is not possible yourself.

The patch uses PHP `mail()` and does not assume an SMTP account or include a real sender address. A `true` result from `mail()` only indicates acceptance by the local mail transport, not successful inbox delivery. If Turing has disabled it or the sender is rejected, ask the instructor/server administrator for an approved mail relay; the mail-delivery part may need to be changed. Do not fall back to exposing reset links in API responses or resetting based on username/email alone.

When enabled, the user sees the same generic message for existing/non-existing addresses, cooldowns and mail-transport failures. Mail transport failures are logged server-side without the reset token by the application. Check actual inbox/spam delivery with a test account. Because mail is synchronous, response times can still differ despite a minimum 500 ms response duration. A queued mail service would be stronger against timing-based account discovery.

## 4. Manual browser checklist

Use only disposable accounts on the staging site.

- Register two test users with separate email addresses you control. Log out; verify username and email login, wrong password, signup and logout still work.
- On the login page, click Forgot password? Verify the existing style and Back to login link.
- Submit an unknown but valid email. Confirm that the message is generic and no mail is sent.
- Submit your registered email. Verify real delivery, the correct HTTPS staging URL, and that the link opens the reset form.
- Try mismatched passwords, a short password, and a malformed or missing token. Confirm none can change the password.
- Submit a valid new password twice. The first use succeeds; a second use of the same link fails (reopen the original email). The reset page does not automatically log you in.
- Confirm the old password no longer works and the new password does. Verify the same user ID, calendar, notes, tasks, and finances still exist, and that the other account still works.
- Log in to a second browser before resetting again; after the reset, refresh or make a protected request from the second browser. It should be signed out.
- Request two links within five minutes. Only the first email should be sent. After the cooldown a new request replaces the old token. Test expiration by waiting 15 minutes or adjusting `expires_at` only in the disposable database.
- Verify mobile layout and browser behavior. If the reset page is refreshed after opening a link, the token is intentionally no longer in the address bar; reopen the email to try again.

## 5. Design choices and limitations

- Tokens: 32 cryptographically random bytes, encoded as 64 hex characters, stored only as SHA-256 digests in the database. Expire after 15 minutes. A successful reset consumes the token in the same transaction as the password update; a newer token invalidates the old one. Email is sent only to the address stored for the account, not to a client-selected recipient.
- URL: a configured HTTPS origin/path, not an untrusted request Host header. The token is in the URL fragment, removed by the reset page and not sent in regular page requests. No external assets are added, and referrer policy is no-referrer. Do not log POST bodies that contain passwords or tokens.
- Rate limits: five reset requests per source IP per ten-minute fixed window; one email per account per five minutes; 30 completion attempts per source IP per ten-minute window. Limits use the actual remote address, not a client-supplied forwarding header. Shared university networks may share an IP budget. These are modest abuse protections, not comprehensive distributed attack prevention.
- Passwords: the reset form uses the existing PHP `password_hash(..., PASSWORD_DEFAULT)` and `password_verify` login flow. New reset passwords are limited to 8–72 UTF-8 bytes and may not contain null bytes, avoiding bcrypt's 72-byte truncation. The existing signup policy is left unchanged (8–256 bytes in the supplied PHP); aligning it with the reset policy is recommended as a separate change.
- Sessions: a SHA-256 fingerprint of the stored password hash is recorded in the server-side session. Changing the hash invalidates existing sessions when they next use auth GET or an endpoint using `current_user_id()`. Old sessions created before deployment lack this fingerprint, so existing users must log in once after deployment. An automatic password rehash can also invalidate other old sessions. A request already in progress when a reset occurs may complete. Check any additional protected endpoints not supplied here to ensure they use `current_user_id()` and do not directly trust `$_SESSION['user_id']`.
- Reset completion keeps the original user ID, so existing planner rows are not reassigned or deleted. It signs out the browser performing the reset rather than creating a login session.
- The original signup does not verify email ownership. Recovery requires access to the saved email mailbox; users with inaccurate or inaccessible addresses need a separately verified account-support process. No security-question fallback or administrator bypass is added. A post-reset notification email, CAPTCHA, and asynchronous email queue are not included.
- The IP rate table stores hashed remote addresses (pseudonymous, not anonymous), one row per IP/scope, and grows with new IPs. Set up periodic pruning if the application is kept online. A maintenance command for an administrator to run on the intended database (not part of the migration):

```sql
DELETE FROM password_reset_limits
WHERE window_start < UNIX_TIMESTAMP() - 86400;
```

Expired token rows contain only hashes and timestamps and are overwritten on later requests; completed token hashes are cleared. They may also be pruned after the cooldown period, if desired.

## 6. Live deployment and rollback

Only after the GitHub tests, isolated staging browser tests, and real email delivery pass: back up production files and database, apply `database/password_reset.sql` to the intended production database, deploy the application patch together, verify the production private reset configuration, and run the manual checklist using a disposable account. For the existing production DB, if confirmed, the migration command is:

```sh
mariadb -u group4f26 -p group4f26 < database/password_reset.sql
```

If necessary, set private config `enabled` to `false` to stop issuing new reset emails. Already-issued valid tokens can still be redeemed until expiry. To fully roll back, restore the four original modified files together, then remove the new application files. Leaving the new tables unused is safer than dropping anything during rollback. If restoring the old session logic, coordinate invalidating existing sessions, since that version does not revoke other sessions after password changes. Passwords successfully changed before rollback remain changed; do not restore an old database just to undo the feature, as it could discard unrelated planner updates.

Security reference: OWASP Forgot Password Cheat Sheet — https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
