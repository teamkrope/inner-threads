# Development and releases

```bash
composer install
composer test
npm ci
npm test
```

The PHP tests run through real package routes on an isolated SQLite database. They cover authentication, participant authorization, workspace restrictions, encryption and rotation, direct and group conversations, cursor pagination, send retries, replies, reactions, edits, deletion and private files. The JavaScript tests cover the browser transport, upload serialization and Echo subscription lifecycle.

## Browser smoke test

Use a disposable, local Laravel installation with this package installed through a Composer `path` repository. Generate its app key, run migrations and publish package assets using the commands in the README. Set `APP_ENV=local` and use the local app's default `App\Models\User`.

Append the following line to the throwaway app's `routes/web.php`. The fixture accepts connections from localhost in the local environment.

```php
require base_path('vendor/teamkrope/inner-threads/tests/Browser/fixture-routes.php');
```

Seed the two accounts `amina@example.test` and `bilal@example.test` with names `Amina` and `Bilal`, and the same password supplied as `INNER_THREADS_SMOKE_PASSWORD` to the test. The fixture uses the normal Laravel form login and CSRF. You can set `realtime.poll_interval_ms` to `3000` in the test app to speed up polling checks.

```bash
# In the disposable Laravel app.
php artisan serve --host=127.0.0.1 --port=8765

# In the package checkout.
npx playwright install chromium
INNER_THREADS_SMOKE_PASSWORD='your-fixture-password' npm run test:browser
```

Use `CHROME_EXECUTABLE` to select an existing Chrome installation or `INNER_THREADS_SMOKE_URL` to change the local URL. The smoke test uses desktop and mobile browser sessions against the real Laravel API.

## Upgrade a stable release

Update the Composer constraint to `^1.4`. Run `php artisan migrate` before serving the upgraded widget. The v1.4.0 migration adds private group photos and the message metadata used for group activity and `@all`. Rebuild route and config caches after the migration. If the host serves published assets, run `php artisan vendor:publish --tag=inner-threads-assets --force` to deploy the updated module bundle. Set up [contact visibility](integration.md#optional-role-based-contacts) only if the host uses role rules.

## Upgrade from the placeholder package

Fresh installs can follow the README. If an app already installed `unknown017/laravel-messages`, take a database and file backup and stop chat traffic during the update. Use `php artisan optimize:clear` before replacing the Composer dependency and refresh the repository URL. When upgrading, remove the old requirement and add `teamkrope/inner-threads` as part of the same Composer update.

Carry any custom settings or encryption keys from `config/unknown017-messages.php` over to `config/inner-threads.php`. Rename environment settings from `MESSAGES_*` to `INNER_THREADS_*` on your next deployment. Existing encryption and realtime variables continue to work, with the new variable names taking precedence. Keep the same workspace identifiers, user IDs, encryption keys and filesystem disks.

Run `php artisan migrate` to rename the existing tables in place to `tkit_*`. Messages, memberships and attachment paths carry over. Republish `inner-threads-assets`, switch your Blade component to `<x-inner-threads::widget />`, and update any custom integrations to the new namespaces, URLs or event names before restoring traffic. Rolling back the prefix migration restores the `inner_threads_*` table names. The earlier migration also supports returning upgraded placeholder installs to `u017_*`.

## Release checklist

1. Verify that GitHub's test workflow passes for the release commit and that migrations, route cache, config cache and asset publishing work in a fresh host app.
2. Update the changelog, lock relevant browser dependencies and write release notes for any settings or migration steps.
3. Create the GitHub release and a version tag from the verified commit. Composer uses the Git tag as the version source.
4. Install the exact version in a separate host app and commit that app's Composer lockfile. Keep future updates in dependency PRs with tests.
5. Verify the new version appears on Packagist. The browser assets are distributed with each Composer release.
