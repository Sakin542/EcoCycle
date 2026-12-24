# Smart bin management (STEP 14)

Staff register bins on the map and keep them in order. Collectors and staff record how full
each bin is from their phones. EcoCycle keeps the full history, spots bins that are almost
full or overflowing, tracks maintenance and problem reports, and shows every change live.

People enter every value. There are no sensors, devices, battery levels or temperatures.

## Who can do what

| Permission | Granted to | Allows |
| --- | --- | --- |
| `smart-bins.manage` (new) | Admin, Super Admin | `/admin/smart-bins`: register, edit, status, archive / restore, levels, history and CSV, overflow events, maintenance, problem reports |
| `smart-bins.update-level` (new) | Admin, Super Admin, Collection Agent | `/collector/smart-bins`: view bins in use, record a level, mark emptied, report a problem. Nothing else |

Residents had no access in this step; STEP 15 adds public bins and "bin is full" reports for them (see [bin-monitoring.md](bin-monitoring.md)). The backend enforces all of this:
archived and inactive bins answer 404 to collectors, and collectors never see serial numbers,
notes, photos or costs.

## Setup

```bash
cd backend
php artisan migrate                                # 2027_01_05_000001_add_smart_bin_management
php artisan db:seed --class=RolePermissionSeeder   # adds the two permissions
```

The backend container runs migrations and seeders on every start. The development seeder
uses `firstOrCreate`: a restart never resets a bin's status or level, readings are added only
to a bin that has none, and the sample overflow, maintenance job and problem report are
created once.

## Database

| Table | Holds |
| --- | --- |
| `smart_bins` (extended) | `bin_code`, `name`, `bin_type`, waste category, its own location (`latitude`, `longitude`, `division`, `district`, `upazila`, `area`, `location_note`), `capacity` (litres, > 0), `manufacturer`, `model`, `serial_number` (optional, unique), `installed_at`, `status`, `current_fill_percentage`, `last_reading_at`, `last_emptied_at`, private `photo_path`, `notes`, `created_by` |
| `smart_bin_readings` (extended) | Every reading: level, `recorded_at`, `recorded_by`, `source` (`manual` or `emptied`; old rows became `manual`), `note`. Append-only |
| `smart_bin_overflow_events` | `started_at`, `resolved_at`, `highest_level`, `cause` (`level` or `reported`), who reported and resolved it, a note |
| `smart_bin_maintenance_records` | `type`, `status`, scheduled / started / completed / cancelled times, `assigned_to`, `cost` (BDT), notes, `created_by`, optional `problem_report_id` |
| `smart_bin_problem_reports` | `type`, description, private photo, `status`, who reported and resolved it, `resolution_note` |

"Only one" rules are UNIQUE keys that are set while something is open and NULL otherwise, so
they hold even when two people act at the same moment:

- `smart_bin_overflow_events.open_bin_id`: one open overflow event per bin;
- `smart_bin_maintenance_records.active_bin_id`: one job in progress per bin;
- `smart_bin_problem_reports.open_key` (`bin:type`): one open report per bin and problem.

`smart_bins.address_id` is an older column and is no longer used: a bin has its own location
and never links to, or shows, a resident's address. The public recycling map shows the bin's
own location text.

## Registration and location

- **Codes** (`BIN-0001`) are generated when left empty. Codes and serial numbers are unique
  across archived bins too, ignoring case and surrounding spaces.
- **Location** is picked on the Leaflet map and must be inside Bangladesh.
- **Another bin within 20 metres** (archived ones too) gives a warning while picking and in
  the response (`meta.warnings`). It never blocks.
- **Archive** (soft delete) and **restore** instead of delete. A bin cannot be archived while a
  maintenance job is in progress; scheduled jobs are cancelled.

## Fill level and history

