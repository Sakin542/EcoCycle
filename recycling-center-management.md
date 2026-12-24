# Recycling center management (STEP 17)

Recycling centers, built on the existing `recycling_centers` and `recycling_transactions` tables and the six existing
permissions. It covers registration and verification, each center's own location, accepted materials, operating status, opening
hours and "open now", capacity, processing records, statistics, and resident ratings and reviews.

The old placeholder routes `GET /recycling-centers` and `GET /recycling-records` keep their addresses and now return data.

Everything is live. Any change to a center, its hours, materials, records or reviews sends `record.changed` (only
`{ topic, id }`). Admin pages listen on `live.recycling-centers`, and the public list and detail on `live.centers`. A manager hears
about their own centers, and about newly collected pickups, on `users.{id}`. Pages then fetch again through the API, so every
access rule still applies.

## Who does what

| Role | Can |
| --- | --- |
| Admin (`recycling-centers.manage`) | Everything: create verified centers, verify or reject applications (with a reason), assign the manager, approve detail changes and hazardous materials, archive and restore, correct final records, hide reviews, statistics and CSV for all centers. |
| Recycling Center Manager (`recycling-center.manage-own`) | Apply for a center. On their own centers only: details, hours, special dates, materials, operating status, capacity, incoming waste, receiving waste (`recycling.record`), moving records (`processing.update-status`), records and statistics (`recycling-records.view`), and replying to and reporting reviews. Another center answers **404**. |
| Resident and every signed-in user | Verified, active centers with public fields only: list, map, detail and published reviews. Residents (`collections.view-own`) write one review per center after it has received their waste. |

Public fields never include the registration number, license, license file, capacity, manager or records.

## Registration and verification

- An **admin** creates a center directly, and it is verified at once.
- A **manager** applies (`POST /recycling-center`). The center is `pending` and hidden until an admin **verifies** it or
  **rejects** it with a reason. A rejected application goes back to `pending` when the manager saves it again.
- `registration_number` is unique, case-insensitive, and includes archived centers.
- Only a user with the Recycling Center Manager role can be a center's manager.
- When a manager edits a **verified** center, changes to the name, registration number, license or location are stored in
  `pending_changes` until an admin approves or rejects them. Phone, email, website, description, capacity, hours and materials
  change at once.
- License: number, expiry date and a **private** file (PDF or image). The file is stored on the private disk and opened only
  through a 10-minute signed link, by staff. Admins see a warning from 30 days before expiry, and a daily command sends it to
  them once per expiry date.
- Archive and restore: archiving is refused while waste at the center is still in processing (received, sorting or processing).
  Records are kept.

## Location

Each center stores its **own** location: division, district, upazila or thana, area, street address and a map pin, all inside
Bangladesh (`config('ecocycle.routes.bangladesh_bounds')` and the same hierarchy check as addresses). Older centers had their
location copied from their `address_id` by the migration. The link is kept, but it is never shown or changed.

## Accepted materials

Each center accepts materials from **active** waste categories and items. A whole category means all its items, unless an item
is excluded. Each material can have a minimum and maximum per delivery, a daily limit, a condition note ("washed and dry") and an
active flag. **Hazardous, e-waste and medical** materials wait for an admin (`approval_status` = pending). Residents see only
approved, active materials.

## Operating status and opening hours

`operating_status` = open | temporarily_closed | full | permanently_closed, with an optional note. "Temporarily closed" can
have a `reopens_on` date in the future. The daily command `ecocycle:reopen-recycling-centers` (00:05 Asia/Dhaka) opens those
centers again.

**"Open now"** is worked out on every request in Asia/Dhaka time and never stored:

1. The operating status. Anything other than `open` means closed.
2. A special date for today: closed all day, or its own hours.
3. The weekly hours: several periods per day are allowed. A period that closes earlier than it opens runs past midnight, so
   Monday 20:00–02:00 is still open at 01:30 on Tuesday.

The answer includes the state (open, closed or unknown), a label ("Open now · closes 6:00 PM", "Closed today"), the closing time,
and the **next opening time**. A center with no hours shows "Hours not available". Overlapping periods are refused, including a
night period that runs into the next morning. The hours editor has "Copy to all days".

## Capacity

- **Today's use:** waste received today against `processing_capacity` (kg per day).
- **Storage:** waste received and not yet processed (received, sorting or processing) against `storage_capacity_kg`.

Both are shown in kg and %, with a warning from 80 %. A capacity of 0 or empty shows "Not set". When storage reaches 100 %
the page **suggests** setting the status to "full" and the manager gets an in-app message. The status never changes by itself.
Receiving waste that would go over a capacity answers `409` with `requires_confirmation`, and is sent again with
`confirm: true`.

## Processing records

A record is a `recycling_transactions` row:

- **Source:** `collection`, an EcoCycle pickup (`collection_id`), or `direct` / `other` with a supplier note that is not public.
- **A pickup is received only once** (unique `collection_id`). Only pickups that are collected, partially collected or delivered
  can be received. Receiving one continues the existing collection flow: the collection becomes `delivered`, with one
  `Delivered` tracking event at the center. Completing the record adds the `Processed` tracking step.
- **Steps:** received → sorting → processing → completed. Received, sorting and processing can also go to rejected. Only the
  next valid steps are accepted, and each one is written to `recycling_processing_logs`. Logs are never edited or deleted.
- **Weights:** recycled + rejected ≤ received, always. Completing needs both, and they must add up to the received weight
  unless a **loss note** says why not.
- **Final records** (completed, rejected) are changed only by an admin, with a reason (`corrected_at`, `corrected_by`,
  `correction_reason`, and a log row). Records are never deleted.
