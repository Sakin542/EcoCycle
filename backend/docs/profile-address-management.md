# Profile and address management

The signed-in user's own profile (details, photo, password) and their saved addresses,
with a map picker and Bangladesh location data. Base URL: `http://127.0.0.1:8080/api/v1`.
Responses use the standard envelope (`{ success, message, data, meta }`, see [API.md](API.md)).

## Endpoints

| Method | Path | Access | Purpose |
| --- | --- | --- | --- |
| GET | `/profile` | Signed in | Own profile, with addresses |
| PUT | `/profile` | Signed in · `profile.manage` | Update name, phone, photo |
| PUT | `/profile/password` | Signed in · 5/min | Change password |
| GET | `/addresses` | Verified | Own addresses (default first) |
| POST | `/addresses` | Verified | Add an address |
| GET | `/addresses/{id}` | Verified · owner or `users.view` | One address |
| PUT/PATCH | `/addresses/{id}` | Verified · owner | Update an address |
| DELETE | `/addresses/{id}` | Verified · owner | Delete (soft) an address |
| PATCH | `/addresses/{id}/default` | Verified · owner | Make it the default |
| GET | `/locations/bangladesh` | Public | Divisions › districts › upazilas |
| GET | `/geocode/reverse?lat=&lng=` | Verified · 20/min | Suggested address for a point |

"Signed in" means `Authorization: Bearer <token>` and an active account. "Verified" also
requires a verified email (unverified users get `403 "Your email address is not verified."`).
STEP 06 replaces STEP 04's `PATCH /auth/user` and `PUT /auth/password`; `GET /auth/user` is unchanged.

## Profile

### `GET /profile`

```json
{
  "success": true,
  "message": "Profile retrieved successfully",
  "data": {
    "id": 4, "name": "Test Resident", "email": "resident@ecocycle.test", "phone": "+8801700000004",
    "profile_image_url": "http://127.0.0.1:8080/media/profile-images/2f6c…e1.png",
    "role": "resident", "role_name": "Resident",
    "roles": [{ "slug": "resident", "name": "Resident" }],
    "permissions": ["collections.view-own", "feedback.create", "…"],
    "status": "active", "email_verified": true, "email_verified_at": "2026-12-22T21:57:50+00:00",
    "addresses": [{ "id": 1, "display_label": "Home", "formatted_address": "House 12, Road 27, Dhanmondi, Dhaka 1209", "is_default": true, "…": "…" }],
    "created_at": "2026-12-22T21:57:50+00:00", "updated_at": "2026-12-23T05:40:11+00:00"
  },
  "meta": null
}
```

Never included: password, tokens, or the image's storage path.

### `PUT /profile`

| Field | Rules |
| --- | --- |
| `name` | optional; 2–120 characters |
| `phone` | optional; `+` then 7–15 digits (spaces, dashes and brackets are stripped); unique |
| `profile_image` | optional file; JPG, PNG or WebP; at most 2 MB; 64×64 to 4096×4096 px. SVG is refused |
| `remove_profile_image` | optional boolean; deletes the current photo. Can't be combined with `profile_image` |

Anything else is ignored: email, role, roles, permissions, status and image paths can't be
changed here. Email changes would need re-verification and are not supported yet.

**Uploading a photo** needs `multipart/form-data`. PHP only parses multipart bodies on POST,
so send `POST /profile` with `_method=PUT` (Laravel method spoofing). Without a file, a
normal JSON `PUT` works.

```bash
curl -X POST http://127.0.0.1:8080/api/v1/profile \
  -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
  -F _method=PUT -F name="Amina Rahman" -F profile_image=@photo.jpg
```

Photos are stored on the `public` disk as `profile-images/<uuid>.<ext>` (the client's file
name is never used) and served by Laravel at `/media/...`, so no `storage:link` symlink is
needed. The old photo is deleted only after the database points at the new one.

### `PUT /profile/password`

| Field | Rules |
| --- | --- |
| `current_password` | required; must be correct |
| `new_password` | required; at least 8 characters with upper- and lowercase letters and a number (in production also not in known data breaches); different from the current one |
| `new_password_confirmation` | required; must match |

On success every other session (token) is revoked; the one making the request stays signed in.
`422` with `errors.current_password: ["Your current password is incorrect."]` on a wrong password.

## Addresses

### Fields

| Field | Rules |
| --- | --- |
| `address_type` | required on create: `home`, `office`, `school`, `business`, `other` (shown as the label) |
| `label` | optional name, max 50, e.g. "Parents' house" |
| `division` | required; one of the 8 divisions |
| `district` | required; must be in the division |
| `upazila` | optional; must be in the district. Leave empty for city areas: neighbourhoods like Dhanmondi are not upazilas |
| `area` | optional, max 100: neighbourhood or village |
| `street_address` | required, 3–255 |
| `postal_code` | optional; 4 digits |
| `latitude` | optional; -90 to 90; required together with `longitude` |
| `longitude` | optional; -180 to 180; required together with `latitude` |
| `is_default` | optional boolean; `true` makes this the default |

`user_id` in a request body is ignored: the owner is always the signed-in user.
Coordinates are stored as `DECIMAL(10,7)` (about 1 cm), so they round-trip exactly.

Address object:

