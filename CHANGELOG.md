# Changelog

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
