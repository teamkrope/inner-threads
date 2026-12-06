# Inner Threads JSON API v1

Base path `/inner-threads/api/v1` by default. Requests use the host app's middleware. Send `Accept: application/json`, use the host's session cookie and include `X-CSRF-TOKEN` on writes under web middleware. Endpoint details assume the default feature flags.

| Method and path | Request and response |
| --- | --- |
| `GET /bootstrap` | Returns current user, profile settings, feature flags, limits, reactions and realtime settings. |
| `PATCH /profile` | Update the current account's `theme` (`light` or `dark`) and/or `notifications_muted` (boolean) in this workspace. The response includes `user` and `profile`. Muting browser alerts preserves unread counts. |
| `POST /profile/photo` | Upload a JPEG, PNG or WebP as multipart `photo`, up to 40 KiB and 512 × 512 pixels. The widget crops and downsizes photos before uploading. Returns the current `user` and `profile`. |
| `DELETE /profile/photo` | Remove the uploaded photo and restore the host directory avatar. |
| `GET /profile/photo/{key}` | Returns the current photo for an account visible in the caller's workspace. |
| `GET /people?q=` | Searches the host's contactable directory by name. An empty query returns an initial list. With `include_groups=1`, the response also includes accessible groups by title. Group rows include `avatar_url` when a photo is available. An empty query lists active groups. |
| `GET /search?q=` | Returns matching people, groups and recent accessible messages. `q` needs two characters. `message_scan_truncated` indicates that older history was outside the configured scan window. |
| `GET /conversations?cursor=` | Paginated inbox, active-inbox unread total and opaque `next_cursor`. Use `unread=1` for unread active chats or `archived=1` for archived chats. Keep the filter on subsequent pages. |
| `POST /conversations/direct` | `{ "user_id": "42" }`. Creates or reopens a direct conversation. |
| `GET /conversations/direct?user_id=42` | Returns the existing direct conversation for a contactable user, including archived chats, or `{"conversation":null}`. |
| `POST /conversations/group` | `{ "title": "Design", "user_ids": ["42", "51"] }`. Creates a group with a title of up to 70 characters. The caller becomes its owner. |
| `GET /conversations/{id}` | Conversation summary and current members. |
| `PATCH /conversations/{id}` | Update the group title, up to 70 characters. Requires an owner or admin. |
| `POST /conversations/{id}/photo` | Upload a group photo as multipart `photo`. Uses the profile photo limits and requires an owner or admin. Returns the updated conversation. |
| `DELETE /conversations/{id}/photo` | Remove the group photo as an owner or admin. Returns the updated conversation. |
| `GET /conversations/{id}/photo/{key}` | Retrieve the current group photo as a member of that conversation. |
| `DELETE /conversations/{id}` | Close a group for all members as its owner. Returns `204`. |
| `POST /conversations/{id}/members` | Add contactable users via `user_ids`. Requires an owner or admin. |
| `PATCH /conversations/{id}/members` | Set `user_id` and `role` to `member`, `admin` or `owner`. Transferring ownership makes the old owner an admin. |
| `DELETE /conversations/{id}/members` | Remove `user_id`, or omit it when leaving. Owners transfer ownership before leaving. |
| `PUT /conversations/{id}/preferences` | `{ "muted": true }`. Controls the current user's browser notifications for the chat. |
| `PUT /conversations/{id}/archive` | `{ "archived": true }` archives a direct or group chat for the current user. Send `false` to restore it. Returns `204`. |
| `GET /conversations/{id}/messages` | Latest messages in chronological order. Use exclusive `before` or `after` IDs and optional `limit`. Returns `next_before` and `next_after` when there is another page in that direction. |
| `GET /conversations/{id}/messages/{messageId}` | A single visible message and its current reactions and receipts. |
| `POST /conversations/{id}/link-preview` | Look up a draft preview for an eligible public HTTP or HTTPS `url`. Returns `preview` with title, description, and an optional authorized thumbnail URL, or `null` if unavailable. |
| `POST /conversations/{id}/messages` | Send `text`, optional UUID `client_id`, optional `reply_to_id` and group `mentions` or `mention_all`. Include a matching URL in `link_preview_url` to send a draft preview with the message. Send files as `attachments[]`, or a standalone recording as `voice_message`, with multipart form data. Supply `attachment_count` before file parts to reject incomplete uploads. Set `split_attachments=1` to send a media gallery and any documents as separate messages in one request. The response includes the primary `message` and, when splitting is requested, all resulting `messages` in order. Returns `201`, or `200` when retrying with the same client ID. |
| `PATCH /conversations/{id}/messages/{messageId}` | Edit owned text within the edit window. Pass `mentions` or `mention_all` to replace group mentions. Omit both to preserve them. |
| `DELETE /conversations/{id}/messages/{messageId}` | Pass `scope` as `me` or `everyone`. The latter requires ownership and the configured time window. |
| `GET /conversations/{id}/messages/{messageId}/reactions` | List actors on a visible message with `id`, `name`, `avatar_url`, `emoji`, and `is_me`. |
| `PUT /conversations/{id}/messages/{messageId}/reaction` | Set `emoji` to a configured value, or `null` to remove the caller's reaction. |
| `PUT /conversations/delivery` | Acknowledge up to 60 `message_ids` from `pending_delivery` in one request. Advances delivery for eligible incoming messages and returns `204`. |
| `PUT /conversations/{id}/receipt` | Advance `read_through`, `delivered_through` or both to a visible message ID. The cursor is monotonic and read implies delivered. Read updates also return the chat's remaining `unread_count`. |
| `GET /attachments/{attachmentId}` | Authorized download as an attachment. |
| `GET /attachments/{attachmentId}/preview` | Authorized inline image preview, video playback, or voice playback. Video and voice playback support byte ranges. |

