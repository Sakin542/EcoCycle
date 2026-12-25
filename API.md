# EcoCycle API v1 Reference

Base URL (local): `http://127.0.0.1:8080/api/v1`

## Conventions

**Authentication.** Protected endpoints need `Authorization: Bearer <token>`. Tokens come
from `register`, `login` and `refresh`. They expire after 24 hours, or 7 days with
`remember: true` (`AUTH_TOKEN_TTL` / `AUTH_REMEMBER_TOKEN_TTL`). Suspended accounts get `403`
even with a valid token.

**Access levels**, marked on each endpoint below:

| Mark | Meaning |
| --- | --- |
| Public | No token |
| Token | Signed in, active account (email may be unverified) |
| Verified | Signed in, active, **email verified**; otherwise `403 "Your email address is not verified."` |
| `perm` | Also needs that permission (`a \| b` = either). Super Admin has every permission |

**CORS.** Browsers may call the API from the origins in `FRONTEND_URLS`
(default `http://localhost:5173`, `http://127.0.0.1:5173`). Auth uses the `Authorization`
header, not cookies, so requests need no credentials mode or CSRF token.

**Headers.** Send `Content-Type: application/json`. Responses are always JSON.

### Success envelope

```json
{ "success": true, "message": "Data retrieved successfully", "data": {}, "meta": null }
```

**Paginated lists** put the items in `data` and pagination in `meta`:

```json
{
  "success": true,
  "message": "Users retrieved successfully",
  "data": [ { "id": 1, "name": "..." } ],
  "meta": { "pagination": { "current_page": 1, "per_page": 15, "total": 42, "last_page": 3, "from": 1, "to": 15 } }
}
```

List query parameters: `page`, `per_page` (1–100, default 15), `sort` (a column name;
prefix `-` for descending, e.g. `-created_at`), plus the filters listed per endpoint.

### Error envelope

```json
{ "success": false, "message": "The given data was invalid.", "errors": { "email": ["The email field is required."] } }
```

`errors` appears only for validation failures (422).

| Status | Meaning |
| --- | --- |
| 200 / 201 | OK / created |
| 401 | Missing, invalid or expired token: `"Unauthenticated."` |
| 403 | Signed in but not allowed, or account suspended |
| 404 | Resource or route not found |
| 405 | HTTP method not supported on this path |
| 422 | Validation failed (see `errors`) |
| 429 | Rate limit hit; wait for `Retry-After` seconds |
| 500 | Unexpected server error (details are logged, never returned) |
| 501 | Module planned but not built yet |
| 503 | Health check: database unreachable |

**Rate limits.** 60 requests/minute per user (or per IP when signed out). `register`,
`login` and `PUT /profile/password`: 5/minute per email + IP. Verification emails and link
checks: 6/minute per user. `forgot-password` / `reset-password`: 5/minute per email + IP, and
at most one reset email per address per minute.

---

## Health

### `GET /health`

Public. Checks that the API and database are up.

`200`

```json
{ "success": true, "message": "EcoCycle API is running", "database": "connected", "version": "v1", "timestamp": "2026-12-22T20:31:29+00:00" }
```

`503`: same shape with `"success": false, "database": "disconnected"`. No connection details are exposed.

---

## Auth

### `POST /auth/register` · Public

Creates a **Resident** account, signs it in and emails a verification link.

| Field | Rules |
| --- | --- |
| `name` | required, 2-120 chars |
| `email` | required, valid, unique (case-insensitive) |
| `phone` | required, optional `+` then 7-15 digits; spaces, dashes and brackets are stripped; unique |
| `password` | required, min 8, upper- and lowercase letters and a number |
| `password_confirmation` | required, must match |
| `device_name` | optional, labels the token (e.g. "Chrome on Windows") |

A `role` field is **ignored**: public sign-up can never choose a role.

`201`

```json
{
  "success": true,
  "message": "Registration successful. Please check your email to verify your address.",
  "data": {
    "user": {
      "id": 1, "name": "Amina Rahman", "email": "amina@example.com", "phone": "+8801711000000",
      "status": "active", "role": "resident",
      "roles": [ { "slug": "resident", "name": "Resident" } ],
      "permissions": ["collections.view-own", "feedback.create", "impact.view-own", "pickups.create", "profile.manage", "rewards.view-own"],
      "email_verified": false, "email_verified_at": null,
      "last_login_at": "2026-12-23T10:00:00+00:00",
      "created_at": "2026-12-23T10:00:00+00:00", "updated_at": "2026-12-23T10:00:00+00:00"
    },
    "token": "1|Xb3...",
    "token_type": "Bearer",
    "expires_at": "2026-12-24T10:00:00+00:00"
  },
  "meta": null
}
```

Errors: `422` (validation, email or phone taken), `429`.

### `POST /auth/login` · Public

| Field | Rules |
| --- | --- |
| `email` | required |
| `password` | required |
| `remember` | optional boolean: 7-day token instead of 24-hour |
| `device_name` | optional |

`200` `"Login successful"`, same `data` shape as register. Unverified users can log in
(`user.email_verified` is `false`); verified-only routes stay closed to them.
Errors: `422` with `errors.email: ["These credentials do not match our records."]`, identical for
an unknown email and a wrong password; `403` if suspended; `429`.

### `POST /auth/logout` · Token

Revokes the current token only. `200` `"Logged out successfully"`.

### `POST /auth/logout-all` · Token

Revokes every token the user holds. `200`, `data: { "revoked_tokens": 3 }`.

### `GET /auth/user` · Token

`200` `"Authenticated user retrieved"`, `data` is the user object above (with `role`, `roles`,
`permissions`, `status`, `email_verified`). Never includes password or token data.

### `POST /auth/refresh` · Token

New token with the same lifetime; the old one stops working immediately. Expired tokens cannot
be refreshed (log in again).

### `GET /auth/tokens` · Token

Your active sessions: `[{ "id", "name", "current", "last_used_at", "expires_at", "created_at" }]`.
Token values are never returned.

### `DELETE /auth/tokens/{id}` · Token

Revokes one of your sessions. Another user's token id answers `404`.

### `POST /auth/email/verification-notification` · Token

Sends (or re-sends) the verification email. If already verified, sends nothing and answers
`200 "Your email address is already verified."` with `data.email_verified: true`.
`503` if the mail server is unreachable, `429` after 6 per minute.

### `GET /auth/email/verify/{id}/{hash}?expires=&signature=` · Public (signed)

Called by the React page `/verify-email` with the values from the emailed link
`http://localhost:5173/verify-email?id=&hash=&expires=&signature=`. No token needed.

`200` `"Email verified successfully. Welcome to EcoCycle!"` (sends the Welcome email), or
`"Your email address is already verified."` on a repeat visit.
`403` if the signature is wrong or expired (60 minutes), or the email changed since the link was sent.

### `POST /auth/forgot-password` · Public

`{ "email": "amina@example.com" }`. Always `200`
`"If an account exists for that email, a password reset link has been sent."`, whether or not
the account exists. The email links to `http://localhost:5173/reset-password?token=&email=`.

