# Push Notifications: Mobile Integration Guide

This guide is for the **Flutter app** team. It covers what the app must do so the backend can deliver
push notifications through Firebase Cloud Messaging (FCM).

> Backend architecture and deployment: [push-notifications.md](push-notifications.md)

---

## 1. How it works

```
┌──────────── Mobile app ────────────┐            ┌──────── Backend ────────┐
│ 1. Get FCM token from Firebase     │──POST────▶ │ /api/fcm-tokens         │ saves token for the
│ 2. Subscribe to topic "all_users"  │            │                         │ logged-in user
│                                    │            │                         │
│ 3. Receive notification ◀──────────┼── FCM ◀────│ Admin panel / app events│
│ 4. On logout: DELETE token, then   │──DELETE──▶ │ /api/fcm-tokens         │
│    call /api/logout                │            │                         │
└────────────────────────────────────┘            └─────────────────────────┘
```

The backend sends notifications in two ways:

| Target | How it reaches the device | What the app must do |
|--------|---------------------------|----------------------|
| **All users** (broadcasts) | FCM topic `all_users` | Subscribe to the topic |
| **Specific users** (personal) | The user's registered FCM tokens | Register the token with the API |
| **Custom topic** (e.g. `quran_lessons`) | FCM topic | Subscribe when the user opts in |

Both paths are needed. A device that only subscribes to the topic gets broadcasts but not personal
notifications. A device that only registers its token gets personal notifications but not broadcasts.

---

## 2. Prerequisites

### Firebase project
- The app must use the **same Firebase project** as the backend (the one used for social login).
- **iOS:** upload an APNs Authentication Key (`.p8`) in Firebase Console → Project settings → Cloud Messaging.
  Enable the *Push Notifications* and *Background Modes → Remote notifications* capabilities in Xcode.
- **Android 13+:** the `POST_NOTIFICATIONS` runtime permission is required (requested by `requestPermission()`).

### Packages

```yaml
dependencies:
  firebase_core: ^3.0.0
  firebase_messaging: ^15.0.0
  flutter_local_notifications: ^17.0.0   # show notifications while the app is in the foreground
  shared_preferences: ^2.0.0             # persist the device_id
  uuid: ^4.0.0
```

### Android notification channel
The backend does not set an Android channel. Declare a default channel so notifications don't fall into
the generic "Miscellaneous" channel:

```xml
<!-- android/app/src/main/AndroidManifest.xml, inside <application> -->
<meta-data
    android:name="com.google.firebase.messaging.default_notification_channel_id"
    android:value="general" />
```

Create the `general` channel at startup with `flutter_local_notifications` (importance: high).

---

## 3. API reference

Base URL: `https://<your-domain>/api`

All endpoints require the Sanctum access token:

```
Authorization: Bearer <access_token>
Accept: application/json
Content-Type: application/json
```

The token always belongs to the **authenticated user**. The backend ignores any `user_id` in the body.

### 3.1 Register / refresh token

```http
POST /api/fcm-tokens
```

| Field | Type | Required | Rules |
|-------|------|----------|-------|
| `token` | string | yes | FCM registration token, 20 to 512 characters, no spaces |
| `device_id` | string | recommended | Stable ID of this app installation, max 255 |
| `device_type` | string | recommended | `android`, `ios` or `web` |

```json
{
  "token": "dXNlcl9mY21fdG9rZW5fZXhhbXBsZQ...",
  "device_id": "3f2b9c1e-8a6d-4f0e-9b7a-1c2d3e4f5a6b",
  "device_type": "android"
}
```

**`201 Created`**: new token stored.
**`200 OK`**: token already known, so it was updated (same body, message `"FCM token updated."`).

```json
{
  "message": "FCM token registered.",
  "data": {
    "id": 12,
    "device_id": "3f2b9c1e-8a6d-4f0e-9b7a-1c2d3e4f5a6b",
    "device_type": "android",
    "updated_at": "2026-12-10T12:00:00.000000Z"
  }
}
```

The endpoint is **idempotent**. Calling it again with the same token is safe and cheap.

What the backend does:
- **Same token sent twice:** stored once.
- **Same `device_id` with a new token** (Firebase rotated it): the old token is replaced.
- **Token previously registered by another account** (shared phone, account switch): it moves to the current user.
- **More than 10 devices on one account:** the least recently used are removed.

### 3.2 Unregister token

```http
DELETE /api/fcm-tokens
```

```json
{ "token": "dXNlcl9mY21fdG9rZW5fZXhhbXBsZQ..." }
```

**`200 OK`**

```json
{ "message": "FCM token removed.", "removed": true }
```

`removed: false` means the token wasn't registered for this user. Treat it as success.

### 3.3 Logout (existing endpoint, new optional field)

```http
POST /api/logout
```

