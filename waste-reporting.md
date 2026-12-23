# Waste reporting (STEP 08)

Residents report waste problems (overflowing bins, illegal dumping, uncollected waste and so
on) with photos and a map location. Staff review each report, set its priority, assign it to
someone, and move it through a fixed workflow. Every change is recorded, and the reporter is
notified at each important step.

## Who can do what

| Permission | Granted to | Allows |
| --- | --- | --- |
| `waste-reports.create` | Resident (and Super Admin) | create, list, view, edit and withdraw **own** reports; add and remove own photos |
| `waste-reports.manage` | Admin, Super Admin | everything under `/admin/waste-reports` |
| `waste-reports.handle` | Collection Agent | can be chosen as the assignee of a report |

All report routes also need an active account with a verified email. Re-run
`php artisan db:seed --class=RolePermissionSeeder` after pulling this step (the container does
this on start).

## Creating a report

`POST /api/v1/waste-reports` as `multipart/form-data`:

| Field | Rules |
| --- | --- |
| `title` | required, 5–150 characters |
| `description` | required, 10–2000 characters |
| `report_type` | required: `general`, `illegal_dumping`, `overflowing`, `roadside`, `public_area`, `uncollected`, `other` |
| `waste_category_id` | an **active**, not archived category (STEP 07). Required except for `illegal_dumping` and `other`, where the waste may be mixed or unknown |
| `latitude`, `longitude` | decimals, -90…90 and -180…180, sent together |
| `address_id` | optional; one of the reporter's own saved addresses. If no coordinates are sent, the address's map pin is used |
| `location_description` | optional, up to 255 characters |
| `observed_at` | optional date, not in the future, within the last year |
| `priority` | optional suggestion: `low`, `medium` (default), `high` |
| `is_anonymous_public` | optional boolean: keep the reporter's name off any future public view |
| `images[]` | up to 5 photos (rules below). At least one is required for `illegal_dumping` |

A location is required: coordinates from the map, the device (only when the user presses
"Use my current location"), manual entry, or a saved address with a map pin. GPS is never
required, and the app never tracks location in the background.

`user_id`, `status`, the reference number and every workflow field are set by the server; values
sent for them are ignored. The response (`201`) contains the report, including its
`reference_number` such as `WR-2026-000123`.

The new report starts as **Submitted**, with a first status-history row and a priority-history
row ("Suggested by the reporter").

## Report types

| Value | Meaning |
| --- | --- |
| `general` | waste that needs attention but fits no other type |
| `illegal_dumping` | waste dumped where it should not be. Needs a photo; category optional; shown separately to staff |
| `overflowing` | a full, spilling bin or collection point |
| `roadside` | waste along a road or footpath |
| `public_area` | waste in a park, market, school ground or other shared space |
| `uncollected` | household waste missed on collection day |
| `other` | anything else (category optional) |

The illegal dumping form tells residents not to confront anyone and not to enter private,
fenced or unsafe areas; photos from a safe public spot are enough.

## Priority

`low` (minor littering, small amounts), `medium` (built-up household waste, missed
collection, a public area affected), `high` (significant dumping, a large pile causing
immediate public concern, possibly hazardous waste). Priority is a triage aid for staff, not an
emergency service; the form points people to 999 for emergencies.

- The reporter suggests a priority and may change it while the report is still Submitted,
  unless staff have already changed it.
- Staff change it with `PATCH /admin/waste-reports/{id}/priority` and a required reason.
- Every change is stored in `waste_report_priority_histories` (who, from, to, reason, when).

## Photos

- JPG, JPEG, PNG or WebP; at most 5 MB each; 100–4096 px on each side; at most 5 per report.
  SVG and anything that isn't really an image are refused (`image` + `mimes` rules check the
  file content, not the name).
- Every photo is decoded and re-encoded with GD on the server. This proves it is an image,
  drops anything appended to the file, and removes EXIF metadata such as GPS position and
  device details. JPEG rotation flags are applied first (needs the `exif` PHP extension, which
  the Docker image includes). Photos are scaled down to 2048 px on the longest side.
- The browser also shrinks large photos to 2048 px before upload, so phone photos of 8–12 MB
  upload quickly.
- Files are stored on the **private** `local` disk at
  `storage/app/private/waste-reports/{report id}/{uuid}.{ext}`; the client's file name is only
  kept as a label. Nothing in that folder is served by the web server.