- 0 to 100 %, by staff or a collector, optionally with a time and a note. **Future times are
  refused** (2 minutes' grace for phone clocks).
- **Every reading stays in history** with who, when and the source. History cannot be edited
  or deleted; a wrong value is corrected with a new reading and a note.
- **A late reading** (older than the bin's latest) is kept in history only. It never replaces
  a newer level; the answer says `applied: false`.
- **Two readings at once** cannot conflict: the bin row is locked for the whole write.
- **Mark as emptied** saves 0 % with source `emptied`, sets `last_emptied_at` and closes any
  open overflow event.
- **An inactive bin cannot take readings.**
- Routine readings stay **out of the audit log**; staff changes (details, status, archive,
  maintenance, problem reports) are audited.

The bin page shows the history as a chart and a table, with a date filter and **CSV export**.
Cells that look like a formula (`=`, `+`, `-`, `@`, tab, carriage return) are prefixed with `'`.

## Condition and overflow

Condition is separate from status:

| Condition | When |
| --- | --- |
| Normal | below `almost_full` (80 %) |
| Almost full | from 80 % |
| Full | from `full` (95 %) |
| Overflowing | at 100 %, or reported by a person |

Status `full` still means 100 %. Every condition is shown with text and an icon (✓ ◔ ◕ ⚠),
never colour alone. A bin with no reading shows **"No reading yet"**; otherwise
**"Last updated …"**.

- **One event per overflow.** A level of 100 % opens one (cause `level`); further 100 %
  readings only raise its highest level.
- It closes when the level **drops below the full limit** (95 %) or the bin is **emptied**.
- An overflow **reported by a person** (a problem report of type "overflowing") is not closed
  by a lower reading; only emptying or a staff decision (Resolve) closes it.
- `App\Events\BinOverflowDetected` fires **once per overflow**, after the transaction is
  saved. Nothing listens yet (alerts come in STEP 16).

**Needs emptying** = active or full, and at least almost full or overflowing. Bins in
maintenance and inactive bins never need emptying.

## Status and maintenance

- Staff set a bin **active** or **inactive**. Activating it gives active, or full at 100 %.
- **Starting** a maintenance job sets the bin to `maintenance`, which removes it from "needs
  emptying". Only one job per bin can be in progress, and an inactive bin must be activated first.
- A 100 % reading during maintenance keeps the status `maintenance` (it never becomes "full").
- **Completing or cancelling** a running job sets the bin back to active, or full at 100 %.

## Problem reports

- Staff and collectors report damaged, blocked, lid broken, overflowing or other, with an
  optional photo (private disk, short-lived links).
- **The same open problem on the same bin is not created twice**: the existing report is
  returned (`created: false`, "already reported").
- Staff move a report to in progress, resolve it or reject it (a note is required), or turn
  it into a **maintenance job**. Completing that job resolves the report; cancelling it sends
  the report back to open.
- `App\Events\BinProblemReported` fires for each new report (not for a repeat), for STEP 16.

## Real time

Every change appears live, without a refresh, on the admin list, map and bin pages and on the
collector page.

- `App\Events\SmartBinChanged` (`smart-bin.changed`) is pushed on the private channel
  `smart-bins`, which needs `smart-bins.manage` or `smart-bins.update-level`.
- `SmartBinBroadcaster` collects the changes of a request and sends **one event per bin after
  the transaction commits**, never for a change that was rolled back.
- The payload carries `bin_id`, `parts` (level, details, overflow, maintenance, problem,
  archive) and a small snapshot (level, status, condition, last reading and emptied times,
  open problem count): no serial numbers, notes or costs. Lists patch the row at once; detail
  pages reload.
- The public recycling map keeps its `bin.updated` event on the `recycling-map` channel.

## API

All under `/api/v1`. Fixed paths come before `/{bin}`. Full list: [API.md](API.md#smart-bins-step-14)
and `backend/docs/openapi.yaml`.

| Method | Path | Who |
| --- | --- | --- |
| GET | `/admin/smart-bins` (search, status, condition, bin_type, waste_category_id, area, needs_emptying, open_problems, archived) | manage |
| GET | `/admin/smart-bins/summary`, `/map`, `/nearby-check?latitude=&longitude=` | manage |
| POST | `/admin/smart-bins` (multipart with `photo`) | manage |
| GET / PUT | `/admin/smart-bins/{bin}` | manage |
| PATCH | `/admin/smart-bins/{bin}/status` (`active` or `inactive`), `/archive`, `/restore` | manage |
| GET / POST | `/admin/smart-bins/{bin}/readings` | manage |
| GET | `/admin/smart-bins/{bin}/readings/export?from=&to=` (CSV) | manage |
| POST | `/admin/smart-bins/{bin}/emptied` | manage |
| GET | `/admin/smart-bins/{bin}/overflow-events`; PATCH `…/{event}/resolve` | manage |
| GET / POST | `/admin/smart-bins/{bin}/maintenance`; PATCH `…/{job}/start\|complete\|cancel` | manage |
| GET / POST | `/admin/smart-bins/{bin}/problem-reports` | manage |
| GET | `/admin/smart-bins/problem-reports` (all bins) | manage |
| PATCH / POST | `/admin/smart-bins/problem-reports/{report}/status`, `/maintenance` | manage |
| GET | `/collector/smart-bins`, `/nearby?latitude=&longitude=&radius_km=`, `/{bin}` | update-level |
| POST | `/collector/smart-bins/{bin}/readings`, `/emptied`, `/problem-reports` | update-level |

Rate limits per user: `smart-bin-updates` (readings and emptied: 30 a minute, 600 an hour) and
`smart-bin-uploads` (registration, edits and problem reports: 10 a minute, 100 an hour). The CSV
uses `vehicle-exports` (10 a minute).

## Frontend

| Page | Path |
| --- | --- |
| Summary cards, list and map, filters, register and edit with a map picker | `/admin/smart-bins` |
| Details, level bar, history chart and table, CSV, overflow events, maintenance, problem reports | `/admin/smart-bins/:id` |
| Phone page: nearby or search, 0 / 25 / 50 / 75 / 100 % or an exact number, emptied, report a problem with a photo | `/collector/smart-bins` |

Sidebar: **Smart Bins** (`smart-bins.manage`) and **Bin Levels** (`smart-bins.update-level`).
Shared pieces are in `frontend/src/components/bins/binKit.jsx`.

## Configuration (`config/ecocycle.php`, `smart_bins`)

| Key | Default | Env |
| --- | --- | --- |
| `almost_full` | 80 | `BIN_ALMOST_FULL_PERCENT` |
| `full` | 95 | `BIN_FULL_PERCENT` |
| `overflowing` | 100 | |
| `nearby_warning_meters` | 20 | `BIN_NEARBY_WARNING_METERS` |
| `nearby_radius_km` (collector "near me") | 3 | `BIN_NEARBY_RADIUS_KM` |
| `update_rate_per_minute` | 30 | `BIN_UPDATE_RATE_LIMIT` |
| `future_tolerance_minutes`, `max_photo_kb`, `file_link_minutes`, `upload_rate_per_minute` | 2, 5120, 10, 10 | |

## Testing

```bash
docker exec ecocycle-backend php artisan test --filter=SmartBinTest
```

`tests/Feature/Api/SmartBinTest.php` covers each role, validation, duplicate and archived
codes, the 20 metre warning, late, future and simultaneous readings, every condition limit, one
event per overflow, reported overflow, emptying, maintenance, inactive bins, duplicate problem
reports, filters, export, the public map's location, live updates and channel access.
`tests/Feature/Database/SeederTest.php` runs the full seed twice.

## Later

- Resident reports, fill estimates, "no recent update", inspections and the monitoring dashboard: done in STEP 15, see [bin-monitoring.md](bin-monitoring.md). STEP 15 also re-encodes every bin photo, which removes its location data.
- Alerts and automatic collection (listeners for `BinOverflowDetected` and `BinProblemReported`): STEP 16.
- QR codes on bins: STEP 22.
