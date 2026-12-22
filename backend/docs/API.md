# EcoCycle API v1 Reference

Base URL (local): `http://127.0.0.1:8000/api/v1`

## Conventions

**Authentication.** Protected endpoints need `Authorization: Bearer <token>`. Tokens come
from `register`, `login` and `refresh`. They expire after 24 hours, or 30 days with
`remember: true` (`AUTH_TOKEN_TTL` / `AUTH_REMEMBER_TOKEN_TTL`). Suspended accounts get `403`
even with a valid token.

**Headers.** Send `Content-Type: application/json`. Responses are always JSON.

**Success envelope**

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

**Error envelope**

```json
{ "success": false, "message": "The given data was invalid.", "errors": { "email": ["The email field is required."] } }
```

`errors` appears only for validation failures (422).

| Status | Meaning |
|---|---|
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

**Rate limits.** 60 requests/minute per user (or per IP when signed out). `register` and
`login`: 5 attempts/minute per email + IP.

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

### `POST /auth/register`

Public, rate limited. Creates a **Resident** account and signs it in.

| Field | Rules |
|---|---|
| `name` | required, 2–120 chars |
| `email` | required, valid email, unique (case-insensitive) |
| `password` | required, min 8, letters and numbers |
| `password_confirmation` | required, must match `password` |
| `phone` | optional, 7–30 digits/spaces/`+-()`, unique |
| `device_name` | optional, labels the token (e.g. "Chrome on Windows") |

A `role` field is **ignored**: public sign-up cannot choose a role. Admins grant other roles.

`201`
```json
{
  "success": true,
  "message": "Account created successfully",
  "data": {
    "user": {
      "id": 1, "name": "Amina Rahman", "email": "amina@example.com", "phone": null,
      "status": "active", "role": "resident",
      "roles": [ { "slug": "resident", "name": "Resident" } ],
      "permissions": [],
      "email_verified_at": null, "last_login_at": "2026-12-22T20:31:29+00:00",
      "created_at": "2026-12-22T20:31:29+00:00", "updated_at": "2026-12-22T20:31:29+00:00"
    },
    "token": "1|Xb3...",
    "token_type": "Bearer",
    "expires_at": "2026-12-23T20:31:29+00:00"
  },
  "meta": null
}
```
Errors: `422` (validation, e.g. email taken), `429`.

### `POST /auth/login`

Public, rate limited.

| Field | Rules |
|---|---|
| `email` | required |
| `password` | required |
| `remember` | optional boolean: 30-day token instead of 24-hour |
| `device_name` | optional |

`200`: same `data` shape as register.
Errors: `422` with `errors.email: ["These credentials do not match our records."]` (identical
for unknown email and wrong password), `403` if suspended, `429`.

### `GET /auth/user`

Token required. Returns the signed-in user, including `roles` and `permissions`.
Errors: `401`, `403` (suspended).

### `POST /auth/refresh`

Token required. Issues a new token with the same lifetime and revokes the one used for
the call. Expired tokens cannot be refreshed: sign in again.
`200`: same `data` shape as login. Errors: `401`, `403`.

### `POST /auth/logout`

Token required. Revokes only the current token (other devices stay signed in).
`200`: `{ "success": true, "message": "Signed out successfully", "data": null, "meta": null }`

---

## Users (administration)

All require a token from an active account.

### `GET /users`

Permission `users.view`. Paginated.

| Query | Values |
|---|---|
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

## Waste categories

All require a token.

### `GET /waste-categories`

Any signed-in user. Paginated; only active categories unless you can manage them.

| Query | Values |
|---|---|
| `search` | matches name or description |
| `is_recyclable` | `true` / `false` |
| `include_inactive` | `true` to include inactive (managers only; ignored otherwise) |
| `sort` | `name`, `sort_order`, `points_per_unit`, `created_at` (default `sort_order`) |

Item:
```json
{ "id": 1, "name": "Plastic", "slug": "plastic", "description": "...", "unit": "kg",
  "is_recyclable": true, "points_per_unit": 10, "is_active": true, "sort_order": 10,
  "created_at": "...", "updated_at": "..." }
```

### `GET /waste-categories/{id}`

Inactive or deleted categories return `404` to users who cannot manage them.

### `POST /waste-categories`

Permission `waste-categories.manage`. `201` on success.

| Field | Rules |
|---|---|
| `name` | required, 2–100 chars, unique (including deleted categories) |
| `unit` | required: `kg`, `item` or `liter` |
| `description` | optional, max 1000 |
| `is_recyclable` | optional boolean, default `true` |
| `points_per_unit` | optional, 0–10000, default 0 |
| `is_active` | optional boolean, default `true` |
| `sort_order` | optional integer 0–65535 |

The `slug` is generated from the name.

### `PATCH /waste-categories/{id}`

Permission `waste-categories.manage`. Same fields, all optional. Renaming regenerates the slug.

### `DELETE /waste-categories/{id}`

Permission `waste-categories.manage`. Soft delete: the row is kept so future pickup and
recycling records keep their category.

---

## Dashboard

### `GET /dashboard`

Any signed-in user. Figures are computed from live data.

```json
{
  "success": true,
  "message": "Dashboard data retrieved successfully",
  "data": {
    "user": { "role": "resident", "member_since": "2026-12-22T20:31:29+00:00" },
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

These routes exist and require a token, but answer `501 Not Implemented` until each module
is built:

`GET /pickup-requests`, `/collection-agents`, `/recycling-centers`, `/recycling-records`,
`/rewards`, `/notifications`, `/feedback`

```json
{ "success": false, "message": "The Rewards module is not available yet. It is planned for a future release." }
```