- The API returns **signed, 30-minute links** (`/storage/...?expires=…&signature=…`) only to the
  reporter and staff. Unsigned or tampered links get `403`. Fetch the report again for fresh links.
- For production, the same code works with a private S3-compatible bucket (`temporaryUrl`).

Photos can be added (`POST /waste-reports/{id}/images`, multipart `images[]`) and removed
(`DELETE /waste-reports/{id}/images/{imageId}`) by the reporter while the report is Submitted.
An illegal dumping report must keep at least one photo.

Each photo is also analysed by EcoCycle's own vision models; staff see a suggested
category and detected items. See [waste-vision.md](waste-vision.md).

## Status workflow

```text
Submitted → Under review → Verified → Assigned → In progress → Resolved → Closed
                 │             │          │            │
                 └→ Rejected ←─┘          └→ Under review   In progress → Assigned
```

| From | Allowed next |
| --- | --- |
| Submitted | Under review |
| Under review | Verified, Rejected |
| Verified | Assigned (through `/assign`), Rejected |
| Assigned | In progress, Under review |
| In progress | Resolved, Assigned |
| Resolved | Closed |
| Rejected, Closed | none (final) |

- Only staff with `waste-reports.manage` change status. Reporters can't, not even on their
  own reports.
- Rejecting, and the steps back (Assigned → Under review, In progress → Assigned), need a
  `reason`, which the reporter sees.
- `internal_note` is for staff only and never appears in the reporter's view.
- Setting the current status again, or any move not in the table, is refused with `422`.
- `verified_at`, `resolved_at` and `closed_at` are set when those statuses are reached.
- Every change is a row in `waste_report_status_histories` with who, from, to, reason, note and
  when. The same table also holds staff-only rows for reassignments (`event = assignment`) and
  internal notes (`event = note`).

### Assignment

`POST /admin/waste-reports/{id}/assign` with `assigned_to` (and an optional internal `note`)
works on Verified, Assigned and In progress reports. The assignee must be an active user with
`waste-reports.handle` or `waste-reports.manage`; `GET /admin/waste-reports/assignees` lists
them. Assigning a Verified report moves it to Assigned; reassigning keeps the status and adds a
staff-only history row without notifying the reporter again.

## What the reporter sees

`GET /waste-reports/{id}` shows the report, photos, map location, status, the public status
history (reasons included, staff shown as "EcoCycle team") and `can.edit` / `can.withdraw`.
Internal notes, reassignments, priority history and staff names are hidden.

While the report is **Submitted** the reporter may edit it (`PUT`), withdraw it (`DELETE`, a
soft delete that keeps its history) and change photos. After that these answer `409`.

## Notifications

When a report is submitted, and whenever its status changes, the reporter gets:

- an **in-app notification** (table `user_notifications`, type `report`), readable through
  `GET /notifications` with `PATCH /notifications/{id}/read` and `PATCH /notifications/read-all`;
- an **email** (`WasteReportUpdatedNotification`, template `emails/waste-report-update`), which
  is **queued**. Run a worker to send queued mail: `php artisan queue:work`.

Notifications are only sent for real status changes, so a repeated request cannot send a
duplicate. Priority changes and internal notes do not notify the reporter.

## API endpoints

Resident (`auth:sanctum`, active, verified, `waste-reports.create`):

| Method and path | Purpose |
| --- | --- |
| `GET /api/v1/waste-reports` | own reports. Query: `search` (reference, title, place), `status`, `report_type`, `priority`, `waste_category_id`, `open`, `from`, `to` (`Y-m-d`), `sort` (`reported_at`, `updated_at`, `priority`, `title`, `-` for descending; default `-reported_at`), `per_page`, `page` |
| `GET /api/v1/waste-reports/summary` | own counts per status, total, illegal dumping |
| `POST /api/v1/waste-reports` | create (rate limited: 10 a minute, 40 an hour per user, shared with photo uploads) |
| `GET /api/v1/waste-reports/{id}` | details |
| `PUT /api/v1/waste-reports/{id}` | edit while Submitted |
| `DELETE /api/v1/waste-reports/{id}` | withdraw while Submitted |
| `POST /api/v1/waste-reports/{id}/images` | add photos (rate limited) |
| `DELETE /api/v1/waste-reports/{id}/images/{imageId}` | remove a photo |

