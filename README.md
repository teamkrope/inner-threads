# Inner Threads

Add internal direct and group messaging to a Laravel app. The package provides a Blade widget, a JSON API and a browser JavaScript client. Each app uses its own users, database, storage and broadcasting configuration.

**Beta target** `v1.0.0-beta.1`. Laravel 12 and 13 are the supported targets for new installs. The package also allows Laravel 10.48+ and 11 for legacy integration. Those framework versions are outside Laravel security support, and Composer can block new installs of affected versions.

## Install in your project

The package is distributed through its GitHub repository during the beta. Give the host or CI read access to the repository before installing.

```bash
composer config repositories.inner-threads vcs https://github.com/huzaifaasim017/inner-threads
composer require teamkrope/inner-threads:dev-main
php artisan migrate
php artisan vendor:publish --tag=inner-threads-assets --force
```

Once the beta tag is available, install the reproducible `1.0.0-beta.1` version instead of following `dev-main`. For local development, use a Composer `path` repository pointing to your checkout.

Add the component to an authenticated Blade layout.

```blade
<x-inner-threads::widget />
```

The default uses the authenticated Eloquent model, its auth identifier and its `name` field. It treats all users in a single workspace as contactable. Apps with teams, restricted contact lists or multiple tenants should configure the [user directory](docs/integration.md) before adding the widget.

You can also embed the widget in a page panel and set its appearance per mount.

```blade
<x-inner-threads::widget
    mode="inline"
    theme="auto"
    accent="#225f85"
    label="Team chat"
/>
```

## Configuration

```bash
php artisan vendor:publish --tag=inner-threads-config
```

| Setting | Default and options |
| --- | --- |
| `routing` | Same-origin session auth and CSRF at `/inner-threads/api/v1`. Choose the prefix, middleware and independent read, write and send limits. |
| `users` / `directory` | Use the signed-in user model or configure a model, display fields, active-user filter and a custom workspace-aware directory. |
| `encryption` | Body encryption on. Choose a dedicated 32-byte key, previous keys and whether to encrypt new writes. |
| `features` | Toggle groups, search, attachments, replies, mentions, reactions, editing, delete options, receipt visibility and opt-in browser notifications. |
| `groups` | Choose the member limit, whether new members can see prior history, and whether members can leave. Groups support owners, admins and members. |
| `messages` / `search` | Tune text length, history and inbox page sizes, edit/delete windows, reactions and the recent-history window for message search. |
| `attachments` | Private Laravel filesystem. Choose a disk, path, upload count, size, MIME allowlist and raster image previews. |
| `realtime` | The widget polls out of the box. Enable private events using the host app's Laravel broadcaster and Echo, or pass your own subscriber. |
| `widget` | Floating or inline, left or right, light/dark/auto, accent, label, asset path and translations. |

### Encryption and private files

```dotenv
INNER_THREADS_ENCRYPTION_ENABLED=true
INNER_THREADS_ENCRYPTION_KEY=base64:<your-32-byte-key>
```

Generate a dedicated key with `php artisan key:generate --show` and keep a secure backup. The package uses Laravel's authenticated AES-256-CBC encryption at rest for message bodies. It falls back to `APP_KEY` when the dedicated key is unset. The server decrypts authorized messages for delivery, preview and search. Files use private storage and authorized download routes. Encryption of the underlying files and the rest of the database metadata is configured at the storage or database layer.

Changing `INNER_THREADS_ENCRYPTION_ENABLED` affects new writes. Existing encrypted rows stay readable while their keys are configured. For key rotation, set the new key and put old keys in the comma-separated `INNER_THREADS_ENCRYPTION_PREVIOUS_KEYS`. Rebuild cached config before rotating.

```bash
php artisan inner-threads:reencrypt --dry-run
php artisan inner-threads:reencrypt --force
php artisan inner-threads:reencrypt --dry-run
```

The final dry run should report zero candidates, concurrent changes and failures before you retire the old keys from the active app. Keep retired keys with backups that need them.

## Integrate or upgrade

- [Upgrade from the placeholder package](docs/development.md#upgrade-from-the-placeholder-package)
- [Host integration, realtime and widget options](docs/integration.md)
- [JSON API and request examples](docs/api.md)
- [Tests and release checklist](docs/development.md)
- [Changelog](CHANGELOG.md)

Commit the host app's Composer lockfile. After each package upgrade, run `php artisan migrate` and republish the assets with `--force` as part of the same deployment. Rebuild cached routes and config as your host normally does. Read the changelog before upgrading.

Licensed under the [MIT License](LICENSE).