- **Statistics:** totals, by material and by month (received, recycled, rejected, waiting, recovery rate). The CSV export goes
  through `SafeCsv::row()`, so a cell starting with `=`, `+`, `-` or `@` cannot run as a spreadsheet formula.

## Ratings and reviews

- Only a resident whose waste this center received can review it. For now that means through their pickups. The check is one
  method, `CenterReviewService::reviewEligibility()`, so Step 18 can add direct drop-offs.
- One review per center and resident. They can edit or delete it. Rating 1–5, plain text (tags removed), up to 1000 characters,
  rate limited (5 a minute, 30 a day).
- Managers and staff cannot review a center.
- Only the reviewer's **first name** is shown.
- The average counts **published** reviews only. With none, the center shows "No reviews yet".
- The manager can reply once to each review and report it to the admins. Only an admin can hide a review, with a reason; a
  hidden review leaves the average. Admins can publish it again.

## API

Full details: [API.md](API.md#recycling-centers-step-17) and `backend/docs/openapi.yaml`.

| Who | Endpoints |
| --- | --- |
| Signed in | `GET /recycling-centers` (search, area, waste_category_id, open_now, min_rating, latitude + longitude + radius_km; distance worked out on the server inside a bounding box), `GET /recycling-centers/map`, `GET /recycling-centers/{id}`, `GET /recycling-centers/{id}/reviews` |
| Residents | `POST /recycling-centers/{id}/reviews`, `PUT` and `DELETE /recycling-centers/{id}/reviews/{review}` (own review only) |
| Managers | `/recycling-center`: `GET`, `POST` (apply), and `GET`/`PUT /{center}`, `PUT /{center}/hours`, `POST`/`DELETE /{center}/special-hours`, `PUT /{center}/materials`, `PATCH /{center}/status`, `GET /{center}/capacity`, `GET /{center}/incoming`, `GET`/`POST /{center}/records`, `PATCH /{center}/records/{record}/status`, `GET /{center}/statistics` (`format=csv`), `GET /{center}/reviews`, `POST /{center}/reviews/{review}/reply` and `/report` |
| Admins | `/admin/recycling-centers`: list (queues: verification, changes, materials, license; archived), `POST`, `GET`/`PUT /{center}`, `PATCH /{center}/verify`, `/reject`, `/manager`, `/changes`, `/materials/{material}`, `/archive`, `/restore`; `GET /managers`, `GET /reviews`, `PATCH /reviews/{review}/hide` and `/unhide`, `GET /statistics`; `PATCH /admin/recycling-records/{record}/correct` |
| Records | `GET /recycling-records` (admins and `reports.view`: all centers; managers: their own) |

## Pages

| Page | For |
| --- | --- |
| `/recycling-centers` | Everyone signed in: list and map, search, area, material, rating, "Open now", "Near me" with distance. Phones switch between list and map. |
| `/recycling-centers/:id` | Detail: status, open now and next opening, the week with today marked, special dates, map, directions, phone, materials, rating, reviews, and the resident's own review (keyboard star input). |
| `/manage/recycling-center` | Managers: apply; overview with capacity bars and the "set to full" suggestion; details (changes that need approval are marked); hours editor with "Copy to all days" and special dates; materials; status; incoming waste and receiving; records with their steps and history; statistics with CSV; reviews (reply, report). |
| `/admin/recycling-centers` | Admins: all centers with queues, detail with verify or reject, detail changes, materials approval, manager, edit, archive or restore, records with corrections, review moderation, statistics with CSV, and new centers. |

Sidebar links appear by permission. Statuses are always text with an icon, and loading, empty and error states are shown on
every list.

## Commands

| Command | When |
| --- | --- |
| `ecocycle:reopen-recycling-centers` | Daily 00:05 (Asia/Dhaka): reopens temporarily closed centers whose `reopens_on` has come. |
| `ecocycle:check-recycling-licenses` | Daily 08:30: tells admins (in-app, once per expiry date) about licenses expiring within 30 days. |

## Configuration (`config/ecocycle.php` → `recycling_centers`)

`timezone` (Asia/Dhaka), `approval_category_slugs` (hazardous, e-waste, medical), `license_warning_days` (30),
`capacity_warning_percent` (80), `search_radius_km` (25) and `max_search_radius_km` (100), `max_photo_kb`, `max_license_kb`,
`review_max_chars` and `reply_max_chars` (1000).

## Database

Migration `2027_01_08_000001_add_recycling_center_management.php` (up and down tested). It adds:

- Center columns: code, details, license, location, capacity, operating status, verification, pending changes. Existing
  centers become **verified**, and their location is copied from their address.
- Record columns: source, supplier note, received by, notes, loss note, completed and correction fields. `collection_id`
  becomes unique.
- New tables: `recycling_center_materials`, `recycling_center_hours`, `recycling_center_special_hours`,
  `recycling_center_reviews`, `recycling_center_review_reports` and `recycling_processing_logs`.

See [database-architecture.md](database-architecture.md) and [database-relationships.md](database-relationships.md).

## Sample data

`DevelopmentDataSeeder` extends RC-DEV-0001 to RC-DEV-0003:

- **Tejgaon:** Saturday to Thursday hours, plus a closed day and a short day.
- **Gazipur:** two periods a day, and storage at about 83 %.
- **Chattogram:** a night shift past midnight, approved e-waste and pending hazardous materials.

It also adds materials (one excluded item), direct deliveries in storage with their logs, and two reviews (one with a reply). It
adds **RC-DEV-0004**, a pending application. Centers now use `firstOrCreate` with their own location, so a container restart
never resets changes or creates profile addresses. Every part is added only once, and seeding sends nothing.

## Left for later

Step 18 (direct drop-offs by residents; review eligibility then grows in `reviewEligibility()`), and Steps 19–20.
