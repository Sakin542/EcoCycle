# Collector management (STEP 11)

Staff register collectors and verify them. Only verified collectors get the collection agent
role and can be given pickups. Collectors work through their pickups for the day and record
the weight and a photo at each stop. Every photo is checked automatically when it is uploaded,
and staff then verify or reject it. Daily statistics follow Bangladesh time (Asia/Dhaka).

This step builds on [waste collection management](waste-collection-management.md) (STEP 10).
Vehicle management (STEP 12), routes (STEP 13), QR codes (STEP 22) and rewards (STEP 31) come later.

## Who can do what

| Permission | Granted to | Allows |
| --- | --- | --- |
| `pickups.manage` | Admin, Super Admin | `/admin/collectors*`, assigning pickups, checking proof |
| `pickups.view-assigned` | Collection Agent | `/collector/profile`, `/collector/stats`, `/collector/collections*` (own runs only) |

Giving or removing the collection agent role goes through `UserPolicy::assignRoles`. Staff
can only change people below their own level. A collector's attempt to open someone else's
pickup returns `404`.

## Setup

```bash
cd backend
php artisan migrate                                       # 2027_01_01_000001_add_collector_management_fields
php artisan db:seed --class=DevelopmentDataSeeder         # optional: dev collectors and today's pickups
php artisan queue:work                                    # residents' "collector assigned" email is queued
```

The migration only adds columns and indexes, and `down()` removes them again. The seeder uses
`firstOrCreate`, so it leaves rows that already exist unchanged.

| Table | New columns |
| --- | --- |
| `collectors` | `service_area`, `emergency_contact_name`, `emergency_contact_phone`, `staff_notes`, `verified_by`, `verified_at`, `verification_note` |
| `collections` | `delivered_at`, `failed_at`, `proof_latitude`, `proof_longitude`, `proof_hash`, `proof_checks` (JSON), `verification_status`, `verified_by`, `verified_at`, `verification_note` |

STEP 10 already records `assigned_by`, `assigned_at`, `en_route_at` (the start time),
`completed_at` and `failure_reason`, so this step reuses them.

## Registering and verifying collectors

1. Staff pick an existing user who is active and has a verified email
   (`GET /admin/collectors/candidates`). Nobody can register themselves.
2. `POST /admin/collectors` creates the profile as `pending` and `off_duty`. If no employee
   code is given, the next free `EMP-0000` code is used.
3. `PATCH /admin/collectors/{id}/verification` with `decision`:
   - `verified` gives the user the collection agent role.
   - `rejected` needs a `note`. It removes the role; a user left with no roles gets
     `resident`. The collector is set to off duty. Rejection is refused while the collector
     still has open pickups or cleanup jobs.

The collector gets an in-app notification for each decision.

## Profile

