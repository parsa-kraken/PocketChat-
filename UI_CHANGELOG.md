# PocketChat 2.3.0 — Frontend changelog

## Visual system
- Removed decorative emoji glyphs from the frontend and replaced them with a consistent inline SVG icon set.
- No CDN, external icon package, web font, build step, or additional runtime dependency.
- Refined light and dark themes, surface hierarchy, contrast, border radius, spacing, button states, form controls, message bubbles, cards, and modal styling.
- Unified desktop sidebar navigation and floating mobile navigation.
- Kept the mobile navigation visible on Chats, Contacts, Settings, and Profile; it is hidden only while an individual conversation is open.
- Reworked the profile layout for a compact two-column desktop view and a single-column mobile view.
- Added clear connection status and attachment selection feedback.

## Frontend reliability
- Debounced user search and discarded stale search responses.
- Guarded conversation-list refreshes against stale responses and concurrent requests.
- Paused background polling while the tab is hidden and synchronized again when it becomes visible.
- Preserved the user's scroll position when a new message arrives while they are reading older messages.
- Prevented repeated in-flight message loads for the same conversation and queued one follow-up refresh when needed.
- Refreshed contact state immediately after adding or removing a contact.
- Reused cached user records for contact/message actions rather than performing unnecessary lookups.
- Disabled contact actions while their request is pending.
- Added a client-side file size guard (25 MB) and selected filename indicator.
- Added visible keyboard focus states and reduced-motion support.

## Compatibility
- Same PHP + SQLite backend and existing DirectAdmin installation approach.
- No database migration or new server extension required for this UI release.
- Cache-busting version updated to `2.3.0` in `index.html`.


## PocketChat 2.5.1 — Frontend engineering pass

- The SVG icon system remains the sole source of interface icons. A scan of `index.html`, `assets/app.js`, and `assets/style.css` found no emoji glyphs; no icon font, third-party CDN, dependency, or build step was introduced.
- Fixed the sign-in form validation regression: existing short passwords are accepted at login, while the 12-character rule stays on new registration only.
- Added Persian labels for the login password and two-step-verification fields, plus localized HTTPS/rate-limit errors.
- API requests explicitly use same-origin credentials and no-store caching; network, invalid JSON, and HTTP errors carry distinct codes/status details for the UI.
- Browser storage now has a safe in-memory fallback, so theme/language controls remain usable when localStorage is blocked by privacy settings.
- Contact search results now change from Add to Added immediately after a successful add.
- Language changes refresh the conversation list, folder tabs, navigation labels, current view and accessible labels.
- Dialogs have dialog semantics, Escape handling, focus trapping and focus restoration. Main navigation exposes `aria-current`; forms/searches/controls have clearer accessible names.
- Responsive behavior, Persian RTL, dark mode and chat navigation were exercised at 320–1440 px. No horizontal overflow was observed in the tested pages.
- A double-submit acceptance test confirmed that two rapid submit events produce one send request.
