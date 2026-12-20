# PocketChat 2.5.1 — Authentication test results

## Static checks
- `php -l`: `api.php`, `system.php`, `install.php`, `config.php` — PASS.
- `node --check assets/app.js` — PASS.
- HTML asset cache references use `2.5.1` for both CSS and JavaScript — PASS.

## Browser acceptance tests (Chromium, mocked API)
- An existing account with a password shorter than 12 characters can submit the sign-in form — PASS.
- A `403` response with `code=PENDING_APPROVAL` renders exactly `انتظار برای تایید مدیر` — PASS.
- First-run registration applies the 12-character client-side password minimum; on a successful `owner_created` response, the app reloads into the authenticated shell — PASS.
- No JavaScript page errors in the tested sign-in and first-run flows — PASS.

## SQLite behavior tests
Executed with Python SQLite using the same account-role/status transitions and login query as the PHP source:
- Empty database: first registration becomes `owner/approved` — PASS.
- Subsequent registration becomes `user/pending` — PASS.
- Username and Public ID comparisons are case-insensitive — PASS.
- Legacy ownerless database: only oldest eligible account is promoted — PASS.

## HTTPS detection unit checks
PHP CLI tests for direct HTTPS, direct HTTP, an untrusted public forwarded header, a local trusted proxy with/without forwarded HTTPS, and localhost development origin — PASS.

## Frontend responsive acceptance tests (Chromium, mocked API)
Tested widths 320, 360, 390, 430, 768, 1024 and 1440 pixels:
- Profile/contact/settings/chat navigation — PASS.
- No horizontal overflow in tested views — PASS.
- Dark mode and Persian RTL mode can be switched, including when browser storage is unavailable — PASS.
- Contact-add action updates its button state — PASS.
- Mobile navigation hides only inside an active chat and returns on back — PASS.
- Two rapid submit events result in one send request — PASS.
- No JavaScript page errors — PASS.

## Environment limitation
The PHP runtime used for packaging has PDO but does not have the `pdo_sqlite` driver enabled. A live PHP-to-SQLite request could therefore not be executed in this packaging environment. The SQLite state transitions were exercised with Python's SQLite engine, PHP files passed syntax checks, and browser behavior was tested against a mocked API. The final PHP/PDO_SQLite integration must still be confirmed on the DirectAdmin host, which must have `PDO_SQLite`, `fileinfo`, and `OpenSSL` enabled.


## 2.5.2 fresh-data isolation checks

- Release database path is namespaced to `release-2.5.2` — PASS.
- Session cookie name is version-scoped — PASS.
- Existing private `chat.sqlite` is not opened or copied into the new release — PASS.
- Legacy public `storage/chat.sqlite` is not migrated into the new release — PASS.
- Previous release uploads remain untouched and are not copied — PASS.
- Installer requirement key matches the `$canInstall` gate — PASS.
- Installer GET smoke test has no undefined request-method or requirement-key warnings — PASS.
- PHP PDO_SQLite integration on the real host remains unverified because the local PHP CLI has no PDO_SQLite driver.
