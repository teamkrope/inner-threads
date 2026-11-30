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
require base_path('vendor/unknown017/laravel-messages/tests/Browser/fixture-routes.php');
```

Seed the two accounts `amina@example.test` and `bilal@example.test` with names `Amina` and `Bilal`, and the same password supplied as `MESSAGES_SMOKE_PASSWORD` to the test. The fixture uses the normal Laravel form login and CSRF. You can set `realtime.poll_interval_ms` to `3000` in the test app to speed up polling checks.

```bash
# In the disposable Laravel app.
php artisan serve --host=127.0.0.1 --port=8765

# In the package checkout.
npx playwright install chromium
MESSAGES_SMOKE_PASSWORD='your-fixture-password' npm run test:browser
```

Use `CHROME_EXECUTABLE` to select an existing Chrome installation or `MESSAGES_SMOKE_URL` to change the local URL. The smoke test uses desktop and mobile browser sessions against the real Laravel API.

## Beta release checklist

1. Verify that GitHub's test workflow passes for the release commit and that migrations, route cache, config cache and asset publishing work in a fresh host app.
2. Update the changelog, lock relevant browser dependencies and write release notes for any settings or migration steps.
3. Create the GitHub release and the `v1.0.0-beta.1` tag from the verified commit. Composer uses the Git tag as the version source.
4. Install the exact beta in a separate host app and commit that app's Composer lockfile. Keep future updates in dependency PRs with tests.
5. To open distribution later, make the source public and submit the Composer package to Packagist. If you also publish browser assets through npm or a CDN, publish the same versioned build and use pinned asset URLs.