Other people's reports answer `404` on every route, so ids can't be probed.

Staff (`auth:sanctum`, active, verified, `waste-reports.manage`):

| Method and path | Purpose |
| --- | --- |
| `GET /api/v1/admin/waste-reports` | all reports; same filters plus `assigned_to`; `search` also matches the reporter's name and email |
| `GET /api/v1/admin/waste-reports/summary` | counts per status, total, illegal dumping (all and open) |
| `GET /api/v1/admin/waste-reports/assignees` | staff who can be assigned reports |
| `GET /api/v1/admin/waste-reports/{id}` | details with reporter, assignee, full history, `next_statuses` |
| `PATCH /api/v1/admin/waste-reports/{id}/status` | `status`, `reason`, `internal_note` |
| `PATCH /api/v1/admin/waste-reports/{id}/priority` | `priority`, `reason` (required) |
| `POST /api/v1/admin/waste-reports/{id}/assign` | `assigned_to`, `note` |
| `POST /api/v1/admin/waste-reports/{id}/notes` | `note` (internal) |

All responses use the usual envelope `{ success, message, data, meta }`; lists put pagination in
`meta.pagination`; validation errors are `422` with `errors`.

## Database

- `waste_reports` (from STEP 05) gained `reference_number` (unique), `report_type`, `priority`,
  `location_description`, `observed_at`, `is_anonymous_public`, `assigned_to` (FK users,
  null on delete), `assigned_at`, `verified_at`, `resolved_at`, `closed_at`, and indexes on
  (`report_type`, `status`) and (`priority`, `status`). `reported_at` is the submission time.
  Statuses were renamed (`pending` → `submitted`).
- `waste_report_images`: `waste_report_id`, `file_path`, `original_filename`, `mime_type`,
  `file_size`, `width`, `height`, `uploaded_at`. The old single `image_path` column was moved
  here.
- `waste_report_status_histories`: `waste_report_id`, `changed_by`, `event`, `old_status`,
  `new_status`, `change_reason`, `internal_note`, `created_at`.
- `waste_report_priority_histories`: `waste_report_id`, `changed_by`, `old_priority`,
  `new_priority`, `reason`, `created_at`.

Migration `2026_12_27_000001_extend_waste_reports` converts existing reports in place: each gets
a reference number, its old photo, and history rows (including the status it already had). Its
`down()` restores the STEP 05 shape. History tables are append-only in the code; reports are
soft deleted, so history is never lost.

## Frontend

| Route | Purpose |
| --- | --- |
| `/dashboard` | a Waste Reports card: shortcuts, open/resolved counts, latest three reports |
| `/dashboard/waste-reports` | own reports: status chips with counts, search, type, category, status and date filters, pagination |
| `/dashboard/waste-reports/create` | the form: type, title, category (from the API, with icons and descriptions), description, photos with previews and remove, location (current location, saved address, map pin, typed coordinates, place description), priority, date seen, anonymity; then a review step, then a confirmation with the reference number. `?type=illegal_dumping` opens the illegal dumping flow; `?category=plastic` preselects a category (used by the category page's **Create waste report** button) |
| `/dashboard/waste-reports/:id` | details: progress bar, photos, map, category, priority, updates timeline; edit, withdraw and photo changes while Submitted |
| `/admin/waste-reports` | staff: summary cards (all statuses and illegal dumping), All / Illegal dumping tabs, filters, table or map view, and a review drawer with photos, map, status actions, assignment, priority, notes and full history |

Sidebar: **Waste Reports** (with `waste-reports.create`) and **Review Reports** (with
`waste-reports.manage`). The pages check permissions for convenience; the API enforces them.

## Testing

`tests/Feature/Api/WasteReportTest.php` and `tests/Feature/Api/Admin/WasteReportManagementTest.php`
cover: creating a report as a resident, guests and other roles refused, unverified users
refused, valid photos stored privately and re-encoded, invalid photos rejected with nothing
stored, multiple photos, the photo limit, active vs inactive/archived/unknown categories,
valid and invalid coordinates, saved addresses (own only), illegal dumping rules, own report
history with filters, no access to other people's reports (view, edit, delete, photos), hidden
internal notes, editing and locking after review, priority overrides, the full status workflow
with history and notifications, refused transitions, reasons for rejections and steps back,
assignment rules, priority history, internal notes, signed photo links and rate limiting.

```bash
php artisan test
```