```json
{ "fcm_token": "dXNlcl9mY21fdG9rZW5fZXhhbXBsZQ..." }
```

`fcm_token` is optional. When it's sent, this device's token is removed in the same request.
**Use it.** It's the simplest way to make sure a logged-out device stops getting personal notifications.

### 3.4 Errors

| Status | Meaning | App action |
|--------|---------|------------|
| `401` | Missing or expired access token | Refresh via `/api/refresh-token`, then retry once |
| `422` | Validation error | Log it; don't retry with the same payload |
| `429` | Rate limited | Retry later (e.g. next app start) |
| `5xx` | Server error | Retry with backoff; never block the UI |

`422` body:

```json
{
  "message": "The token field is required.",
  "errors": { "token": ["The token field is required."] }
}
```

Token registration must **never block login or app startup**. Fire and forget, and retry on the next launch.

---

## 4. When to call what

| Event | Action |
|-------|--------|
| App first launch (any user state) | `subscribeToTopic('all_users')` |
| Login / register (OTP verified) / social login succeeded | `POST /api/fcm-tokens` |
| App start while logged in | `POST /api/fcm-tokens` (heals missed refreshes) |
| `onTokenRefresh` fires while logged in | `POST /api/fcm-tokens` with the new token |
| Notification permission granted later | `POST /api/fcm-tokens` |
| Logout | `POST /api/logout` with `fcm_token` (or `DELETE /api/fcm-tokens` **before** logout) |
| Account deleted | Nothing; the backend deletes tokens with the user |

Important:
- **A successful login doesn't mean the device has a token.** The user may have denied permission, or
  Firebase may not have issued one yet. Only call the API when `getToken()` returns a non-null value.
- **Logout order matters.** `/api/logout` revokes the access token, so a `DELETE /api/fcm-tokens`
  sent after it fails with `401`.
- **Topics are per installation, not per user.** Keep the `all_users` subscription after logout if
  logged-out users should still get broadcasts (recommended). Don't resubscribe on every login.

---

## 5. Flutter implementation

### 5.1 Stable device ID

```dart
import 'package:shared_preferences/shared_preferences.dart';
import 'package:uuid/uuid.dart';

class DeviceIdProvider {
  static const _key = 'device_id';

  static Future<String> get() async {
    final prefs = await SharedPreferences.getInstance();
    var id = prefs.getString(_key);
    if (id == null) {
      id = const Uuid().v4();
      await prefs.setString(_key, id);
    }
    return id;
  }
}
```

The ID should survive app restarts but not reinstalls. A reinstall gets a new FCM token anyway.

### 5.2 Push service

The example uses `dio`; adapt it to the app's API client (it must attach the bearer token and handle the
`401` → refresh flow like the other calls).

```dart
import 'dart:io';
import 'package:dio/dio.dart';
import 'package:firebase_messaging/firebase_messaging.dart';

class PushNotificationService {
  PushNotificationService(this._dio);

  final Dio _dio;
  final _messaging = FirebaseMessaging.instance;
  static const allUsersTopic = 'all_users';

  /// Call once at app startup, after Firebase.initializeApp().
  Future<void> init({required bool isLoggedIn}) async {
    await _messaging.requestPermission(alert: true, badge: true, sound: true);

    // iOS: show notifications while the app is in the foreground.
    await _messaging.setForegroundNotificationPresentationOptions(
      alert: true, badge: true, sound: true,
    );

    await _messaging.subscribeToTopic(allUsersTopic);

    _messaging.onTokenRefresh.listen((token) {
      if (_isLoggedIn) _register(token);
    });

    _isLoggedIn = isLoggedIn;
    if (isLoggedIn) await registerCurrentToken();
  }

  bool _isLoggedIn = false;

  /// Call after every successful login, registration or social login.
  Future<void> onLoggedIn() async {
    _isLoggedIn = true;
    await registerCurrentToken();
  }

  Future<void> registerCurrentToken() async {
    final token = await _messaging.getToken();
    if (token != null) await _register(token);
  }

  /// Returns the current token so it can be sent with /api/logout.
  Future<String?> currentToken() => _messaging.getToken();

  void onLoggedOut() => _isLoggedIn = false;

  Future<void> _register(String token) async {
    try {
      await _dio.post('/api/fcm-tokens', data: {
        'token': token,
        'device_id': await DeviceIdProvider.get(),
        'device_type': Platform.isIOS ? 'ios' : 'android',
      });
    } catch (_) {
      // Never block the user. It is retried on next app start.
    }
  }
}
```

### 5.3 Logout

```dart
Future<void> logout() async {
  final fcmToken = await pushService.currentToken();

  await dio.post('/api/logout', data: {
    if (fcmToken != null) 'fcm_token': fcmToken,
  });

  pushService.onLoggedOut();
  // clear stored access/refresh tokens, navigate to login...
}
```

