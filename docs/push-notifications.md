# Push Notifications (Firebase Cloud Messaging)

## Architecture

```
Mobile app ──POST /api/fcm-tokens──▶ FcmTokenController ─▶ FcmTokenService ─▶ user_fcm_tokens
Filament admin ─▶ PushCampaignService ─(queue)─▶ SendPushNotificationCampaign job
                                                   └─▶ FcmNotificationService ─▶ Firebase (kreait SDK)
Any feature ─▶ FcmNotificationService::sendToUser(...)
```

- `App\Services\Firebase\FcmNotificationService` is the only class that talks to FCM.
  - `sendToTopic(string $topic, PushMessage $message)`
  - `sendToTokens(iterable $tokens, PushMessage $message)`: batches of 500
  - `sendToUser(User|int $user, PushMessage $message)`
  - `sendToUsers(iterable $users, PushMessage $message)`: streams tokens with `chunkById`
  - Returns `FcmSendResult` (targets, accepted, failed, invalid tokens removed, error summary).
  - Tokens reported as invalid or unregistered are deleted automatically. Transient errors keep the token.
- `App\Services\Firebase\PushMessage` holds the title, body, data payload (values are cast to strings), and optional Android/APNs overrides.
- `App\Services\Firebase\FcmTokenService` registers and unregisters device tokens.
- `App\Services\Notifications\PushCampaignService` creates admin campaigns and runs them from the queue.

Example from any feature:

```php
use App\Services\Firebase\FcmNotificationService;
use App\Services\Firebase\PushMessage;

app(FcmNotificationService::class)->sendToUser(
    $video->user,
    PushMessage::make('Your video was approved', $video->title, ['screen' => 'video', 'video_id' => $video->id]),
);
```

"Accepted" means Firebase accepted the message. FCM does not confirm the user actually saw it.
For topics, FCM only acknowledges the message once and reports no per-device counts.

## Mobile integration

> Full Flutter guide with code samples: [PUSH_NOTIFICATIONS_MOBILE.md](PUSH_NOTIFICATIONS_MOBILE.md)

All endpoints require `Authorization: Bearer <access_token>` (Sanctum). The owner is always
the authenticated user. Any `user_id` sent in the body is ignored.

### Register or refresh a token

`POST /api/fcm-tokens`

| Field | Rules |
|---|---|
| `token` | required, string, 20-512 chars, no whitespace |
| `device_id` | optional, string, max 255. A stable per-installation ID; recommended |
| `device_type` | optional, `android` / `ios` / `web` |

```json
{ "token": "eXaMpLe...", "device_id": "3f2b9c1e-...", "device_type": "android" }
```

Response `201` (new) or `200` (existing token updated):

```json
{
  "message": "FCM token registered.",
  "data": { "id": 12, "device_id": "3f2b9c1e-...", "device_type": "android", "updated_at": "2026-12-10T12:00:00.000000Z" }
}
```

`422` on validation errors, `401` when unauthenticated.

Behaviour:
- The same token is never stored twice. If another account had it (shared device), it moves to the current user.
- When a `device_id` is sent, an older token stored for that device is replaced (token rotation).
- A user keeps at most 10 devices. The least recently used are pruned.

Call it:
1. After every successful login/registration/social login (once you have an access token).
2. In `FirebaseMessaging.onTokenRefresh` / `messaging().onTokenRefresh` while logged in.
3. On app start while logged in (cheap and idempotent; it heals any missed refresh).

Login does **not** register a token. A device may not have one yet, or the user may have denied permission.

### Unregister a token

`DELETE /api/fcm-tokens`, body `{ "token": "..." }` → `200`

```json
{ "message": "FCM token removed.", "removed": true }
```

Idempotent: a token that doesn't belong to the user returns `removed: false` and is never deleted.

`/api/logout` revokes the access token, so either call `DELETE /api/fcm-tokens` **before** logout,
or send the token with the logout request: `POST /api/logout` with `{ "fcm_token": "..." }`.

### Topics

- Every installation should `subscribeToTopic("all_users")` (configurable with `FCM_ALL_USERS_TOPIC`).
  Admin "All Users" broadcasts use this topic.
- Topics are per installation, not per account. Stay subscribed to `all_users` after logout if
  logged-out users should still get broadcasts. Otherwise unsubscribe on logout and resubscribe after login.
- For custom topics the admin sends to (e.g. `quran_lessons`), the app decides when to subscribe and unsubscribe.
  Topic names: letters, digits, `-_.~%`.

### Payload

Notifications include `notification.title`, `notification.body`, and an optional `data` map (all string
values, e.g. `{"screen": "video", "video_id": "12"}`). Use `data` for deep links.

## Admin panel

`Admin → User Management → Push Notifications`:
- A 3-step wizard (Target → Content → Review). Targets: All Users (topic), Specific User(s) (searchable multi-select
  showing each user's device count), or a Custom Topic. Optional JSON data payload, validated.
- History table with status, accepted/failed counts, and polling. The detail page shows the error summary and invalid tokens removed.
  Tokens are never shown.

## Deployment

1. `php artisan migrate`. This creates `user_fcm_tokens` and `push_notification_campaigns`.
2. `FIREBASE_CREDENTIALS` must point to a service account JSON that has the *Firebase Cloud Messaging API* enabled.
3. Run a queue worker (`QUEUE_CONNECTION=database`):
   `php artisan queue:work --timeout=600` (add `--queue=notifications,default` if `FCM_QUEUE=notifications`).
   Set the connection's `retry_after` (config/queue.php, default 90) **above** 600 so a long campaign isn't re-reserved.
   Campaigns are never retried automatically. A campaign is claimed atomically (pending → processing), so it can't run twice.