| Field | Staff | Collector |
| --- | --- | --- |
| Employee code, joining date, service area, staff notes | edit | sees all but the staff notes |
| Emergency contact | edit | edit |
| Availability (`available`, `on_duty`, `off_duty`, `on_leave`) | edit | edit (can't go available or on duty until verified) |

A signed-in agent with no collector profile gets `404`, with the message "Your account has no
collector profile yet. Ask an administrator to register you as a collector."

## Assigning pickups

A collector can be chosen only when all of these are true:

- They are verified.
- Their account is active.
- They hold `pickups.view-assigned`.
- They are `available` or `on_duty`.
- They are not the resident who booked the pickup.

STEP 10's per-day and per-slot limits still apply.

A pickup has one open run at a time. Reassigning moves that run to the new collector and
records the move in `collection_assignments`. If no vehicle is chosen, the run keeps its
vehicle, or else gets the collector's current vehicle.

The first assignment notifies the resident in the app and by email
(`PickupAssignedNotification`, queued). The collector is notified in the app and by email, as in STEP 10.

## The collector's day

`GET /collector/collections?scope=` has three tabs:

- `today`: today's pickups, plus overdue ones that are still open.
- `upcoming`: future pickups that are still open.
- `history`: finished pickups. `past` is still accepted.

The resident's phone number is shown only while the pickup is open.

```text
assigned ─▶ en_route ─▶ arrived ─▶ collecting ─▶ collected | partially_collected ─▶ delivered
   └──────────┴──────────┴─▶ missed  (failed: needs a reason, uses STEP 10's missed-pickup flow)
```

- A pickup can't be started (`en_route`) before its date in Asia/Dhaka. `can.start` tells the app.
- Collected and partly collected go through `POST /collector/collections/{id}/complete`,
  which needs a weight and a photo. It works from `en_route`, `arrived` or `collecting`.
- Every step is written to `waste_tracking` and to the status history.

## Proof of collection

The photo must be a JPEG, PNG or WebP of up to 5 MB, and it must decode as a real image. It is
stored on the private `local` disk, and the API returns a signed URL that expires. Without the
signature the file returns `403`.

### Automatic check on upload

`ProofCheckService` runs these checks and stores the result in `collections.proof_checks`. The
app shows it as `proof_check.auto`.

| Check | Pass | Warn / skipped |
| --- | --- | --- |
| `image` | The file is a real photo | — |
| `duplicate` | The photo is not proof for any other pickup | The same photo for another pickup is **refused** (`422`) |
| `location` | Taken within 300 m of the address (from the app's location or the photo's GPS data) | No location, or too far away. Skipped if the address has no map pin |
| `time` | The photo's capture time is on the pickup day, within 24 hours of upload | Taken earlier. Skipped if the photo has no capture time |
| `ai` | The vision model recognises waste of the requested category | Not confident (below `services.vision.confident_threshold`) or a different category. Skipped if the model is off or unreachable |

The overall result is `passed`, or `needs_review` if any check warned. The automatic check
never verifies a proof on its own: a person always decides.

### Staff check

`PATCH /admin/collections/{collection_request}/verify-proof` with `decision`:

- `verified` confirms the proof.
- `rejected` needs a `note`, which the collector sees.

Nobody can verify their own pickup (`403`). After a rejection, the collector calls `complete`
again with a new photo. The same photo is refused, and the old file is kept for the audit trail.

## Daily statistics

`GET /admin/collectors/stats?date=Y-m-d` returns team totals plus one row per collector.
`GET /collector/stats?date=` returns the collector's day plus the last 7 days.

| Field | Meaning |
| --- | --- |
| `due` | Runs scheduled that day, excluding cancelled ones |
| `open` | Runs still in progress |
| `completed` | Collected, partly collected or delivered |
| `failed` | Missed |
| `weight_kg` | Weight collected on completed runs |
| `verified` | Runs whose proof staff verified |
| `awaiting_check` | Runs whose proof waits for a staff check |
| `completion_rate` | Completed ÷ finished runs; `null` when no run has finished |

Days start and end at midnight Asia/Dhaka.

## Notifications

| Event | Who | Channel |
| --- | --- | --- |
| Collector verified or rejected | Collector | In-app |
| Pickup assigned (first time) | Resident | In-app + email (`PickupAssignedNotification`, queued) |
| Pickup assigned or reassigned | Collector | In-app + email (STEP 10) |
| Proof verified or rejected | Collector | In-app |

`PickupCompletedNotification` is not sent in this step.

## Configuration (`config/ecocycle.php`)

| Key | Env | Default |
| --- | --- | --- |
| `collection.proof_max_distance_meters` | `PROOF_MAX_DISTANCE_METERS` | 300 |
| `collection.proof_max_age_hours` | `PROOF_MAX_AGE_HOURS` | 24 |
| `collection.timezone` | — | Asia/Dhaka |

## Frontend

| Page | Who | What |
| --- | --- | --- |
| `/admin/collectors` | Staff | Day statistics, search and filters, register, edit, verify or reject |
| `/admin/pickup-assignments` | Staff | Tabs for pickups that need a collector, approved, assigned, on the way, proof to check and proof rejected. Each pickup opens the STEP 10 drawer, which now has a proof block |
| `/collector/pickups` | Collector | Availability and emergency contact, today's numbers, Today/Upcoming/History tabs, start, arrive, collect with weight, camera photo and location, deliver, report a failure, resend a rejected proof |

`/collector/collections` still works and opens the same page.

## Differences from the STEP 11 spec

Where the spec and STEP 10 disagreed, STEP 10 was kept:

1. Reassigning keeps the same run and adds a row to `collection_assignments`, instead of cancelling the run and creating a new one.
2. The STEP 10 statuses `arrived`, `collecting` and `partially_collected` stay. "Failed" is STEP 10's `missed` with its missed-pickup flow. `delivered` is new.
3. The endpoints reuse STEP 10 paths:
   - Assigning uses `/admin/collections/{id}/assign` and `/admin/collection-scheduling/options`.
   - Proof waiting for a check is listed with `/admin/collection-requests?proof=pending`.
   - The collector API stays at `/collector/collections/...`.

   The pages use the spec's paths (`/admin/pickup-assignments`, `/collector/pickups`).
4. Collectors who are off duty can't be assigned, as in STEP 10. The spec only excluded those on leave.
5. This guide is at the repository root, like the other guides, not in `backend/docs/`.
6. Collectors keep STEP 10's email as well as the in-app message when they are assigned or reassigned.
7. A pickup can be completed from `en_route`, `arrived` or `collecting`.

## Testing

```bash
cd backend
php artisan test --filter='CollectorManagementTest|CollectorPickupTest'
php artisan test
```

- `tests/Feature/Api/Admin/CollectorManagementTest.php` covers registration, verification and
  roles, the rule blocking rejection, profile edit limits and access.
- `tests/Feature/Api/CollectorPickupTest.php` covers eligibility, reassignment history, the
  default vehicle, the status flow, failed pickups, proof validation, rejection and
  resubmission, self-verification, tabs and `404`s, Dhaka-midnight statistics and the
  automatic check.