### 5.4 Receiving notifications

| App state | Who shows the notification | How to handle the tap |
|-----------|---------------------------|-----------------------|
| Terminated | System tray (automatic) | `FirebaseMessaging.instance.getInitialMessage()` |
| Background | System tray (automatic) | `FirebaseMessaging.onMessageOpenedApp` |
| Foreground | **Nothing on Android** (iOS uses the presentation options above) | `FirebaseMessaging.onMessage` → show with `flutter_local_notifications` |

```dart
void setupNotificationHandlers() {
  // Foreground: Android does not display it by itself.
  FirebaseMessaging.onMessage.listen((message) {
    final n = message.notification;
    if (n != null && Platform.isAndroid) {
      localNotifications.show(
        message.hashCode,
        n.title,
        n.body,
        const NotificationDetails(
          android: AndroidNotificationDetails('general', 'General',
              importance: Importance.high, priority: Priority.high),
        ),
        payload: jsonEncode(message.data),
      );
    }
  });

  // Tapped while app in background.
  FirebaseMessaging.onMessageOpenedApp.listen((m) => openFromPush(m.data));

  // Tapped while app was terminated.
  FirebaseMessaging.instance.getInitialMessage().then((m) {
    if (m != null) openFromPush(m.data);
  });
}
```

---

## 6. Notification payload

Every notification sent by the backend looks like this:

```json
{
  "notification": {
    "title": "New lesson available",
    "body": "Tafsir of Surat Al-Kahf, part 3"
  },
  "data": {
    "screen": "lesson",
    "lesson_id": "42"
  }
}
```

- `notification.title` and `notification.body` are always present.
- `data` is **optional**. Admins enter it as JSON in the dashboard. Backend features may also set it.
- **All `data` values are strings.** Parse numbers yourself: `int.tryParse(data['lesson_id'] ?? '')`.
  Booleans arrive as `"true"` / `"false"`. Nested objects arrive as JSON strings.
- Sound is the default and priority is high on both platforms.

### Suggested deep-link convention

Agree with the admin team on a `screen` key. Ignore unknown screens; just open the app.

| `screen` | Extra keys | Opens |
|----------|-----------|-------|
| `video` | `video_id` | Video details |
| `lesson` | `lesson_id` | Lesson player |
| `subject` | `subject_id` | Subject page |
| `podcast` | `podcast_id` | Podcast player |
| `notifications` | none | In-app notifications list |
| missing / unknown | none | Home |

```dart
void openFromPush(Map<String, dynamic> data) {
  final id = int.tryParse(data['video_id'] ?? data['lesson_id'] ?? data['subject_id'] ?? data['podcast_id'] ?? '');
  switch (data['screen']) {
    case 'video':    if (id != null) router.push('/videos/$id'); break;
    case 'lesson':   if (id != null) router.push('/lessons/$id'); break;
    case 'subject':  if (id != null) router.push('/subjects/$id'); break;
    case 'podcast':  if (id != null) router.push('/podcasts/$id'); break;
    case 'notifications': router.push('/notifications'); break;
    default: break; // stay on home
  }
}
```

> Push notifications and the in-app notification list (`GET /api/notifications`) are separate systems.
> A push does not create an entry in that list.

---

## 7. Testing

1. Log in on a device and check the app sends `POST /api/fcm-tokens` (expect `201`, then `200` on the next launch).
2. In the admin dashboard → **User Management → Push Notifications → Send push notification**:
   - **Specific User(s):** pick your test account. The picker shows the device count, which should be ≥ 1.
   - **All Users:** checks the `all_users` topic subscription.
3. Test the app in all three states: foreground, background, terminated. Test taps with a `data` payload.
4. Log out, then send to that user again. The campaign should fail with
   *"None of the selected users has a registered device"* (if it was their only device).
5. The campaign details page shows accepted/failed counts and errors.

The backend only queues the notification. If it stays **Pending**, the queue worker isn't running (backend issue).

---

## 8. Checklist

- [ ] Same Firebase project as the backend; APNs key uploaded for iOS
- [ ] Notification permission requested (Android 13+ and iOS)
- [ ] `subscribeToTopic('all_users')` on first launch
- [ ] `POST /api/fcm-tokens` after login, register (OTP), social login, and on app start when logged in
- [ ] `onTokenRefresh` → `POST /api/fcm-tokens`
- [ ] Persistent `device_id` and correct `device_type` sent
- [ ] Logout sends `fcm_token` (or deletes the token **before** logout)
- [ ] Foreground notifications shown on Android via `flutter_local_notifications`
- [ ] Taps handled from background (`onMessageOpenedApp`) and terminated (`getInitialMessage`) states
- [ ] `data` values parsed as strings; unknown `screen` values ignored
- [ ] Token API failures never block login or app startup
