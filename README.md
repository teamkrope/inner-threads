# Inner Threads

Add internal direct and group messaging to a Laravel app. The package provides a Blade widget, a JSON API and a browser JavaScript client. Each app uses its own users, database, storage and broadcasting configuration.

<a href="https://threads.teamkrope.com/demo"><img src="https://threads.teamkrope.com/assets/inner-threads-intro.jpg" alt="Watch the Inner Threads demo" width="320" height="400"></a>

[Try live demo](https://threads.teamkrope.com/demo) · [Install / Quick start](https://threads.teamkrope.com/docs/quick-start/)

Laravel 12 and 13 are the supported targets for new installs. Laravel 12 requires PHP 8.2 or newer, and Laravel 13 requires PHP 8.3 or newer. The package also allows Laravel 10.48+ and 11 for legacy integration. Those framework versions are outside Laravel security support, and Composer can block new installs of affected versions.

## Install in your project

Install with Composer. If Packagist is unavailable, add the public GitHub VCS repository as shown below.

```bash
composer require "teamkrope/inner-threads:^1.4"
php artisan migrate
```

To install using GitHub directly, configure the repository before requiring the package.

```bash
composer config repositories.inner-threads vcs https://github.com/teamkrope/inner-threads
composer require "teamkrope/inner-threads:^1.4"
```

For local development, use a Composer `path` repository pointing to your checkout.

Add the component to an authenticated Blade layout.

```blade
<x-inner-threads::widget />
```

The widget serves its bundled CSS and JavaScript by default. The default uses the authenticated Eloquent model, its auth identifier and its `name` field. It treats all users in a single workspace as contactable. Apps with teams, restricted contact lists or multiple tenants should configure the [user directory](docs/integration.md) before adding the widget.

You can also embed the widget in a page panel and set its appearance per mount.

```blade
<x-inner-threads::widget
    mode="inline"
    theme="auto"
    accent="#225f85"
    label="Team chat"
/>
```

### Use your own Messages button

You can open the floating inbox from your navigation and show the unread badge there without writing JavaScript.

```blade
@auth
    <button type="button" data-inner-threads-trigger="staff-chat">
        Messages <span class="nav-badge" data-inner-threads-unread hidden></span>
    </button>

    <x-inner-threads::widget id="staff-chat" :show-launcher="false" />
@endauth
```

Use the same widget ID in both places. The package updates the optional badge while the panel is closed. Style the button and badge in your application. See [custom launchers](docs/integration.md#custom-launchers-and-unread-badges) for the JavaScript and configuration options.

## Configuration

```bash
php artisan vendor:publish --tag=inner-threads-config
```

| Setting | Default and options |
| --- | --- |
| `routing` | Same-origin session auth and CSRF at `/inner-threads/api/v1`. Choose the prefix, middleware and independent read, write and send limits. |
| `users` / `directory` | Use the signed-in user model or configure a model, display fields, active-user filter and a custom workspace-aware directory. |
| `visibility` | Optional contact rules for roles already defined in your app. Disabled by default. |
| `encryption` | Body encryption on. Choose a dedicated 32-byte key, previous keys and whether to encrypt new writes. |
| `features` | Toggle groups, user search, opt-in message and group search, attachments, voice messages, replies, mentions, reactions, editing, delete options, receipt visibility and opt-in browser notifications. |
| `groups` | Choose the member limit, whether new members can see prior history, and whether members can leave. Groups support owners, admins and members. |
| `messages` / `search` | Tune text length, history and inbox page sizes, edit/delete windows, reactions and the recent-history window for message search. |
| `attachments` | Private Laravel filesystem. Defaults to 50 files per send and 2 GiB per file. Configure `max_files`, `max_kilobytes`, storage and previews. An optional MIME allowlist can restrict file types. |
| `voice.max_seconds` | Maximum recording time in the widget. Defaults to 120 seconds. |
| `realtime` | The widget polls out of the box. Enable private events using the host app's Laravel broadcaster and Echo, or pass your own subscriber. |
| `widget` | Layout, theme, accent, asset source and translations. Set `widget.brand` to change the title or `widget.show_watermark` to `false` to hide the logo. |

### Your profile

Open **Your profile** from the inbox menu to change your photo, mute browser alerts across chats, or choose a light or dark widget theme. These choices are stored per account and workspace. Browser notification permission is granted per device.

### Static or CDN assets

For self-hosted assets, set `widget.serve_assets` to `false` and run `php artisan vendor:publish --tag=inner-threads-assets --force`. To use a separate origin, publish the CSS and JavaScript modules together and pass their directory URL as the `assets` Blade property.

### Encryption and private files

```dotenv
INNER_THREADS_ENCRYPTION_ENABLED=true
INNER_THREADS_ENCRYPTION_KEY=base64:<your-32-byte-key>
```

Generate a dedicated key with `php artisan key:generate --show` and keep a secure backup. The package uses Laravel's authenticated AES-256-CBC encryption at rest for message bodies. It falls back to `APP_KEY` when the dedicated key is unset. The server decrypts authorized messages for delivery, preview and search. Files use private storage and authorized download routes. Encryption of the underlying files and the rest of the database metadata is configured at the storage or database layer.

Uploads use one multipart request per send. The widget places media and documents in separate messages when both are part of that send. Configure PHP's `max_file_uploads` and `upload_max_filesize` to cover the application limits. Configure `post_max_size` and any web server or proxy body limit to cover the total size of the files and multipart overhead. A batch containing fifty 2 GiB files needs capacity for over 100 GiB of request data. Use a 64-bit PHP build and allow sufficient upload time and temporary and private storage. Existing values in a published `config/inner-threads.php` continue to override package defaults.

Changing `INNER_THREADS_ENCRYPTION_ENABLED` affects new writes. Existing encrypted rows stay readable while their keys are configured. For key rotation, set the new key and put old keys in the comma-separated `INNER_THREADS_ENCRYPTION_PREVIOUS_KEYS`. Rebuild cached config before rotating.

```bash
php artisan inner-threads:reencrypt --dry-run
php artisan inner-threads:reencrypt --force
php artisan inner-threads:reencrypt --dry-run
```

The final dry run should report zero candidates, concurrent changes and failures before you retire the old keys from the active app. Keep retired keys with backups that need them.

## Integrate or upgrade

- [Upgrade a stable release](docs/development.md#upgrade-a-stable-release)
- [Upgrade from the placeholder package](docs/development.md#upgrade-from-the-placeholder-package)
- [Host integration, realtime and widget options](docs/integration.md)
- [JSON API and request examples](docs/api.md)
- [Tests and release checklist](docs/development.md)
- [Changelog](CHANGELOG.md)

Commit the host app's Composer lockfile. After each package upgrade, run `php artisan migrate` and republish the assets with `--force` as part of the same deployment. Rebuild cached routes and config as your host normally does. Read the changelog before upgrading.

## Repair or uninstall

Use `php artisan inner-threads:doctor` to check migrations, package routes, encryption configuration and the private attachment disk. Use `composer reinstall teamkrope/inner-threads` to replace installed package files at the existing version.

To retain history, detach the widget and app integrations, clear the relevant Laravel caches, then run `composer remove teamkrope/inner-threads`. Keep the package tables, migration records, private files, workspace and user identifiers, and encryption keys for a later reinstall.

For permanent deletion, back up the data, disable the package and stop writes. Preview the impact with `php artisan inner-threads:purge`, then run it with `--execute` and confirm. Purge applies to all workspaces on the selected database connection. The package must still be installed. Remove the Composer dependency once the purge completes.

Licensed under the [MIT License](LICENSE).
