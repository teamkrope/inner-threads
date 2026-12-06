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

In `config/inner-threads.php` set `'directory' => CompanyChatDirectory::class`. In a workspace-switching app, derive the workspace from the host's authorized server-side context for both API and broadcast authorization requests. Search and profile lookups control discovery and invitations. Existing conversations remain accessible to their members within the workspace. User deletion, data retention and backups are the host's responsibility. Contact identifiers must stay unique and must never be reused for a different person.

## Optional role-based contacts

Set `visibility.enabled` to `true` and `visibility.role_resolver` to your app's implementation of `TeamKrope\InnerThreads\Contracts\ContactRoleResolver`. Its `roles(Context $context, array $userIds): array` method returns lists of existing role keys by user ID. Resolve workspace-specific roles from `$context->workspaceKey` using your app's authorized workspace. A host can return stable keys for its existing permissions if clients can name their own roles.

```php
'visibility' => [
    'enabled' => true,
    'role_resolver' => \App\Chat\ChatRoles::class,
    'rules' => [
        'super-admin' => ['*'],
        'support' => ['*'],
        'client-admin' => ['super-admin', 'client-admin', 'solicitor', 'case-worker'],
        'solicitor' => ['solicitor'],
        'case-worker' => ['solicitor', 'client-admin'],
    ],
    'shared_contacts' => ['company:42' => ['17']],
],
```

Each rule lists the roles the viewer can contact. Multiple roles combine their allowlists, and `['*']` grants access to every contact already allowed by the directory. A viewer with no matching rule can still message themselves. Use an empty rule to allow only the designated shared contacts, if any. A shared contact ID must also be eligible through the host directory in that workspace.

The same checks apply to the inbox directory, search, direct chat lookup and creation, and group invitations. An empty direct chat with a restricted contact stays out of the inbox until a message is sent. Existing conversations retain their membership rules, so a recipient can reply to a direct chat initiated by someone they could not discover. To revoke existing history access, enforce the change at the host's workspace boundary or update the conversation membership.

The stock directory supports paging. If a custom adapter needs paging, implement `PagedUserDirectory` and keep `searchPage()` and `search()` subject to the same tenant and contact restrictions. Role-filtered name search inspects up to 1,000 candidates per request. Large directories can narrow their candidate query or ask users to enter a more specific name.

## Realtime

Polling runs by default, including when Echo is absent. Set `INNER_THREADS_REALTIME_ENABLED=true` once Laravel broadcasting and private channel auth work in your host. The package registers a private channel for each workspace and actor. In Laravel Echo, the event name is `.inner-threads.changed`. The browser receives an invalidation signal with a conversation ID and optional message ID, then reads through the authorized HTTP API. Use the same workspace middleware and guard for both `/broadcasting/auth` and the Inner Threads routes. Configure `realtime.guards` for a non-default guard. Set a distinct `INNER_THREADS_REALTIME_NAMESPACE` if multiple apps share a broadcaster and also share an `APP_KEY`.

Expose your initialized Echo instance as `window.Echo` before auto-mounting. Alternatively, pass a `subscribe` function into the exported browser mount. It receives `{ channel, event, onSignal, onStatus }` and returns an unsubscribe function. A subscription that reports healthy uses the longer heartbeat interval. Every interval is configurable. For a push notification when the page is closed, add your own host-managed push integration.

The header bell lets users opt into browser notifications. It turns green when the browser has granted permission and the user has enabled notifications in the widget. Set `features.browser_notifications` to `false` to hide the bell. Toasts are for new unread messages on a background tab where the widget is running and the browser supports page notifications. Muted and archived chats stay silent. Their unread badges still update, and restoring or unmuting a chat does not replay messages received while it was quiet. The launcher and Unread filter count active chats.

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

For a manual mount with a static import, publish the assets with `php artisan vendor:publish --tag=inner-threads-assets`. Blade mounts load the bundled assets automatically.

The default title is **Inner Threads**. Set `widget.brand` in `config/inner-threads.php` to change the inbox title and launcher text. The logo in the inbox header links to the Inner Threads website in a new tab. Set `widget.show_watermark` to `false` to hide the logo. Per-widget overrides use `label` and `:show-watermark="false"` in Blade or `label` and `showWatermark: false` in JavaScript.

Pass `{ focus: false }` as the second argument to `open()` if your app opens a thread during page load. The handle also has `close()`, `refresh()` and `destroy()`. Call `destroy()` when a single-page router removes a manually mounted widget. A host element can dispatch `inner-threads:open` on the widget root with `detail.conversationId`. Manual mounts accept `locale`, `strings`, a custom `client` or transport settings via `transport`. The Blade component accepts `assets` and `api` overrides. Serve JS with a module-compatible content type and include the origins in your site's CSP.

To override labels and server previews, publish the translation files with `php artisan vendor:publish --tag=inner-threads-lang` and add a locale. To style the widget from the host, set CSS variables on its root such as `--inner-threads-width`, `--inner-threads-height`, `--inner-threads-offset`, `--inner-threads-z` and `--inner-threads-accent`. Keep the accent readable with white text on action buttons.

