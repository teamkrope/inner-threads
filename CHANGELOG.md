# Changelog

## 1.4.0 · 2026-12-06

- Add group photos and timeline updates for creation, renames, photo changes, member changes, and role changes. Open Group info from `@all` and your own profile from a mention of your account.
- Let a host replace or supplement the floating launcher with its own button and unread badge. JavaScript mounts can read the exact count and listen for changes on the widget root.
- Update delivery receipts when the recipient’s open app receives an inbox update while the widget panel is closed. Reading a message remains a separate receipt.
- Center the empty conversation state and Leave group action, use the widget theme for document cards, raise the floating widget above host overlays, and hide nested scrollbar tracks while preserving scrolling.

Run `php artisan migrate` before serving the upgraded widget. The migration adds group photos and message metadata for group activity and `@all`. Existing messages and attachments are preserved. Rebuild cached routes and config and republish the complete asset bundle if you serve static assets.

## 1.3.0 · 2026-12-06

- Show eligible contacts in the inbox before the first message. Keep empty conversations in a stable order and use a person icon when an account has no photo.
- Add optional role-based contact visibility for directory search, direct chats, and group invitations. The host supplies its existing roles and workspace rules. Filtering is off by default.
- Add `inner-threads:doctor` to diagnose installation issues and `inner-threads:purge` to preview and explicitly remove package-owned data. Hosts can remove the Composer package and retain their chat history.

This release adds no package migrations. Run any pending migrations from earlier versions, rebuild config and route caches, and republish the asset bundle if you serve published assets.

## 1.2.0 · 2026-12-04

- Open **Your profile** to change your photo, choose a light or dark theme, and mute browser alerts across conversations while keeping unread badges. Preferences follow the account within its workspace.
- Keep a private **Your name (You)** chat in the inbox from the start. The conversation picker searches people and existing groups.
- Open one reaction badge to see who reacted and remove your own reaction. The badge shows the two most-used emoji and the total.
- Read original message bubbles in **Starred messages**, **Links**, and **Documents**. Play saved voice notes inline and seek with smoother playback progress.
- Send a mixed selection of photos and documents in one action. The widget creates a media message and a separate message for the documents. Larger photo galleries show up to four thumbnails with an overflow count.
- Navigate out of floating conversations with Escape and confirm member removal or ownership transfer directly in Group info.

After upgrading, run `php artisan migrate` to add `tkit_user_preferences` and rebuild cached routes and config. If you serve published assets, republish the complete bundle with `php artisan vendor:publish --tag=inner-threads-assets --force`.

Laravel 12 (PHP 8.2+) and Laravel 13 (PHP 8.3+) are the supported targets for new installs.

## 1.1.0 · 2026-12-03

- Refresh the inline and floating widgets with a neutral theme, bundled Poppins and Lucide icons, configurable branding and initial view, and improved desktop and mobile layouts.
- Page through message history and shared items on scroll. Customize relative dates, date formats and time zones.
- Open group member profiles from sender names, mentions or Group info, and start a direct chat from the profile. Rename groups inline and manage members in Group info.
- Star messages privately, archive conversations per user, and see unread badges and per-recipient delivery and read details. Browser alerts require opt-in and respect mute and archive preferences.
- Record, pause, resume and play voice messages with inline waveforms. Add or dismiss website link previews in the composer.
- Drag and drop files and preview mixed media in the widget. Uploads default to 50 files per message and 2 GiB per file, subject to host upload limits.
- Select messages for bulk deletion. Senders can delete for everyone for up to 60 hours.
- Search people by default. Set `features.message_search` to `true` to include recent messages and groups.
- Serve bundled assets from versioned Laravel URLs by default. Published assets and custom asset URLs are supported.

After upgrading, run `php artisan migrate` and rebuild cached routes and config. If you serve published assets, republish them with `php artisan vendor:publish --tag=inner-threads-assets --force`. Existing published configuration values continue to override package defaults.

## 1.0.0 · 2026-12-01

- Initial Inner Threads Laravel package and responsive Blade widget.
- Direct and group messaging, permissions, replies, reactions, mentions, receipts, search and private attachments.
- Configurable authenticated encryption at rest, previous keys and an Artisan rotation command.
- Workspace-aware user directory, private Laravel broadcasts, polling fallback, light/dark themes and grouped configuration.
- Laravel integration and browser tests, installation guide and versioned JSON API.
- Use the `tkit_` database table prefix and preserve existing data with a reversible migration.
