# PocketChat 2.5.1 — Authentication reliability fix

## Confirmed behavior
- A registration against an empty `users` table runs inside `BEGIN IMMEDIATE`; exactly one first account is inserted as `role=owner` and `status=approved`, even when public registration is disabled. The first owner is signed in immediately after creation.
- Every later self-registration is inserted as `role=user` and `status=pending`; it cannot create an authenticated session before approval.
- A successful password check for a `pending` account returns `PENDING_APPROVAL` with the exact Persian message `انتظار برای تایید مدیر`.
- If a legacy database has users but no owner, only the oldest eligible account may be promoted after that account proves the password. Other accounts cannot claim owner.
- Existing owner rows are normalized to `approved` during schema initialization.

## Root causes found and corrected in this source package
- The browser had `minlength=12` on the password field even on the sign-in form. This blocked passwords created by older releases before the form submitted, so the API could not show the pending-approval message. The 12-character minimum now applies only to registration; sign-in accepts existing passwords up to the supported maximum.
- The username lookup now uses SQLite `COLLATE NOCASE`; Public ID lookup is case-insensitive.
- HTTPS detection checks direct server indicators and trusted reverse-proxy headers. A forwarded HTTPS header from an ordinary public client is not trusted. Loopback `REMOTE_ADDR` alone is not treated as proof of HTTPS.
- HTTPS-required and rate-limit errors include machine-readable error codes and Persian messages.
- The existing-account/no-owner branch in `install.php` gives a recovery path rather than offering a fresh owner setup over an existing user database.

## Upgrade
Back up `.pocketchat_private`, replace the application files in `public_html`, and keep the existing private database and uploads. Do not delete the database or create a new account to work around a sign-in problem. No schema reset is required. After confirming sign-in, delete `install.php` if it remains on the host.


## Deployment behavior in 2.5.2

The previous 2.5.1 instructions above described an in-place data-preserving update. They are superseded by 2.5.2's explicit fresh-data-per-release policy. Version 2.5.2 uses `PRIVATE_DIR/releases/release-2.5.2/` and does not reuse, migrate, copy, or back up data from older releases. A new owner account must be created with `install.php`.