## Custom launchers and unread badges

```blade
@auth
    <button type="button" data-inner-threads-trigger="staff-chat">
        Messages <span class="nav-badge" data-inner-threads-unread hidden></span>
    </button>

    <x-inner-threads::widget id="staff-chat" :show-launcher="false" />
@endauth
```

Give each widget a unique ID. Any matching `button[data-inner-threads-trigger]` present when that widget mounts can open or close its floating panel. You can use the same ID on both a desktop nav button and a mobile menu button. Use the same auth guard for the button and widget. You can also keep both launchers by leaving `show-launcher` at its default. To hide the built-in launcher for all widgets, set `widget.show_launcher` to `false` in the Laravel config. Inline widgets are already open and have no floating launcher.

Style the optional badge in your app. It starts hidden, hides at zero, and shows `99+` above 99. Preserve the `hidden` attribute in custom CSS. The widget exposes the exact unread count to screen readers and restores focus to the opener when the panel closes. The badge counts unread messages across active chats, including muted chats. Archived chats retain their own unread counts. Updates use the widget's existing polling or configured realtime connection and run while the panel is closed.

For manual JavaScript mounts, pass `showLauncher: false`. Use the HTML wiring above with a manual mount, or call `chat.open()`, `chat.open(conversationId)` and `chat.close()` yourself. Listen for `inner-threads:unread` on the widget root for the first successful count and subsequent changes. The event contains `detail.count` as a number and stays on that root. `chat.getUnreadCount()` returns the latest count or `null` before it loads. For buttons rendered after the widget mounts, use this JavaScript API and remove your listener when the host component unmounts. For an older widget using static assets, update the package and republish the JS and CSS together before adding these options.

## Conversation details

Open a contact or group header to see shared links and files, and current group members. The links and documents views read the same authorized history as the timeline. Each entry shows the full message with its text and attachments, with an action to open it in the conversation. Sender-only message info displays the people who received or read the message and the time the app recorded each receipt. Receipt timestamps are available for activity recorded after the receipt events migration.

Select a group member's name or an individual mention to see their contact info. A mention of your own account opens Your profile. Select `@all` to open Group info. Use the message icon in the member list to open a direct chat, including your own private self-chat. Existing direct chats show their settings and shared items in the profile.

Group owners and admins can add, change, or remove a group photo in Group info. The timeline records group creation, name and photo changes, additions and removals, members leaving, and role changes. Activity entries follow the group's history visibility and leave unread counts to regular messages.

The composer previews the first eligible public HTTP or HTTPS link. Closing the preview keeps the link in the message and omits the card. A card can accompany photos, videos, or documents. MP4 and WebM videos can play inside the widget when `attachments.video_preview` is enabled.

Link previews default to on and use PHP cURL, DOM, and the host application's cache. The server fetches public website metadata and serves thumbnails through the same conversation access checks as messages. Set `features.link_previews` to `false` to disable these requests and cards. Run `php artisan migrate` when upgrading to add the link previews table.

Unread conversations show a badge beside their timestamp. In the Archived filter, archived chats still show their unread counts. The Unread filter, launcher count, and browser alerts cover active chats. Open an archived conversation and choose Restore to return it to the active inbox.

## Voice messages

The microphone appears in an empty composer. The waveform follows the microphone level while recording. Users can pause and resume the same note, send it directly, or finish recording to listen before sending. Sent voice messages play and seek inside the chat. Set `features.voice_messages` to `false` to disable new recordings. Existing voice messages stay playable.

Recording requires microphone permission in a secure browser context, typically HTTPS or localhost. An embedded widget also needs microphone permission delegated by its enclosing iframe. If your site has a Content Security Policy, allow your API origin for voice playback and `blob:` in `media-src` for local previews.

Recordings use the same private disk and per-file size limit as attachments. The voice message feature accepts WebM, MP4 and Ogg recordings independently of the regular attachment MIME allowlist. The widget stops recording at `voice.max_seconds` (120 by default).

## Data and retention

The migrations create the package's `tkit_*` tables in the host's default database. Existing `inner_threads_*` tables are renamed in place. Fresh installs start empty. The package does not read legacy portal-specific tables. Use the host's database and file backup systems, and avoid deleting the storage volume on deploy. The provided migrations use scalar IDs, composite indexes and JSON supported by Laravel's MySQL, PostgreSQL and SQLite drivers.

When a group owner closes a group through the conversation DELETE endpoint, its records and files are retained and its API access is closed. Deleting a message for everyone clears its body, attachment records, mentions and reactions while keeping a tombstone for continuity. The attachment file is removed after the transaction commits. Host monitoring should track storage deletion errors, and hosts using external backups or object versioning should apply their own retention rules there.

Message text is stored encrypted by default and travels through the app's HTTP API. Use HTTPS in production. With `features.message_search` enabled, search decrypts a bounded recent set of messages the requesting user can already open. For a larger history, choose an appropriate bound or provide a separate authorized search integration.