```json
{
  "id": 7, "address_type": "office", "label": "Tongi office", "display_label": "Office · Tongi office",
  "division": "Dhaka", "district": "Gazipur", "upazila": "Gazipur Sadar", "area": "Tongi",
  "street_address": "Plot 7, Station Road", "postal_code": "1703",
  "formatted_address": "Plot 7, Station Road, Tongi, Gazipur Sadar, Gazipur 1703",
  "latitude": 24.080634, "longitude": 90.4195404, "is_default": true,
  "created_at": "…", "updated_at": "…"
}
```

`GET /addresses` adds `meta: { "count": 2, "max": 10 }`.

### Rules

- **Ownership.** Only the owner can update, delete or set the default. Other users get `404`
  (not `403`), so address ids can't be probed. Admins (`users.view`) can view any address,
  for example to resolve a pickup, but get `403 "Only the owner can change this address."`.
- **One default per user**, guaranteed twice: `AddressService` unsets the previous default
  inside a transaction with the user row locked, and a unique index on a generated column
  (`default_owner_id`) makes a second default impossible at the database level.
- **First address** becomes the default automatically.
- **Updating** with a new division or district but no `upazila` clears the old upazila.
  `is_default: false` on the current default is ignored: choose another default instead.
- **Deleting** an address used by an open pickup request (pending, scheduled, assigned or in
  progress) is refused with `409`, naming the request. Deletion is soft, so finished pickups
  keep showing where they were collected. Deleting the default promotes the most recently
  updated remaining address; the response gives `data.new_default_address_id`.
- **Limit**: 10 addresses per user (`422` beyond that).

## Location data

`GET /locations/bangladesh` returns 8 divisions, 64 districts and 497 upazilas, with English
and Bangla names and approximate coordinates, from `backend/resources/data/bangladesh-locations.json`.
The data comes from [nuhil/bangladesh-geocode](https://github.com/nuhil/bangladesh-geocode)
(MIT; notice in `bangladesh-locations.LICENSE.txt`). The same file drives the React dropdowns
and backend validation, so they can't disagree. Responses are cacheable for a day.

## Map and reverse geocoding

The React pages use **Leaflet** with **OpenStreetMap** tiles. The credit
"© OpenStreetMap contributors" stays on every map: OpenStreetMap's licence (ODbL) and tile
policy require it. Leaflet's own credit is removed.

- Click the map to drop a pin, drag it to adjust, or type coordinates; "Use my current
  location" asks the browser; "Clear location" removes it.
- Choosing a division, district or upazila moves the map there.
- Saved addresses appear as pins on the addresses page; selecting a card flies to its pin and
  clicking a pin selects its card. The default address has the dark pin.

`GET /geocode/reverse` asks **OpenStreetMap Nominatim** from the server, never from the browser,
so no key reaches React and the [usage policy](https://operations.osmfoundation.org/policies/nominatim/)
is followed:

- an identifying `User-Agent` (`GEOCODING_USER_AGENT` in `.env`; add a contact URL in production);
- at most one request per second for the whole app (`429` otherwise) and 20 per user per minute;
- answers cached for 30 days on an ~11 m grid.

The result is a **suggestion** that the user checks and edits:

```json
{
  "suggestion": { "division": "Dhaka", "district": "Gazipur", "upazila": null, "area": null,
                  "street_address": null, "postal_code": "1703" },
  "display_name": "…, Gazipur, Dhaka Division, 1703, Bangladesh",
  "latitude": 24.0806, "longitude": 90.4195, "country_code": "bd",
  "attribution": "Data © OpenStreetMap contributors, ODbL"
}
```

Division and district are matched to the official names (including older OSM spellings such as
Chittagong → Chattogram). The upazila is left for the user, because OSM rarely uses official
upazila names. Errors: `404` no address found, `429` busy, `503` provider unreachable; the form
says so and the address can still be typed.

## Error responses

| Status | When |
| --- | --- |
| 401 | No or invalid token |
| 403 | Email not verified; admin trying to change someone else's address |
| 404 | Address doesn't exist or belongs to someone else |
| 409 | Address used by an active pickup request |
| 422 | Validation failed (`errors` per field), wrong current password, address limit reached |
| 429 | Too many password attempts or address lookups |
| 503 | Address lookup provider unreachable |

## Frontend

| Route | Page |
| --- | --- |
| `/dashboard/profile` | Photo, name, email, phone, role, status; edit details; change password |
| `/dashboard/addresses` | Address list with default badge, map, add/edit drawer, set default, delete with confirmation |

Code: `frontend/src/pages/Profile.jsx`, `pages/Addresses.jsx`, `components/addresses/AddressForm.jsx`,
`components/map/` (Leaflet), `components/ui/` (toasts, confirm dialog), `components/dashboard/DashboardShell.jsx`.
Both pages need `VITE_API_URL`; without it they explain how to connect the API.

## Tests

```bash
cd backend && php artisan test --filter='ProfileTest|AddressTest|LocationTest'
```

Covered: viewing and updating the profile, guests rejected, role/status/email can't be changed,
invalid data, photo upload/replace/remove and unsafe files, password change and wrong current
password, adding/listing/viewing/updating/deleting addresses, other users' addresses (404),
admin view-only access, location hierarchy validation, coordinate validation, one default per
user (service and database), default promotion on delete, active pickups protecting an address,
the address limit, the location data, and reverse geocoding (suggestion, caching, User-Agent,
rate limit, provider failures) with the provider faked.
