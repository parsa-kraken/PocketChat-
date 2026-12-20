# PocketChat 2.5.2 — Fresh Data per Release

This release intentionally uses a version-specific private data directory:

`PRIVATE_DIR/releases/release-2.5.2/`

It contains the SQLite database, uploaded files and application encryption key for this release. A newer release changes `APP_VERSION`, therefore it uses a new directory and starts with an empty database. The old release data is not copied, migrated, opened or automatically backed up.

This is a deliberate destructive-at-the-application-level deployment policy: old accounts, conversations, messages, contacts and uploads are not visible in the new release. The old directory remains private on disk until the hosting account owner chooses to remove it.

No automatic backup is generated during install or upgrade. The manual admin backup action remains optional and is never invoked by the installer.

The session cookie name is version-scoped so an old browser session cannot be reused with the new release database.