### `POST /auth/reset-password` · Public

| Field | Rules |
| --- | --- |
| `token` | required, from the email link |
| `email` | required, from the email link |
| `password` | required, strong, confirmed |
| `password_confirmation` | required |

`200` and every existing token for the account is revoked. Tokens expire after 60 minutes and
work once. `422` with `errors.email: ["This password reset link is invalid or has expired."]`
for any bad token or email (one message, so emails can't be discovered).

---

## Profile and addresses

Own profile (`/profile`, `/profile/password`), saved addresses (`/addresses`), Bangladesh
location data and reverse geocoding: see [profile-address-management.md](profile-address-management.md).
These replace STEP 04's `PATCH /auth/user` and `PUT /auth/password`.

---

## Users (administration)

All are **Verified** endpoints. Role-hierarchy rules come from `UserPolicy`.

### `GET /roles` · `roles.assign`

Every role with its level and permissions, highest first, for role-assignment screens.

### `GET /users`

Permission `users.view`. Paginated.

| Query | Values |
| --- | --- |
| `search` | matches name or email |
| `role` | role slug, e.g. `collection_agent` |
| `status` | `active` or `suspended` |
| `sort` | `name`, `email`, `created_at`, `last_login_at` (prefix `-` for desc; default `-created_at`) |

Each item is a user object (as above, without `permissions`).

### `GET /users/{id}`

Permission `users.view`. Errors: `404`.

### `PATCH /users/{id}`

Permission `users.manage`. All fields optional: `name`, `phone`, `status` (`active` | `suspended`).
Suspending a user signs them out of every device.
Errors: `403` if the target's role is not below yours, or if you change your own status; `422`.

### `PUT /users/{id}/roles`

Permission `roles.assign`. Replaces the user's roles.

```json
{ "roles": ["collection_agent"] }
```

Rules: you can only grant roles below your own (admins cannot grant `admin` or
`super_admin`), only manage users below your own role, and never change your own roles.
Super Admins may do anything except change their own roles.
Errors: `403`, `404`, `422` (unknown role slug).

---

## Waste categories and items (STEP 07)

Full reference: [waste-category-management.md](waste-category-management.md).

**Public** (no token): `GET /waste-categories`, `GET /waste-categories/{slug}`,
`GET /waste-categories/{slug}/items`, `GET /waste-items`, `GET /waste-items/{id}`. Only active
categories, and active items in active categories, are returned; anything else is `404`.

**Admin** (Verified + `waste-categories.manage`), under `/admin`:
`GET|POST /admin/waste-categories`, `GET|PUT|DELETE /admin/waste-categories/{id}`,
`PATCH /admin/waste-categories/{id}/status`, `PATCH /admin/waste-categories/{id}/restore`,
`GET|POST /admin/waste-items`, `PUT|DELETE /admin/waste-items/{id}`,
`PATCH /admin/waste-items/{id}/status`, `PATCH /admin/waste-items/{id}/restore`.
`DELETE` archives (soft delete); nothing is hard deleted through the API.

Changed from STEP 03–06: reads moved from Token to public and look categories up by **slug**,
not id; writes moved from `POST/PATCH/DELETE /waste-categories` to `/admin/waste-categories`
(updates use `PUT`); `include_inactive` is replaced by `status` on the admin list. The
`is_recyclable`, `is_biodegradable` and `is_active` response fields are still returned, now
derived from `recyclable`, `biodegradable` and `status`.

## Waste reports (STEP 08)

Full reference: [waste-reporting.md](waste-reporting.md).

**Resident** (Verified + `waste-reports.create`): `GET|POST /waste-reports`,
`GET /waste-reports/summary`, `GET|PUT|DELETE /waste-reports/{id}`,
`POST /waste-reports/{id}/images`, `DELETE /waste-reports/{id}/images/{imageId}`.
Create and photo uploads are `multipart/form-data` and rate limited. Other people's reports are `404`.

**Staff** (Verified + `waste-reports.manage`): `GET /admin/waste-reports`, `GET /admin/waste-reports/summary`,
`GET /admin/waste-reports/assignees`, `GET /admin/waste-reports/{id}`, `PATCH /admin/waste-reports/{id}/status`,
`PATCH /admin/waste-reports/{id}/priority`, `POST /admin/waste-reports/{id}/assign`, `POST /admin/waste-reports/{id}/notes`.

**Notifications** (Token): `GET /notifications` (own, `meta.unread_count`), `PATCH /notifications/{id}/read`,
`PATCH /notifications/read-all`. No longer `501`. New notifications are also pushed live over
WebSockets: see [Real-time notifications](#real-time-notifications-websockets).

---

## Dashboard

### `GET /dashboard`

Any signed-in user. Figures are computed from live data.

```json
{
  "success": true,
  "message": "Dashboard data retrieved successfully",
  "data": {
    "user": { "role": "resident", "member_since": "2026-12-22T20:31:29+00:00", "email_verified": true },
    "waste_categories": { "active": 7 }
  },
  "meta": null
}
```

Users with `dashboard.view-system` (Admin, Super Admin) also get `data.system`:

```json
"system": {
  "users": { "total": 12, "active": 11, "suspended": 1,
             "by_role": { "super_admin": 1, "admin": 1, "recycling_center_manager": 0, "collection_agent": 3, "resident": 7 } },
  "waste_categories": { "total": 7, "active": 7, "recyclable": 6 }
}
```

---

## Planned modules

These routes exist and are permission-gated now, but answer `501 Not Implemented` until each
module is built. All are **Verified** endpoints. (`/notifications` was built in STEP 08; see above.
`/collection-agents` was replaced in STEP 11 by `/admin/collectors`; `/recycling-centers` and `/recycling-records` were built in
STEP 17; see below.)

| Endpoint | Who gets through (others get 403) |
| --- | --- |
| `GET /pickup-requests` | `pickups.create` \| `pickups.view-assigned` \| `pickups.manage` (Resident, Agent, Admin) |
| `GET /feedback` | `feedback.create` \| `reports.view` (Resident, Admin) |

```json
{ "success": false, "message": "The Rewards module is not available yet. It is planned for a future release." }
```

## Report verification and cleanup (STEP 09)

Full reference: [waste-report-verification.md](waste-report-verification.md).

**Verification** (`waste-reports.verify`): `GET /admin/waste-reports/pending`,
`GET /admin/waste-reports/verification-stats`, `GET /admin/waste-reports/{id}/verification`,
`PATCH /admin/waste-reports/{id}/start-review|approve|reject|request-evidence|evidence-review`,
`GET /admin/waste-reports/{id}/duplicates`, `POST /admin/waste-reports/{id}/detect-duplicates`,
`GET /admin/waste-report-duplicates/{id}`, `PATCH /admin/waste-report-duplicates/{id}/review`.

**Cleanup staff** (`cleanups.manage`): `GET|POST /admin/cleanup-assignments`,
`GET /admin/cleanup-assignments/options`, `GET /admin/cleanup-assignments/{id}`,
`PATCH /admin/cleanup-assignments/{id}/assign`, `PATCH /admin/cleanup-assignments/{id}/review-completion`.

**Collector** (`waste-reports.handle`; own current jobs only, others `404`): `GET /cleanup-assignments`,
`GET /cleanup-assignments/{id}`, `PATCH /cleanup-assignments/{id}/status`,
`GET|POST /cleanup-assignments/{id}/evidence`, `DELETE /cleanup-assignments/{id}/evidence/{evidenceId}`,
`POST /cleanup-assignments/{id}/submit-completion`.

**Reporter**: `POST /waste-reports/{id}/additional-evidence` when more evidence was requested.

## Waste collection (STEP 10)

Full reference: [waste-collection-management.md](waste-collection-management.md).

**Resident** (`pickups.create` / `collections.view-own`; own records only): `GET /pickup-time-slots`,
`GET /pickup-time-slots/availability`, `GET|POST /collection-requests`, `GET|PUT|DELETE /collection-requests/{id}`,
`GET|POST /recurring-pickups`, `GET|PUT|DELETE /recurring-pickups/{id}`, `PATCH /recurring-pickups/{id}/pause|resume`,
`GET|POST /missed-pickups`, `GET /missed-pickups/eligible`, `GET /missed-pickups/{id}`, `GET /collection-history`, `GET /collections/{id}`.

**Collector** (`pickups.view-assigned`): `GET /collector/collections`, `GET /collector/collections/{id}`,
`PATCH /collector/collections/{id}/status`.

**Staff** (`pickups.manage`): `GET /admin/collection-requests`, `PATCH /admin/collection-requests/{id}/approve|reject`,
`PATCH /admin/collections/{id}/schedule|assign|reschedule|status`, `GET /admin/collection-scheduling/stats|calendar|options`,
`GET /admin/collection-history`, `GET|POST /admin/pickup-time-slots`, `PUT /admin/pickup-time-slots/{id}`,
`GET /admin/missed-pickups`, `PATCH /admin/missed-pickups/{id}/review|resolve`.

## Collector management (STEP 11)

Full reference: [collector-management.md](collector-management.md).

**Staff** (`pickups.manage`): `GET|POST /admin/collectors`, `GET /admin/collectors/candidates`,
`GET /admin/collectors/stats?date=`, `GET|PUT /admin/collectors/{id}`, `PATCH /admin/collectors/{id}/verification`
(`decision` `verified|rejected`, `note` required to reject), and
`PATCH /admin/collections/{collection_request}/verify-proof` (same body). `GET /admin/collection-requests` takes
`proof=pending|verified|rejected`; `GET /admin/collection-scheduling/options` takes `collection_request_id`
to leave out the resident who booked it.

**Collector** (`pickups.view-assigned`): `GET|PUT /collector/profile` (availability and emergency contact only;
`404` with "ask an administrator" when there is no profile), `GET /collector/stats?date=`,
`GET /collector/collections?scope=today|upcoming|history`, and
`POST /collector/collections/{id}/complete` (multipart: `actual_weight` required, `photo` required,
optional `actual_quantity`, `partial`, `failure_reason` (required when `partial`), `notes`, `latitude`, `longitude`).
Sending it again after staff rejected the proof resubmits it; the same photo is refused.

Each upload is checked automatically and the result is in `collection.proof_check.auto`:

```json
{ "result": "needs_review", "checked_at": "2026-12-23T13:46:07+00:00",
  "items": [
    { "key": "image", "result": "pass", "message": "A real WEBP photo." },
    { "key": "duplicate", "result": "pass", "message": "Not used as proof for any other pickup." },
    { "key": "location", "result": "pass", "message": "Taken 15 m from the pickup address." },
    { "key": "time", "result": "skipped", "message": "The photo has no capture time." },
    { "key": "ai", "result": "warn", "message": "The AI could not clearly recognise waste in the photo (best guess Paper, 37%)." }
  ] }
```

A photo already used as proof for another pickup is refused with `422` on `photo`.

## Real-time notifications (WebSockets)

Full guide: [realtime-notifications.md](realtime-notifications.md).

The Laravel Reverb server listens on `ws://127.0.0.1:8085` (Pusher protocol). Each user joins
the private channel `private-users.{id}`. To sign the join, the client calls
`POST /broadcasting/auth` (Token) with `socket_id` and `channel_name`: the answer is `200 { "auth": "…" }`
for your own channel, `403` for anyone else's, and `401` without a token.

| Event | When | Payload |
| --- | --- | --- |
| `notification.created` | A new in-app notification was saved for you | `{ "notification": { same shape as GET /notifications }, "unread_count": 4 }` |
| `notifications.read` | You read one (`ids: [12]`) or all (`ids: null`) in any tab or device | `{ "ids": [12], "unread_count": 3 }` |

`notification.data.path` is the page to open in the React app, when there is one.

## Recycling map

`GET /map/points?lat=&lng=` (Token, active account): verified, active recycling centres (`type: center`, with their own
location and `operating_status`; STEP 17) and
working smart bins (`type: bin`, with `fill_percentage`, `status` and `updated_at`). With `lat` and
`lng` every place gets `distance_km` and the list is sorted nearest first.

Bin readings are pushed live on the **public** WebSocket channel `recycling-map`, event `bin.updated`:
`{ "id": "bin-1", "fill_percentage": 88, "status": "active", "updated_at": "…" }`.

## Your rewards, waste and activity

Read-only, Verified, the signed-in user's own data only. Days and months follow Asia/Dhaka.

- `GET /rewards?direction=credit|debit&per_page=` (`rewards.view-own` | `reports.view`): `balance`,
  `earned_total`, `spent_total`, `pending`, `level` (`name`, `number`, `next_name`, `next_at`,
  `progress_percent`), `levels`, `by_type` (points per source) and `entries` (the ledger, paginated in
  `meta.pagination`). Redeeming points is not available yet. This replaced the `501` placeholder.
- `GET /my-waste?days=7|14|30&per_page=`: `totals` (`collected_kg`, `recycled_kg`, `co2_saved_kg`,
  `points_earned`), `this_month` (current, previous, `change_percent`), `by_category`, `daily`
  (`by_category` per day), `monthly` (last 6 months), `co2_factor` and `entries` (each handover).
  CO₂ is an estimate: recycled kg × `CO2_KG_PER_KG_RECYCLED` (default 1.5).
- `GET /activity?type=pickup|report|reward&page=&per_page=`: one timeline of the user's pickup steps,
  waste report updates (with the reason shown to the reporter, never staff notes) and points. Each
  entry has `type`, `title`, `detail`, `status`, `path` (the page to open) and `at`.
- `GET /impact` (`impact.view-own` | `reports.view`): `totals` (with `recycling_rate_percent` and
  `landfill_diverted_kg`), `this_month`, `equivalents` (`tree_years`, `car_km`), `monthly` (6 months),
  `by_material` (recycled kg and CO₂ per material), `community` (everyone's month: households, kg,
  CO₂ and `my_share_percent`) and the `factors` used. All CO₂ figures and equivalents are estimates
  (`CO2_KG_PER_KG_RECYCLED`, `TREE_CO2_KG_PER_YEAR`, `CAR_CO2_KG_PER_KM`).
- `GET /dashboard` now also returns `impact` (this month vs last month), `rewards` (balance and
  level) and `upcoming_pickups` (the next three booked pickups).

The general API rate limit is now 240 requests a minute per signed-in user (`API_RATE_LIMIT`).

## Vehicle management (STEP 12)

Full guide: [vehicle-management.md](vehicle-management.md). Amounts in BDT; dates in Asia/Dhaka.

**Read** (`vehicles.view` | `vehicles.manage`), under `/admin/vehicles`:
`GET /` (search, `vehicle_type`, `status`, `energy_type`, `document_state`, `maintenance_due`, `available_on` +
`pickup_time_slot_id`, `archived=with|only`, `sort`, `direction`, paginated), `GET /summary`, `GET /collector-options`,
`GET /{vehicle}` (with `documents`, `next_service`, `current_collector`, `active_work`), `GET /{vehicle}/availability?date=&pickup_time_slot_id=`,
`GET /{vehicle}/assignments`, `GET /{vehicle}/documents`, `GET /{vehicle}/documents/{document}/download` (short-lived link),
`GET /{vehicle}/maintenance`, `GET /{vehicle}/fuel-logs`, `GET /{vehicle}/usage-logs`.

**Change** (`vehicles.manage`): `POST /` (multipart with `photo`), `PUT /{vehicle}` (POST + `_method=PUT` with a photo; may return
`warnings` when capacity drops), `PATCH /{vehicle}/status` (`available` | `in_service`), `PATCH /{vehicle}/archive`, `PATCH /{vehicle}/restore`,
`PATCH /{vehicle}/retire` (`reason`), `POST /{vehicle}/assign` (`collector_id`, `notes`, `confirm`), `PATCH /{vehicle}/release`,
`POST /{vehicle}/documents`, `POST /{vehicle}/documents/{document}/renew`, `PATCH /{vehicle}/documents/{document}/archive`,
`POST /{vehicle}/maintenance`, `PATCH /{vehicle}/maintenance/{record}/start|complete|cancel`,
`POST /{vehicle}/fuel-logs`, `PATCH /{vehicle}/fuel-logs/{log}/void`, `POST /{vehicle}/usage-logs`, `PATCH /{vehicle}/usage-logs/{log}/end|void`.

**Reports** (`vehicles.reports`): `GET /admin/vehicles/cost-report?from=&to=&vehicle_id=&vehicle_type=&energy_type=` (default: this
month) and `GET /admin/vehicles/cost-report/csv` (same filters).

**Collector** (`vehicles.log-usage`), own current vehicle only: `GET /collector/vehicle`, `GET /collector/vehicle/logs`,
`POST /collector/vehicle/fuel-logs`, `PATCH /collector/vehicle/fuel-logs/{log}` (own, within 24 h), `POST /collector/vehicle/trips`,
`PATCH /collector/vehicle/trips/{log}/end`, `PATCH /collector/vehicle/trips/{log}` (own, within 24 h).

**Please confirm.** Replacing a vehicle's collector, or starting maintenance on a vehicle with upcoming work, answers `409`:

```json
{ "success": false, "message": "VEH-0002 is with Rahim since 2027-01-04. Confirm to replace.", "requires_confirmation": true,
  "details": { "current_collector": { "id": 3, "name": "Rahim", "since": "…" }, "collector_current_vehicle": null } }
```

Send the same request again with `"confirm": true`.

**Changed by STEP 12:** `GET /admin/collection-scheduling/options` and `GET /admin/cleanup-assignments/options` (new optional
`scheduled_at`) list every vehicle that is not retired, with `available`, `unavailable_reason` and `warnings`. Pickup and cleanup
assignment refuse unavailable vehicles with the same reason (`422` on `vehicle_id`).

**Live:** `vehicle.changed` (`{ vehicle_id, parts }`) on the private channels `vehicles` (needs `vehicles.view`) and `users.{id}` (the
vehicle's collector). Rate limits: `vehicle-uploads` (20 a minute, 200 an hour) and `vehicle-exports` (10 a minute).

## Collection routes (STEP 13)

Full guide: [collection-route-management.md](collection-route-management.md). Distances and times are **estimates** (straight line
× 1.3 at 20 km/h plus 6 minutes a stop), not real roads or traffic. Dates are service dates in Asia/Dhaka.

**Staff** (`routes.manage`), under `/admin/collection-routes`:
`GET /` (`date`, `from`, `to`, `status`, `collector_id`, `search`, paginated), `GET /unrouted?date=&pickup_time_slot_id=&area=` (scheduled or
assigned pickups on no active route), `POST /` (`name`, `service_date`, `pickup_time_slot_id`, `collector_id`, `vehicle_id`, `planned_start_at`,
`start_label|latitude|longitude`, `end_label|latitude|longitude`, `notes`, `collection_request_ids[]`), `GET /{route}`, `PUT /{route}` (same fields
plus `add_request_ids[]`, `remove_stop_ids[]`; draft and assigned routes only), `GET /{route}/optimize` (suggestion, not saved:
`before`, `after`, `improved`, `stop_ids`, `stops[].warnings`), `PATCH /{route}/reorder` (`stop_ids`: every stop once; in progress only pending
stops move), `PATCH /{route}/assign` (`collector_id`, `vehicle_id`), `PATCH /{route}/cancel` (`reason`), `GET /{route}/progress`,
`GET /{route}/live` (status, progress, stop statuses, `live_position` with `stale`), `GET /statistics?from=&to=&collector_id=`,
`GET /templates`, `POST /templates`, `PUT /templates/{template}`, `POST /templates/{template}/generate` (`date`; `201` with `created: true`,
or `200` with the existing route and `created: false`).

**Assignment is all or nothing.** Every pickup goes through the normal assignment checks; if any fails nothing changes and the
answer lists each one:

```json
{ "success": false, "message": "…", "errors": {
  "stops.42": ["CR-20270105-AB12CD: VEH-0007 can carry 10 kg; this slot would need about 12 kg."],
  "stops": ["1 of 2 pickups could not be assigned, so nothing was changed."] } }
```

A pickup already on another active route answers `422` on `collection_request_ids.{id}`.

**Collector** (`routes.view-assigned`; changes also need `collections.update-status`), own assigned routes only (others: `404`):
`GET /collector/routes?scope=today|upcoming|history`, `GET /collector/routes/{route}`, `PATCH /collector/routes/{route}/start` (on the
service day), `POST /collector/routes/{route}/stops/{stop}` (`action`: `on_my_way` | `arrived` | `collected` | `partial` | `skip`; collected and
partial are multipart with `actual_weight` and `photo`, partial also `failure_reason`; skip needs `reason`),
`POST /collector/routes/{route}/finish` (`reasons`: `{ "<stop id>": "…" }` for every stop not done),
`POST /collector/routes/{route}/position` (`latitude`, `longitude`, `accuracy`, `recorded_at`, `consent: true`; answers `stored: false` when
sent within 20 s of the last one), `DELETE /collector/routes/{route}/position` (stop sharing; the row is deleted).

Position rules: route in progress (`409` otherwise), at most 120 s old, accuracy ±150 m or better, inside Bangladesh (`422`).

**Resident** (`pickups.create`), own pickup only (others: `404`): `GET /collection-requests/{id}/tracking`

```json
{ "on_route": true, "status": "on_the_way", "message": "The collector is on the way.", "stops_before": 2,
  "eta_from": "2027-01-05T10:35:00+06:00", "eta_to": "2027-01-05T10:55:00+06:00",
  "last_update_at": "2027-01-05T04:31:10+00:00", "location_stale": false, "estimate": true }
```

`status`: `not_on_route`, `planned`, `on_the_way`, `arrived`, `done`, `skipped`. Never the collector's position, the route or other addresses.

**Rate limits.** `route-positions` (10 a minute) for position updates and `route-live` (30 a minute) for `/live` and `/tracking`, per user;
these endpoints are not counted in the general `api` limit. Scheduled: `ecocycle:prune-route-positions` every 15 minutes.

## Smart bins (STEP 14)

Full guide: [smart-bin-management.md](smart-bin-management.md). People enter every value (no sensors). Times in responses are ISO 8601;
dates in filters are Asia/Dhaka.

**Staff** (`smart-bins.manage`), under `/admin/smart-bins` (fixed paths before `/{bin}`; archived bins can be read and restored):
`GET /` (`search`, `status`, `condition` = normal | almost_full | full | overflowing, `bin_type`, `waste_category_id`, `area`, `needs_emptying`,
`open_problems`, `archived` = with | only, `sort`, `direction`, paginated), `GET /summary`, `GET /map` (same filters, not paginated),
`GET /nearby-check?latitude=&longitude=&ignore_id=` (bins within 20 m: `warnings`), `POST /` (multipart with `photo`; `bin_code` empty =
next free code; answers `meta.warnings` for a bin within 20 m), `GET /{bin}`, `PUT /{bin}` (POST + `_method=PUT` with a photo;
`remove_photo`), `PATCH /{bin}/status` (`active` | `inactive`), `PATCH /{bin}/archive`, `PATCH /{bin}/restore`,
`GET /{bin}/readings?from=&to=` (paginated), `GET /{bin}/readings/export?from=&to=` (CSV, formula-safe), `POST /{bin}/readings`,
`POST /{bin}/emptied`, `GET /{bin}/overflow-events`, `PATCH /{bin}/overflow-events/{event}/resolve`, `GET /{bin}/maintenance`,
`POST /{bin}/maintenance` (`type`, `scheduled_for`, `assigned_to`, `notes`), `PATCH /{bin}/maintenance/{job}/start|complete|cancel`
(complete: `cost` in BDT, `notes`; cancel: `reason`), `GET /{bin}/problem-reports`, `POST /{bin}/problem-reports`,
`GET /problem-reports` (all bins: `status`, `type`, `open`), `PATCH /problem-reports/{report}/status` (`in_progress` | `resolved` |
`rejected`, `resolution_note` required to close), `POST /problem-reports/{report}/maintenance` (same fields as a job).

**Collectors** (`smart-bins.update-level`): `GET /collector/smart-bins` (`search`, `condition`, `needs_emptying`, …),
`GET /collector/smart-bins/nearby?latitude=&longitude=&radius_km=` (nearest first, `distance_m`), `GET /collector/smart-bins/{bin}`
(with `recent_readings` and `open_problems`), `POST /collector/smart-bins/{bin}/readings`, `POST /collector/smart-bins/{bin}/emptied`,
`POST /collector/smart-bins/{bin}/problem-reports` (multipart: `type`, `description`, `photo`). Archived and inactive bins: `404`.

A reading: `{ "fill_percentage": 0–100, "recorded_at": "optional, not in the future", "note": "optional" }`. The answer:

```json
{ "bin": { "id": 4, "bin_code": "BIN-0004", "fill_percentage": 100, "condition": "overflowing", "condition_label": "Overflowing",
  "status": "full", "last_reading_at": "2027-01-04T03:00:00+00:00", "…": "…" },
  "reading": { "fill_percentage": 100, "source": "manual", "recorded_by": "Rahim", "…": "…" },
  "applied": true }
```

`applied: false` means an older reading, kept in history only. An inactive bin answers `422`, an archived one `409`. Reporting a problem
that is already open answers `200` with the existing report and `created: false` (a new one: `201`, `created: true`).

**Live:** `smart-bin.changed` (`{ bin_id, parts, bin }`, a snapshot without serial numbers, notes or costs) on the private channel
`smart-bins` (`smart-bins.manage` or `smart-bins.update-level`), once per bin after each saved change. Rate limits: `smart-bin-updates`
(30 a minute) for readings and emptied, `smart-bin-uploads` (10 a minute) for registration, edits and problem reports.

## Bin monitoring (STEP 15)

Full guide: [bin-monitoring.md](bin-monitoring.md). People and past readings only. **An estimate is never a reading.**

**Residents** (`smart-bins.report`): `GET /bins?latitude=&longitude=&radius_km=&area=` (public bins in use, never household bins;
public fields only: code, name, type, category, location, `condition`, `distance_m`; no level or history), `GET /bins/{bin}` (with
`report_types` and `my_open_report_types`), `POST /bins/{bin}/reports` (multipart: `type` = full | overflowing | damaged | blocked |
lid_broken, `note`, `photo` **required for full and overflowing**, optional `latitude` + `longitude`), `GET /bin-reports` (my reports,
paginated), `GET /bin-reports/{id}`. A report never sets the level. Answers: `201` (`people_reported`), `409` (you already reported
this open problem), `429` (10 a day, Dhaka time). Each item has `result` = waiting | confirmed | resolved | not_confirmed and
`result_note`; never other reporters' names.

**Collectors** (`smart-bins.update-level`): `GET /collector/smart-bins/quick?latitude=&longitude=` (near me, or my service area;
never updated first, then oldest update first; each bin has `freshness`, `estimate`, `waiting_reports_count`),
`POST /collector/smart-bins/{bin}/readings` now takes `client_key` (8–64 of `A-Z a-z 0-9 _ -`, one per update): sending the same key
again returns the saved reading with `duplicate: true` instead of saving twice (another bin or person: `409`).
`GET /collector/bin-reports?latitude=&longitude=` (residents' reports waiting, nearest first, no names),
`POST /collector/bin-reports/{report}/confirm` (`fill_percentage` required for full / overflowing, `note`, `latitude`, `longitude`:
must be within 200 m of the bin), `POST /collector/bin-reports/{report}/reject` (`note` required, optional `fill_percentage`),
`GET /collector/bin-inspections` (my due and overdue ones, and ones without a collector),
`POST /collector/bin-inspections/{inspection}/complete` (multipart: `fill_percentage`, `checklist[body|lid|lock|cleanliness|access|label]`
= ok | problem, `result` = good | needs_cleaning | needs_repair, `notes` required unless good, optional `photo`),
`POST /collector/bin-inspections/{inspection}/skip` (`reason`).

**Staff** (`smart-bins.manage`), filters `area`, `bin_type`, `waste_category_id` everywhere:
`GET /admin/bin-monitoring` (cards, attention list, map points, `refreshed_at`, `refresh_seconds`), `GET /admin/bin-monitoring/summary`,
`GET /admin/bin-monitoring/attention`, `GET /admin/bin-monitoring/map`,
`GET /admin/bin-reports?status=waiting|confirmed|rejected|resolved|all&type=` (with each reporter's name, note, photo and distance),
`GET /admin/bin-reports/{report}`, `POST /admin/bin-reports/{report}/confirm|reject` (as above, no location needed),
`GET /admin/bin-estimates?status=estimated|not_enough_data|not_applicable`, `GET /admin/bin-estimates/accuracy` (each estimate against
the next real reading, with `meta.summary`: `checks`, `mean_absolute_error`, `bias`, `within_10_points_percent`, `by_confidence`),
`GET /admin/bin-inspection-schedules`, `POST /admin/bin-inspection-schedules` (`smart_bin_ids[]`, or `area` and / or `bin_type`;
`every_days`, `next_due_on`, `collector_id`, `active`), `PATCH /admin/bin-inspection-schedules/{schedule}`,
`GET /admin/bin-inspections?status=due|overdue|completed|skipped|all`, `POST /admin/bin-inspections/{inspection}/complete|skip`,
`POST /admin/bin-inspections/{inspection}/cleaning` (schedules the suggested cleaning job: `scheduled_for`, `assigned_to`, `notes`).

An attention item:

```json
{ "id": 12, "bin_code": "BIN-0012", "reason": "reported_full", "fill_percentage": 45, "freshness": "up_to_date",
  "reasons": [{ "key": "reported_full", "text": "Reported full by 2 people, not confirmed" }],
  "estimate": { "state": "estimated", "label": "Estimated", "estimated_level": 53, "full_at": "2027-01-05T02:46:00+00:00",
    "confidence": "medium", "…": "…" } }
```

`reason` order: overflowing, confirmed_full, reported_full, damaged, no_recent_update, expected_full. An estimate without enough data is
`{ "state": "not_enough_data", "label": "Not enough data", "estimated_level": null, "reason": "…" }`: never a made-up number.
Bins (staff and collector resources) also carry `freshness` = up_to_date | no_recent_update | never_updated (null when not tracked)
and `update_limit_hours` (set on the bin form; default 48).

**Live:** `smart-bin.changed` on `smart-bins` (new parts `report`, `inspection`, `estimate`; the snapshot has `freshness`,
`estimate` and `waiting_reports_count`; overdue marks and changed hourly estimates are pushed too); `record.changed`
`{ topic: "bin-reports", id }` on `live.bin-reports` (staff) and on each reporter's `users.{id}`; `record.changed`
`{ topic: "public-bins", id }` on `live.public-bins` (residents, no level). Rate limit `bin-reports`: 5 a minute.

## Smart bin alerts and collection tasks (STEP 16)

Full guide: [smart-bin-alerts.md](smart-bin-alerts.md). No sensors: alerts come from real readings, overflow events, the
"no recent update" rule and problem reports. Estimates never open an alert.

**Staff** (`smart-bins.manage`):
`GET /admin/smart-bin-alerts` (`status` = unresolved (default) | open | acknowledged | resolved | all, `type`, `severity`,
`smart_bin_id`, `area`, `search`; most severe first, then oldest), `GET /admin/smart-bin-alerts/summary` (`unresolved`, `open`,
`by_severity`, `by_type`, `resolved_today`: the sidebar count), `PATCH /admin/smart-bin-alerts/{alert}/acknowledge`,
`POST /admin/smart-bin-alerts/acknowledge` (`alert_ids[]`), `PATCH /admin/smart-bin-alerts/{alert}/resolve` (`resolution_note`,
**required while the cause still exists**; the alert then does not reopen until the cause ends and comes back),
`GET | PUT /admin/smart-bin-alerts/preferences` (`preferences.{type}.in_app|email`; overflow in-app is always on).

`GET /admin/bin-collection-tasks` (`status` = active (default) | pending | approved | planned | in_progress | completed | failed
| cancelled | all, `priority`, `collector_id`, `smart_bin_id`, `date`; `meta.mode` = approve | automatic, `meta.counts`),
`GET /admin/bin-collection-tasks/options?date=&pickup_time_slot_id=` (collectors with their day load, vehicles with their
estimated load, slots, draft / assigned routes), `POST /admin/bin-collection-tasks` (`smart_bin_id`, `reason`, `priority`,
`due_at`, `notes`; `409` when the bin already has an active task), `GET /admin/bin-collection-tasks/{task}`,
`PATCH …/{task}/approve`, `PATCH …/{task}/assign` (`collector_id`, `vehicle_id`, `planned_date`, `pickup_time_slot_id`: collector
limits, vehicle availability and capacity with pickups are checked; `422` explains why), `POST …/{task}/route` (`route_id`: adds
a `bin` stop), `PATCH …/{task}/cancel` (`reason`).

**Collectors** (`smart-bins.update-level`, own tasks only; others `404`): `GET /collector/bin-tasks?status=active|done`,
`POST /collector/bin-tasks/{task}/start`, `POST …/{task}/complete` (multipart: `photo` required, `collected_weight`, `notes`;
saves the bin as emptied), `POST …/{task}/fail` (`reason`). On a route, `POST /collector/routes/{route}/stops/{stop}` works for
bin stops too: `arrived`, `collected` (photo; weight optional), `skip` (reason).

Routes: stops now have `stop_type` = pickup | bin; a bin stop carries `bin` and `task` instead of `pickup`. Residents: `403`.

An alert:

```json
{ "id": 3, "type": "overflow", "severity": "critical", "severity_label": "Critical", "severity_icon": "⚠", "status": "open",
  "title": "BIN-0004 is overflowing", "details": "Since 15:05, 24 Dec. Location: …", "opened_at": "2026-12-24T09:05:00+00:00",
  "age_minutes": 42, "resolved_by": null, "bin": { "id": 4, "bin_code": "BIN-0004", "active_task": { "task_code": "BT-20261224-HDEJ", "status": "pending" } },
  "can": { "acknowledge": true, "resolve": true } }
```

**Live:** `smart-bin.changed` on `smart-bins` with parts `alert` and `task` (the snapshot has `open_alerts_count`); in-app
messages on `users.{id}`.

## Recycling centers (STEP 17)

Full guide: [recycling-center-management.md](recycling-center-management.md). Times are Asia/Dhaka. "Open now" is computed on
every request and never stored.

**Signed in** (any role; verified, active centers, public fields only, otherwise `404`):
`GET /recycling-centers` (`search`, `area`, `waste_category_id`, `open_now`, `min_rating`, `latitude` + `longitude` +
`radius_km` (default 25, max 100): distance in metres on the server, nearest first), `GET /recycling-centers/map` (same filters,
map fields only), `GET /recycling-centers/{id}` (adds `week` with `today`, `special_hours`, `materials`, `my_review`,
`can_review { allowed, reason }`), `GET /recycling-centers/{id}/reviews` (published only, first names only, paginated).

**Residents** (`collections.view-own`, rate limited 5/min and 30/day): `POST /recycling-centers/{id}/reviews` (`rating` 1–5,
`comment` ≤ 1000, plain text). Answers `403` until the center has received the resident's waste and `409` for a second review.
`PUT` and `DELETE /recycling-centers/{id}/reviews/{review}` work on the resident's own review only (others: `404`).

**Managers** (`recycling-center.manage-own`; only their centers, others `404`), under `/recycling-center`:
`GET /` (their centers), `POST /` (apply, multipart: center fields, `photo`, `license_file`; `pending`), `GET` and `PUT /{center}`.
On a verified center, a change to the name, registration number, license or location goes to `pending_changes`; the message names
the fields. `PUT /{center}/hours` (`periods[]`: `weekday` 1–7, `opens_at`, `closes_at` `HH:MM`; overlaps `422`),
`POST /{center}/special-hours` (`date`, `is_closed`, times, `reason`), `DELETE /{center}/special-hours/{special}`,
`PUT /{center}/materials` (`materials[]`: `waste_category_id`, `waste_item_id`, `is_excluded`, `min_kg`, `max_kg`,
`daily_limit_kg`, `condition_note`, `active`), `PATCH /{center}/status` (`operating_status`, `status_note`, `reopens_on`),
`GET /{center}/capacity`, `GET /{center}/incoming` (`incoming-waste.view`), `GET /{center}/records`
(`recycling-records.view`; `status`, `from`, `to`), `POST /{center}/records` (`recycling.record`: `source` = collection | direct |
other, `collection_id`, `received_weight`, `waste_category_id`, `supplier_note`, `transaction_date`, `notes`, `confirm`;
`409 requires_confirmation` when over capacity, `409` when the pickup was already received),
`PATCH /{center}/records/{record}/status` (`processing.update-status`: `status`, `recycled_weight`, `rejected_weight`,
`loss_note`, `note`; invalid step or weights `422`), `GET /{center}/statistics` (`from`, `to`, `format=csv`),
`GET /{center}/reviews`, `POST /{center}/reviews/{review}/reply` (once; `409` after), `POST /{center}/reviews/{review}/report`.

**Admins** (`recycling-centers.manage`), under `/admin/recycling-centers`: `GET /` (`queue` = verification | changes |
materials | license, `verification_status`, `search`, `archived` = with | only; `meta.queues`), `POST /` (verified at once,
optional `manager_id`), `GET` and `PUT /{center}`, `PATCH /{center}/verify`, `PATCH /{center}/reject` (`reason`),
`PATCH /{center}/manager` (`manager_id`, Recycling Center Manager role only), `PATCH /{center}/changes` (`approve`, `note`),
`PATCH /{center}/materials/{material}` (`approve`), `PATCH /{center}/archive` (`409` while waste is in processing),
`PATCH /{center}/restore`, `GET /managers`, `GET /reviews` (`status` = published | hidden | reported),
`PATCH /reviews/{review}/hide` (`reason`), `PATCH /reviews/{review}/unhide`, `GET /statistics` (`recycling_center_id`, `from`,
`to`, `format=csv`), and `PATCH /admin/recycling-records/{record}/correct` (final records only: `reason`, `status`, weights,
`loss_note`).

`GET /recycling-records` (`recycling-records.view` | `reports.view`): admins and report viewers see all centers, managers their own.

A public center:

```json
{ "id": 1, "center_code": "RC-0001", "name": "Tejgaon Green Recycling Centre", "location_text": "Plot 18, Tejgaon I/A, Tejgaon I/A, Dhaka",
  "latitude": 23.7639, "longitude": 90.3925, "operating_status": "open", "operating_status_label": "Open",
  "open": { "state": "open", "is_open": true, "label": "Open now · closes 6:00 PM", "closes_at": "…", "next_open_at": null },
  "rating": { "average": 4.5, "count": 2, "label": "4.5 from 2 reviews" }, "distance_m": 1840,
  "materials": [{ "category": { "id": 2, "name": "Plastic", "slug": "plastic" }, "scope": "category", "excluded_items": ["…"], "condition_note": "Washed and dry" }] }
```

**Live:** `record.changed` `{ topic, id }` on `live.recycling-centers` (admins), `live.centers` (every signed-in role) and the
manager's `users.{id}`.

## Recycling submissions (STEP 18)

Full guide: [recycling-management.md](recycling-management.md). Weights are kg. Another person's or
center's submission answers `404`. Residents never receive AI fields.

**Residents** (`recycling.submit`), under `/recycling`: `GET /materials` (recyclable materials, the ones
not accepted here with their safety text, grading guides, limits), `POST /center-suggestions`
(`address_id` | `latitude`+`longitude` (not stored) | `area`, `planned_date`, `items[]`; up to 5 centers
that accept all materials and are open that day, with `reason`; `by_material` and `can_split` when none
do), `GET /submissions` (`from`, `to`, `waste_category_id`, `recycling_center_id`, `status`),
`POST /submissions` (`recycling_center_id`, `method` = drop_off | pickup, `planned_date`, `address_id` +
`pickup_time_slot_id` for pickups, `notes`, `items[]`: `waste_category_id`, `waste_item_id`,
`estimated_quantity`, `estimated_unit` = kg | item | liter, `note`; `submit`; `409` over 5 open),
`GET` and `PUT /submissions/{id}` (`409` once accepted), `POST /submissions/{id}/submit`,
`POST /submissions/{id}/cancel` (`reason`; `409` once received), `POST /submissions/{id}/items/{item}/photos`
(`photo`, up to 3), `DELETE /submissions/{id}/photos/{photo}`, `GET /statistics`, `GET /export` (CSV).
A photo carries only `tip` for residents (e.g. "This may be mixed with other materials…").

**Center managers** (`recycling-center.manage-own`), under `/recycling-center/submissions`:
`GET /` (`view` = expected (today or `date`) | open | all; `meta.today` counts), `GET /find?code=`,
`GET /statistics` (`format=csv`), `GET /{id}`, `GET /{id}/guides`, `POST /{id}/accept`,
`POST /{id}/reject` (`reason`), `POST /{id}/receive` (`409` for a pickup not collected yet),
`PUT /{id}/items` and `POST /{id}/complete` (`items[]`: `id` (none = added at the counter),
`waste_category_id`, `waste_item_id`, `received_weight_kg`, `accepted_weight_kg`, `rejected_weight_kg`,
`grade` = A | B | C | rejected, `grade_reason` = dirty | wet | mixed | damaged | wrong_material | other,
`grade_reason_text`, `note`, `suggestion_shown`, `suggestion_before_choice`; `confirm`; `409
requires_confirmation` when a weight is more than 50 % from the estimate), `POST /{id}/items/{item}/photos`.
Completing twice changes nothing. Staff items carry `photos[].check` and `suggestion`
(`state` = suggestion | not_sure | none | unavailable, `message`, `grade`, `confidence`, `model`).

**Admins** (`recycling-centers.manage`), under `/admin/recycling`: `GET /submissions` (filters plus
`method`, `search`), `GET /submissions/{id}`, `PATCH /items/{item}/correct` (completed only: `reason`
required, weights, `grade`, `grade_reason`, `grade_reason_text`), `GET /grading-guides`,
`POST /grading-guides` (multipart: `waste_category_id`, `waste_item_id`, `grade`, `description`, `photo`,
`remove_photo`, `active`), `DELETE /grading-guides/{guide}` (switches it off), `GET /statistics`
(`format=csv`), `GET /accuracy`.

**Vision service** (internal): `POST /grade` (multipart `image`, `material`) → `grade`, `confidence`,
`probabilities` {A, B, C}, `model`, or `grade: null` with `reason`. `GET /health` adds `grader`,
`grader_version`, `grader_materials`.

**Live:** `record.changed` (`recycling-submissions`, id) on `live.recycling-submissions` (admins) and the
resident's and manager's `users.{id}`. **Event:** `RecyclingSubmissionCompleted` (submission id) after commit.

## Waste bank (STEP 19)

Full guide: [waste-bank.md](waste-bank.md). Money is always a **decimal string** with 2 decimals (BDT).
Another person's record answers `404`.

**Everyone signed in** (`profile.manage`), under `/material-prices`: `GET /` (`waste_category_id`,
`recycling_center_id`; today's active prices with `yesterday_price`, `trend` = up | down | same | new,
`last_change`, `is_sample`), `GET /history` (`waste_category_id` required, `waste_item_id`,
`recycling_center_id`, `days` 7–90, default 30; `days[]` = {date, A, B, C}), `GET /estimate`
(`waste_category_id`, `waste_item_id`, `recycling_center_id`, `grade` = A | B | C, `weight_kg` string;
`value`, `price_per_kg`, `note` = "Estimate. The final value depends on weight and grade at the center.").

**Residents** (`waste-bank.view-own`), under `/waste-bank`: `GET /` (account: `current_balance`,
`held_balance`, `available_balance`, totals, `frozen`; `latest` entries, `deposits`, `points_balance`,
`redemption_rules`), `GET /transactions` (`from`, `to`, `type` = deposit | withdrawal | adjustment | reversal,
`direction`, `search` = a code; each row: `date`, `type_label`, `code`, `materials`, `center`, `amount_in`,
`amount_out`, `balance_after`, `status`), `GET /transactions/export` (CSV, same filters),
`GET /deposits`, `GET /deposits/{id}` (`lines[]` with `formula`, rejected kg and reason, `points_rule`,
`corrections[]`), `GET /redemptions`, `GET /redemptions/{id}`, `POST /redemptions` (`waste-bank.redeem`;
`amount`, `method` = cash_at_center | mobile_wallet | bank_transfer, `recycling_center_id` for cash,
`receiver` {`provider`, `number`} or {`bank_name`, `account_name`, `account_number`, `branch`}, `password`,
`client_key`; `422` below the minimum, above the daily maximum or with an open request; `403` without a
verified email or when frozen), `POST /redemptions/{id}/cancel` (pending only),
`POST /redemptions/{id}/cash-code` (approved cash only; returns `code` once and `expires_at`),
`GET /statements`, `POST /statements` (`month` = YYYY-MM, a past month; `202` queued),
`GET /waste-bank/statements/{id}/download` (PDF; owner or `waste-bank.manage`).

**Center managers**: `/recycling-center/redemptions` (`waste-bank.pay-cash`): `GET /` (approved and paid
cash payouts at their centers), `GET /find?code=RD-…`, `POST /{id}/pay` (`cash_code` 6 digits; `422` wrong
code with tries left, `423` locked after 5, `409` already paid). `/recycling-center/price-suggestions`
(`material-prices.suggest`): `GET /`, `POST /` (`recycling_center_id` of their own center,
`waste_category_id`, `waste_item_id`, `grade`, `price_per_kg`, `starts_on`, `note`).

**Admins**: `/admin/material-prices` (`material-prices.manage`): `GET /` (`status`, `waste_category_id`,
`recycling_center_id`, `grade`, `current`), `POST /` (`confirm` for a change over 50 %: `409
requires_confirmation` first), `PUT /{id}` (waiting prices only), `GET /suggestions`, `POST /{id}/approve`
(`confirm`), `POST /{id}/reject` (`reason`), `POST /{id}/cancel` (future, unused, `reason`),
`POST /import` (multipart `file`, `commit`, `confirm`; `lines`, `errors` by line, `warnings`, `saved`; all
or none), `POST /from-estimates` (drafts from `waste_items.estimated_price`).
`/admin/waste-bank` (`waste-bank.manage`): `GET /` (totals, queues, settings, last `check`),
`GET /accounts` (`search`, `frozen`), `GET /accounts/{id}` (ledger, deposits, `is_own`),
`POST /accounts/{id}/adjustments` (`kind` = credit | debit | reversal, `amount` or `transaction_id`,
`reason`; above the limit `status` = pending), `POST /accounts/{id}/freeze` and `/unfreeze` (`reason`),
`GET /deposits` (`status`, `search`), `GET /deposits/{id}`, `POST /deposits/{id}/approve`, `/reject`
(`reason`), `/recalculate`, `GET /corrections` (`status`), `POST /corrections/{id}/apply` and `/dismiss`
(`reason`), `GET /adjustments` (`status`), `POST /adjustments/{id}/approve` (another admin) and `/reject`,
`GET /redemptions` (`status`, `method`, `search`), `GET /redemptions/{id}`,
`GET /redemptions/{id}/receiver` (full details, audited), `POST /redemptions/{id}/approve`, `/reject`
(`reason`), `/pay` (`reference_number`; wallet and bank only), `GET /check` (last report), `POST /check`
(run now; report only).

Staff never act on their own account (`403`). Rate limits: payout requests 5/min and 30/day, cash codes
10/min, CSV / PDF / check 6/min.

**Live:** `record.changed` (`waste-bank`, account id) on the owner's `users.{id}`, `live.waste-bank`
(admins) and the cash center manager's `users.{id}`; `record.changed` (`material-prices`, id) on
`live.material-prices` (everyone signed in). **Events:** `RecyclingSubmissionCompleted` queues the deposit;
`MaterialPriceActivated` recalculates deposits waiting for a price.

## Address map lookup

`GET /geocode/search?street_address=&area=&upazila=&district=&division=` (signed in; `district` required): a map point for a typed
address (OpenStreetMap, Bangladesh only). The most precise match is tried first, then the area: `precision` = address | area.
`404` when nothing is found. Same rate limit, User-Agent and cache as `GET /geocode/reverse`. `GET /locations/bangladesh` now also
lists each city district's `thanas` (Dhaka, Chattogram, Khulna, Rajshahi, Sylhet), which addresses accept as the upazila.
