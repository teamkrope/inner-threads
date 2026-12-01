# Inner Threads JSON API v1

Base path `/inner-threads/api/v1` by default. Requests use the host app's middleware. Send `Accept: application/json`, use the host's session cookie and include `X-CSRF-TOKEN` on writes under web middleware. Endpoint details assume the default feature flags.

| Method and path | Request and response |
| --- | --- |
| `GET /bootstrap` | Returns current user, feature flags, limits, reactions and realtime settings. |
| `GET /people?q=` | Searches the host's contactable directory by name. An empty query returns an initial list. |
| `GET /search?q=` | Returns matching people, groups and recent accessible messages. `q` needs two characters. `message_scan_truncated` indicates that older history was outside the configured scan window. |
| `GET /conversations?cursor=` | Paginated inbox, total unread count and opaque `next_cursor`. |
| `POST /conversations/direct` | `{ "user_id": "42" }`. Creates or reopens a direct conversation. |
| `POST /conversations/group` | `{ "title": "Design", "user_ids": ["42", "51"] }`. Creates a group. The caller becomes its owner. |
| `GET /conversations/{id}` | Conversation summary and current members. |
| `PATCH /conversations/{id}` | Update the group title. Requires an owner or admin. |
| `DELETE /conversations/{id}` | Archive a group as its owner. Returns `204`. |
| `POST /conversations/{id}/members` | Add contactable users via `user_ids`. Requires an owner or admin. |
| `PATCH /conversations/{id}/members` | Set `user_id` and `role` to `member`, `admin` or `owner`. Transferring ownership makes the old owner an admin. |
| `DELETE /conversations/{id}/members` | Remove `user_id`, or omit it when leaving. Owners transfer ownership before leaving. |
| `PUT /conversations/{id}/preferences` | `{ "muted": true }`. Controls the current user's browser notifications for the chat. |
| `GET /conversations/{id}/messages` | Latest messages in chronological order. Use exclusive `before` or `after` IDs and optional `limit`. Returns `next_before` and `next_after` when there is another page in that direction. |
| `GET /conversations/{id}/messages/{messageId}` | A single visible message and its current reactions and receipts. |
| `POST /conversations/{id}/messages` | Send `text`, optional UUID `client_id`, optional `reply_to_id` and group `mentions` or `mention_all`. Send files as `attachments[]` with multipart form data. Returns `201`, or `200` with the original message when retrying its client ID. |
| `PATCH /conversations/{id}/messages/{messageId}` | Edit owned text within the edit window. Pass `mentions` to replace group mentions. |
| `DELETE /conversations/{id}/messages/{messageId}` | Pass `scope` as `me` or `everyone`. The latter requires ownership and the configured time window. |
| `PUT /conversations/{id}/messages/{messageId}/reaction` | Set `emoji` to a configured value, or `null` to remove the caller's reaction. |
| `PUT /conversations/{id}/receipt` | Advance `read_through`, `delivered_through` or both to a visible message ID. The cursor is monotonic and read implies delivered. |
| `GET /attachments/{attachmentId}` | Authorized download as an attachment. |
| `GET /attachments/{attachmentId}/preview` | Authorized inline preview for an enabled raster image type. |

Workspace, membership and message visibility are checked server-side. An inaccessible conversation or attachment returns `404`. A denied action in a visible conversation returns `403`. Validation failures return `422` with Laravel's field errors. Rate limits return `429`.

Example message request.

```json
{
  "text": "The review is ready.",
  "client_id": "becaf354-c98c-4f67-9f29-8f904e2edcca",
  "reply_to_id": 123
}
```

Reuse the client ID when retrying the same intended send after a timeout. Actor IDs are serialized as strings. Conversation and message IDs are integer cursors.
