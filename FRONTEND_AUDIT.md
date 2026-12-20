# PocketChat 2.5.1 — Frontend engineering audit

## Scope inspected
`index.html`, `assets/app.js`, `assets/style.css`, and the PHP API contracts used by the frontend. The project remains a plain PHP/SQLite web app. No Node runtime, Composer, external icon package, CDN, or frontend build system is required on DirectAdmin.

## Findings corrected

### Authentication and error states
- The login password field incorrectly inherited the registration-only `minlength=12` rule. Existing accounts with shorter passwords could not submit the form. It is now registration-only.
- Pending approval was already represented by a backend status and response code, but the browser form-validation bug could prevent the request from reaching the API. The UI now explicitly renders the Persian pending text.
- API errors now preserve machine-readable code and HTTP status; network failure, invalid JSON, HTTPS requirement, rate limit, and pending approval can be handled distinctly.

### Navigation and responsive layout
- Navigation state is reflected through both active styling and `aria-current`.
- Mobile navigation is hidden only inside an active conversation and returns when the user leaves the chat.
- Search/profile/contacts/settings/chat flows were checked at 320, 360, 390, 430, 768, 1024 and 1440 px; no horizontal overflow appeared in those test views.
- Persian RTL and dark theme switching were exercised.

### Messaging interactions
- The send handler already used a per-conversation in-flight guard and a client nonce. A double-submit browser test confirmed only one request is sent for two immediate submit events.
- Message loading uses in-flight protection and a rendered-ID set, and avoids pulling the reader to the bottom when they are reading older messages.
- Search requests use debounce and request tokens to prevent out-of-order results from replacing newer results.

### Contacts, settings and accessibility
- Contact-add result now changes immediately to an Added state after success and refreshes the contacts list.
- Language changes refresh nav, folder tabs, conversations and the selected view.
- Theme/language preferences keep working in-memory if localStorage is denied.
- Dialogs support Escape, focus trapping and focus restoration; navigation uses `aria-current`; inputs and important controls have accessible names; the chat message region is a live log.
- Reduced-motion preferences and visible keyboard focus styles are preserved.

### Icons and visual language
- The package already contained an internal SVG icon map. It was retained and checked for missing referenced icon names. All interface icons are rendered from that map; no emoji glyphs were found in the interface HTML, JavaScript or CSS.
- Existing PocketChat colors and layout were refined rather than replaced: consistent control/card radii, focus rings, thin scrollbars, responsive spacing and compact touch targets remain in the same design direction.

## Validation performed
- PHP syntax (`php -l`) across application PHP files.
- JavaScript parser check (`node --check`).
- Chromium browser tests with a mocked API for auth, first-run flow, page navigation, contact actions, dark/RTL modes, responsive widths and duplicate-submit protection.
- Python SQLite tests for the SQL role/status transitions and case-insensitive account lookup.
- PHP CLI unit tests for HTTPS detection branches.
- Emoji and icon-reference scan of frontend assets.

## Remaining environment boundary
The packaging runtime did not have PHP `PDO_SQLite`, so this audit cannot certify live PHP/PDO/SQLite behavior on the target host. Browser tests used a mocked API and do not replace integration tests against the customer's DirectAdmin database. A real-host smoke test is still required. Also, a hosting-only web app cannot provide background Push after the browser is fully closed without a separate push-capable delivery path.