On the first active, unfiltered inbox page, send `include_self=1` to get a separate `self_conversation` object, including when the private self-chat is empty. Use your own actor ID to open that conversation through the direct endpoint.

On an inbox's first page, `sync_unread=1` returns a sparse `unread_counts` map for its scope. Use it to refresh badges on already loaded pages. On the first active page, `notifications=1` establishes a `notification_cursor`. Send that starting cursor as `notifications_after` on later requests to get eligible unread message IDs per conversation. Use the IDs to avoid replaying browser alerts.

With receipts enabled, `sync_delivery=1` on an inbox's first page returns a `pending_delivery` list containing the newest undelivered incoming message ID per conversation in that scope. Acknowledge it once the client receives it. Reading a conversation remains a separate update.

Message responses include `mention_all`. Older messages can return `null` when no flag was stored. Group history includes activity entries with a `group_event` type and display text. These entries follow the same history rules as messages and are informational. They leave unread counts and receipts to regular messages.

Voice uploads can include `voice_duration_ms` and up to 32 `voice_waveform[]` peaks from 0 to 100. Voice attachments return these as `audio_duration_ms` and `audio_waveform`. These fields are optional for older clients and recordings.

Inbox previews identify voice notes with `latest.is_voice` and include `latest.voice_duration_ms` when recorded. Use these fields to distinguish a voice note from ordinary text with the same wording.

Sent messages expose the saved card as `link_preview`. On edit, send `link_preview_url: null` to remove the card. When the field is omitted, the existing preview stays as long as its URL is still in the edited text.

Workspace, membership and message visibility are checked server-side. An inaccessible conversation or attachment returns `404`. A denied action in a visible conversation returns `403`. Validation failures return `422` with Laravel's field errors. Rate limits return `429`.

With [contact role rules](integration.md#optional-role-based-contacts) enabled, group details include `members[].can_contact`. Direct chat lookup and creation and new group invitations return `422` if the supplied user ID is outside the caller's allowed contacts.

Example message request.

```json
{
  "text": "The review is ready.",
  "client_id": "becaf354-c98c-4f67-9f29-8f904e2edcca",
  "reply_to_id": 123
}
```

Reuse the client ID when retrying the same intended send after a timeout. Actor IDs are serialized as strings. Conversation and message IDs are integer cursors.
