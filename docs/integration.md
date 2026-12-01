# Host integration

## User identity and workspaces

The package uses Laravel's authenticated user. Use `web` and `auth` for a session-based Blade app, or provide middleware for the host guard. For a non-default guard pass the authenticated check through to the Blade component, for example `<x-inner-threads::widget :authenticated="auth('staff')->check()" />`.

User identifiers are strings of 1–96 printable ASCII characters without spaces, including numeric IDs, UUIDs and ULIDs. The package encodes identifiers losslessly in its own tables and leaves your application's user schema alone. Preserve the identifier mapping and workspace string across deployments.

A restricted app should configure `directory` with a class implementing `TeamKrope\InnerThreads\Contracts\UserDirectory`. The Eloquent default can be extended when the host uses an Eloquent user model.

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\EloquentDirectory;

final class CompanyChatDirectory extends EloquentDirectory
{
    public function workspace(Request $request, Authenticatable $viewer): string
    {
        return 'company:'.$viewer->company_id;
    }

    protected function visibleUsers(Context $context): Builder
    {
        return parent::visibleUsers($context)
            ->where('company_id', $context->viewer->company_id);
    }
}
```

In `config/inner-threads.php` set `'directory' => CompanyChatDirectory::class`. In a workspace-switching app, derive the workspace from the host's authorized server-side context for both API and broadcast authorization requests. Search and profile lookups control discovery and invitations. Existing conversations remain accessible to their members within the workspace. If your app needs contact revocation to affect existing conversations, use workspace separation or manage the relevant membership from the host integration. User deletion, data retention and backups are the host's responsibility. Contact identifiers must stay unique and must never be reused for a different person.

## Realtime

Polling runs by default, including when Echo is absent. Set `INNER_THREADS_REALTIME_ENABLED=true` once Laravel broadcasting and private channel auth work in your host. The package registers a private channel for each workspace and actor. In Laravel Echo, the event name is `.inner-threads.changed`. The browser receives an invalidation signal with a conversation ID and optional message ID, then reads through the authorized HTTP API. Use the same workspace middleware and guard for both `/broadcasting/auth` and the Inner Threads routes. Configure `realtime.guards` for a non-default guard. Set a distinct `INNER_THREADS_REALTIME_NAMESPACE` if multiple apps share a broadcaster and also share an `APP_KEY`.

Expose your initialized Echo instance as `window.Echo` before auto-mounting. Alternatively, pass a `subscribe` function into the exported browser mount. It receives `{ channel, event, onSignal, onStatus }` and returns an unsubscribe function. A subscription that reports healthy uses the longer heartbeat interval. Every interval is configurable. For a push notification when the page is closed, add your own host-managed push integration.

## Browser mount and theme

The widget CSS and JavaScript are framework-independent ESM assets published from Composer. To mount manually, load the stylesheet, import the module from the published directory, and provide an API URL.

```html
<link rel="stylesheet" href="/vendor/inner-threads/inner-threads.css">
<div id="team-chat"></div>
<script type="module" src="/assets/mount-team-chat.js"></script>
```

```js
import { mountInnerThreads } from '/vendor/inner-threads/widget.js';

const messages = mountInnerThreads(document.querySelector('#team-chat'), {
    api: '/inner-threads/api/v1',
    mode: 'floating',
    side: 'left',
    theme: 'auto',
    accent: '#225f85',
    label: 'Team chat',
    enterToSend: true,
    csrf: () => document.querySelector('meta[name="csrf-token"]').content,
});

// A host navigation item can open the widget with an optional conversation ID.
await messages.open();
```

The handle also has `close()`, `refresh()` and `destroy()`. Call `destroy()` when a single-page router removes a manually mounted widget. A host element can dispatch `inner-threads:open` on the widget root with `detail.conversationId`. Manual mounts accept `locale`, `strings`, a custom `client` or transport settings via `transport`. The Blade component accepts `assets` and `api` overrides. Serve JS with a module-compatible content type and include the origins in your site's CSP.

To override labels and server previews, publish the translation files with `php artisan vendor:publish --tag=inner-threads-lang` and add a locale. To style the widget from the host, set CSS variables on its root such as `--inner-threads-width`, `--inner-threads-height`, `--inner-threads-offset`, `--inner-threads-z` and `--inner-threads-accent`. Keep the accent readable with white text on action buttons.

## Data and retention

The migrations leave six `tkit_*` tables in the host's default database. Existing `inner_threads_*` tables are renamed in place. Fresh installs start empty. The package does not read legacy portal-specific tables. Use the host's database and file backup systems, and avoid deleting the storage volume on deploy. The provided migrations use scalar IDs, composite indexes and JSON supported by Laravel's MySQL, PostgreSQL and SQLite drivers.

When a group is archived, its records and files are retained and its API access is closed. Deleting a message for everyone clears its body, attachment records, mentions and reactions while keeping a tombstone for continuity. The attachment file is removed after the transaction commits. Host monitoring should track storage deletion errors, and hosts using external backups or object versioning should apply their own retention rules there.

Message text is stored encrypted by default and travels through the app's HTTP API. Use HTTPS in production. Search decrypts a bounded recent set of messages the requesting user can already open. For a larger history, choose an appropriate bound or provide a separate authorized search integration.
