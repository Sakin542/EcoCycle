# Waste collection management (STEP 10)

Residents book pickups at their saved addresses in a time slot with free capacity. They can
set up recurring pickups and report pickups that did not happen. Staff approve, schedule and
reschedule pickups and assign collectors and vehicles. Collectors record progress and the
collected quantity at each stop. Every status change is recorded with who made it.

## Who can do what

All routes need `auth:sanctum`, an active account and a verified email.

| Permission | Granted to | Allows |
| --- | --- | --- |
| `pickups.create` | Resident | `/collection-requests`, `/recurring-pickups`, `/missed-pickups` (own records only) |
| `collections.view-own` | Resident | `/collection-history`, `/collections/{id}` (own records only) |
| `pickups.view-assigned` | Collection Agent | `/collector/collections` (own runs only) |
| `collections.update-status` | Collection Agent | update progress on their own runs |
| `pickups.manage` | Admin, Super Admin | everything under `/admin/collection-*`, `/admin/collections/*`, `/admin/pickup-time-slots`, `/admin/missed-pickups` |

These permissions already existed, so no new ones were added. Other people's requests,
schedules, reports and runs return 404, so ids can't be probed. A resident can never mark
their own pickup completed, because only the assigned collector or staff can.

After pulling this step, run `php artisan migrate` and
`php artisan db:seed --class=PickupTimeSlotSeeder`. The backend container runs the full seed
on start.

## Models reused

| Spec item | Where it lives |
| --- | --- |
| Collection request (booking) | `collection_requests`. `requested_date` is the pickup date and `notes` holds the special instructions. New fields: `request_type`, `waste_category_id`, `waste_item_id`, `waste_description`, `estimated_quantity`, `quantity_unit`, `pickup_time_slot_id`, approval, cancellation and reschedule fields |
| Collection (physical run) | `collections`, extended with `scheduled_date`, `pickup_time_slot_id`, `assigned_by` and progress timestamps. One request can have several runs, so a missed run can be followed by a new one |
| Collector, vehicle | the existing `collectors` and `vehicles` tables. Runs point at `collectors`, not at users |
| Journey checkpoints | the existing `waste_tracking` table (assigned, en route, arrived, collected) |
| Assignment history | new `collection_assignments` table: one row per collector/vehicle assignment of a run |
| Status history | new `collection_status_histories` table, keyed by request (and run where relevant) |
| Notifications | the in-app plus queued-mail `WorkflowNotifier` from STEP 09, extended to collection requests |

The old `/pickup-requests` stub (answers 501) is unchanged.

## Collection lifecycle

```mermaid
flowchart TD
    R[Requested] --> P[Pending approval]
    P -->|approve| A[Approved]
    P -->|reject, reason required| X[Rejected]
    A -->|schedule| S[Scheduled]
    S -->|assign collector| C[Collector assigned]
    C -->|collector: on the way| O[On the way]
    O --> AR[Arrived]
    AR --> CO[Collecting]
    CO -->|quantity recorded| D[Completed]
    CO -->|part left, reason| PC[Partially completed]
    C & O & AR -->|collector or staff, reason| M[Missed]
    M -->|reschedule| S
    P & A & S & C -->|cancel| CA[Cancelled]
```

**Request statuses** (`CollectionRequestStatus`): `pending` (pending approval), `approved`,
`rejected`, `scheduled`, `assigned`, `in_progress`, `completed`, `partially_completed`, `missed`,
`cancelled`.

**Run statuses** (`CollectionStatus`): `assigned`, `en_route` (on the way), `arrived`,
`collecting`, `collected`, `partially_collected`, `missed`, `failed`, `cancelled`, `delivered`.

**Rescheduled** is not a status. The request keeps its status, gets a `rescheduled` history
row (old → new date and slot), and its `reschedule_count` goes up.

Rules:

- Collectors can only move forward through their own run: on the way → arrived → collecting →
  collected or partially collected, or missed at any earlier point.
- Collected and partially collected need the actual weight or quantity. Partially collected
  and missed need a reason. The collector can attach an optional proof photo, stored on the
  private disk and served by signed URL.
- Staff status changes (`PATCH /admin/collections/{id}/status`) are limited per status by
  `staffNextStatuses()`. Cancelling or marking missed needs notes.
- Each change records who made it, a timestamp on the run (`assigned_at`, `en_route_at`,
  `arrived_at`, `collecting_at`, `completed_at`) or the request (`approved_at`, `scheduled_at`,
  `completed_at`, `cancelled_at`), and a history row. History rows can't be edited or deleted.
  Requests, runs, recurring schedules, time slots and missed reports are also audited
  (`RecordsAudit`).

## Requests

`POST /collection-requests`:

| Field | Rules |
| --- | --- |
| `address_id` | required; one of the resident's own saved (not deleted) addresses |
| `waste_category_id` | required; an active category |
| `waste_item_id` | optional; an active item of that category |
| `request_type` | required: `regular_household`, `recyclable`, `organic`, `e_waste`, `bulk`, `construction`, `special`, `report_cleanup` |
| `waste_report_id` | required for `report_cleanup`; one of the resident's own waste reports |
| `estimated_quantity`, `quantity_unit` | optional; greater than 0; unit `kg`, `item` or `liter` (defaults to the category's unit) |
| `requested_date` | required; `Y-m-d`, today up to 60 days ahead |
| `pickup_time_slot_id` | required; must be available (see below) |
| `waste_description`, `special_instructions` | optional text |

`user_id`, `status` and `request_code` are set by the server. The resident can change a
request (`PUT`) while it is pending, approved or scheduled; moving a scheduled request sends it
back to approved for confirmation. `DELETE` cancels the request until the collector is on the
way. Cancelled requests are kept, never deleted.

## Time slots and capacity

`pickup_time_slots`: `name`, `start_time`, `end_time`, `capacity` (bookings per date),
`operating_days` (ISO 1 = Monday … 7 = Sunday), `service_districts` (JSON; empty = every
district), `is_active`. The seeder creates Morning 08–10, Late morning 10–12, Afternoon 12–14,
Late afternoon 14–16 and Evening 16–18, Saturday to Thursday, capacity 20 each. These are
development examples. Staff manage slots at `/admin/pickup-time-slots`. Slots are switched off
rather than deleted, and lowering a capacity never cancels existing bookings.

A slot can be booked on a date only if all of these hold, checked in this order:

1. the date is not a configured holiday;
2. it is at most `max_days_ahead` days ahead;
3. the slot is active and runs on that weekday;
4. it lies inside the configured operating hours;
5. it starts at least `min_lead_hours` from now;
6. it serves the address's district;
7. fewer than `capacity` requests that still hold a booking (pending to in progress) use it
   that day.

`GET /pickup-time-slots/availability?date=&address_id=` shows each slot with `booked`,
`remaining`, `available` and the reason when it can't be booked.

**Overbooking is prevented on the server.** `CollectionSchedulingService::reserve()` runs inside
the same transaction that saves the request. It locks the slot row (`SELECT … FOR UPDATE`) and
counts the bookings while holding the lock. Two people trying for the last place are
serialised: the second sees the first booking and gets a 422. What the frontend shows is never
trusted.

Collector capacity is enforced when a collector is assigned (see below), not when the resident
books.

## Scheduling, rescheduling and assignment

- **Approve / reject**: `PATCH /admin/collection-requests/{id}/approve|reject`. Rejecting needs a
  reason, which the resident sees.
- **Schedule**: `PATCH /admin/collections/{id}/schedule` confirms the booked date and slot, or
  moves it to another one (capacity checked). A pending request is approved on the way.
- **Reschedule**: `PATCH /admin/collections/{id}/reschedule` with `requested_date` and
  `pickup_time_slot_id` (both required), plus an optional `reason`. It works for approved,
  scheduled, assigned and missed requests. An assigned collector keeps the job if they and their
  vehicle are still free at the new time; otherwise the assignment is released and the request
  waits for a new collector. A missed request becomes scheduled again. The resident and the
  collector are told.
- **Assign**: `PATCH /admin/collections/{id}/assign` with `collector_id`, optional `vehicle_id`
  and `notes`. The first assignment creates the run; a later one reassigns it and closes the
  previous `collection_assignments` row. The checks run on locked collector and vehicle rows:
  - the collector is verified, available or on duty, and an active user;
  - they have fewer than `collector_max_per_slot` live runs in that slot and fewer than
    `collector_max_per_day` that day;
  - the vehicle is not in maintenance or retired, and its type suits the request
    (bulk/construction: truck or pickup; e-waste, special and report cleanup: truck, pickup or
    van; others: any type);
  - the vehicle is not out with another collector in the same slot, and its capacity covers the
    estimated load of all runs in that slot (items and litres converted with `kg_per_item` and
    `kg_per_liter`);
  - bulk, construction, special, e-waste and report-cleanup pickups need a vehicle.

`GET /admin/collection-scheduling/options?date=&pickup_time_slot_id=` lists collectors with their
day and slot load, plus vehicles and slots.

**Timezone.** Pickup dates and slot times are local service times in
`ecocycle.collection.timezone` (Asia/Dhaka). Timestamps are stored in UTC (`APP_TIMEZONE`) and the
API returns them as ISO 8601. "Today", lead times, slot ends and the scheduler all use the
service timezone.

## Recurring pickups

`recurring_pickup_schedules` stores the address, category, optional item, type, quantity, notes,
and the recurrence:

| Field | Meaning |
| --- | --- |
| `recurrence_type` | `daily`, `weekly`, `biweekly`, `monthly` or `custom` |
| `recurrence_interval` | the step: days for daily and custom, a multiplier otherwise |
| `preferred_weekday` | 1–7, for weekly and biweekly |
| `preferred_day_of_month` | 1–28, for monthly |

It also stores the slot, `start_date`, an optional `end_date`, `next_scheduled_at` and a status
(`active`, `paused`, `cancelled`, `ended`). Residents create, edit, pause, resume and cancel their
schedules (`DELETE` cancels). Resuming continues from today; occurrences that fell while it was
paused are not booked afterwards.

```mermaid
flowchart TD
    CRON[Scheduler 00:15 Asia/Dhaka] --> CMD[ecocycle:generate-recurring-pickups]
    CMD --> DUE{Active schedules with next date ≤ today + N days}
    DUE --> JOB[GenerateRecurringPickups job per schedule]
    JOB --> PAST{Date already passed?}
    PAST -->|yes| SKIP1[Record skipped]
    PAST -->|no| HOL{Holiday?}
    HOL -->|yes| SKIP2[Record skipped: holiday]
    HOL -->|no| CLAIM[Insert generation row: unique schedule + date]
    CLAIM -->|already exists| STOP[Stop: already generated]
    CLAIM --> SLOT{Reserve preferred slot}
    SLOT -->|full or closed + next_slot| OTHER[Try other active slots that day]
    SLOT -->|ok| REQ[Create approved request + notify resident]
    OTHER -->|ok| REQ
    OTHER -->|none| SKIP3[Record skipped with reason]
    REQ --> ADV[Advance next date; end the schedule after end_date]
    SKIP1 --> ADV
    SKIP2 --> ADV
    SKIP3 --> ADV
```

- **Idempotent.** Each occurrence first claims a row in `recurring_pickup_generations`, which is
  unique on `(recurring_pickup_schedule_id, scheduled_for)`. Running the command twice, or two
  workers at once, never creates a second request. The job is also `ShouldBeUnique` per
  schedule and day.
- Paused, cancelled and ended schedules generate nothing, and end dates are respected.
- Generated requests are created as **approved** (agreed once with the schedule); staff still
  schedule and assign them. The resident gets a "recurring pickup coming up" notification.
- Failures are recorded with `generation_status = failed` and the error message, for staff to
  review. Skips are recorded with their reason.

Scheduler (`routes/console.php`; needs `php artisan schedule:work` in development or a cron entry
in production):

```php
Schedule::command('ecocycle:generate-recurring-pickups')->dailyAt('00:15')->timezone(config('ecocycle.collection.timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('ecocycle:send-pickup-reminders')->dailyAt('18:00')->timezone(config('ecocycle.collection.timezone'))->withoutOverlapping();
```

The generator queues one job per schedule; run a worker for the default queue (Horizon or
`php artisan queue:work`). `--sync` generates in-process, and `--date=Y-m-d` sets "today" for
back-filling or testing.

## Missed pickups

`POST /missed-pickups` (multipart): `collection_request_id`, `reason` (`collector_no_show`,
`delayed`, `partial_collection`, `wrongly_completed`, `cancelled_unnotified`), `description`
(10–2000 characters), and an optional `image` (JPG, PNG or WebP, up to 5 MB, private disk).

- The request must be the resident's own; otherwise it returns 422.
- A report is accepted once the booked slot has ended, or when the request is already missed,
  partially completed, completed or cancelled. **A pickup is never marked missed just because
  its time passed**: the request becomes Missed only when a collector reports it or staff confirm
  the report.
- One active report per request. The service checks this, and so does a unique index on
  `(collection_request_id, active_slot)`. `GET /missed-pickups/eligible` lists the pickups that
  can be reported now.

Report statuses: `reported` → `under_review` → `confirmed` → `rescheduled` | `resolved`, or
`rejected`.

Staff use `PATCH /admin/missed-pickups/{id}/review` with `status` (`under_review`, `confirmed`,
or `rejected`, which needs `review_notes`). Confirming marks the request and its live run missed.

`PATCH /admin/missed-pickups/{id}/resolve` takes `action`:

- `reschedule`: needs `requested_date` and `pickup_time_slot_id`; `collector_id` and `vehicle_id`
  are optional. It books a new run, keeping the missed one.
- `resolve`: closes the report without a new pickup.

Both need `resolution_notes`. Every step is audited and added to the request's history, and the
resident is told the outcome.

## Collection history

- `GET /collection-history`: the resident's own pickups. `GET /admin/collection-history`: every
  pickup, plus `meta.summary` (counts by status, completed, kilograms collected).
- Filters: `search` (reference or description; staff also resident name and email), `status`,
  `request_type`, `waste_category_id`, `pickup_time_slot_id`, `from` / `to` (pickup date),
  `area` (address district, upazila or area), and for staff `collector_id` and `vehicle_id`.
  Also `sort`, `page`, `per_page`.
- `GET /collections/{id}`: the resident's own pickup, including:
  - request and scheduling details and progress;
  - every run, with collector, vehicle, collected weight, notes, proof photo and tracking;
  - status history (staff names shown as "EcoCycle team");
  - missed pickup reports;
  - the notifications sent about it.
- Staff see resident contact details and assignment history. Collectors see the address, the
  instructions and the resident's name and phone, never the email.

## Notifications

All go through `WorkflowNotifier`: an in-app row plus a queued email. They are sent only after a
change commits, and the same event for the same person and pickup is not repeated within 10
minutes (a reschedule's dedupe key includes the new date and slot).

| Event | Recipient |
| --- | --- |
| submitted, approved, rejected, scheduled, rescheduled | resident |
| collector assigned, completed, partially completed, missed, cancelled | resident |
| collector on the way | resident (in-app only) |
| missed pickup confirmed / reviewed / resolved | resident |
| recurring pickup coming up (when generated) | resident |
| day-before reminder | resident (in-app only) |
| assigned, reassigned (to or away from them), schedule changed, cancelled | collector |

## API summary

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/pickup-time-slots`, `/pickup-time-slots/availability` | signed in |
| GET, POST | `/collection-requests` | pickups.create |
| GET, PUT, DELETE | `/collection-requests/{id}` | pickups.create (own) |
| GET, POST | `/recurring-pickups` | pickups.create |
| GET, PUT, DELETE | `/recurring-pickups/{id}`; PATCH `…/pause`, `…/resume` | pickups.create (own) |
| GET, POST | `/missed-pickups`; GET `/missed-pickups/eligible`, `/missed-pickups/{id}` | pickups.create (own) |
| GET | `/collection-history`, `/collections/{id}` | collections.view-own (own) |
| GET | `/collector/collections`, `/collector/collections/{id}` | pickups.view-assigned (own runs) |
| PATCH | `/collector/collections/{id}/status` | collections.update-status (own runs) |
| GET | `/admin/collection-requests`, `/admin/collection-requests/{id}` | pickups.manage |
| PATCH | `/admin/collection-requests/{id}/approve`, `…/reject` | pickups.manage |
| PATCH | `/admin/collections/{id}/schedule`, `…/assign`, `…/reschedule`, `…/status` | pickups.manage |
| GET | `/admin/collection-scheduling/stats`, `…/calendar?from&to`, `…/options` | pickups.manage |
| GET | `/admin/collection-history` | pickups.manage |
| GET, POST | `/admin/pickup-time-slots`; PUT `/admin/pickup-time-slots/{id}` | pickups.manage |
| GET | `/admin/missed-pickups`; PATCH `…/{id}/review`, `…/{id}/resolve` | pickups.manage |

In `/admin/collections/{id}` and `/collections/{id}`, `{id}` is the **collection request**.
Collector routes use the run id.

Rate limits: bookings, recurring schedules and missed pickup reports are limited to 10 per minute
and 60 per hour per user, on top of the general API limit.

## Configuration (`config/ecocycle.php`)

| Key | Env | Default |
| --- | --- | --- |
| `collection.timezone` | `COLLECTION_TIMEZONE` | Asia/Dhaka |
| `collection.operating_hours.start` / `.end` | `COLLECTION_HOURS_START` / `_END` | 07:00 / 20:00 |
| `collection.min_lead_hours` | `COLLECTION_MIN_LEAD_HOURS` | 2 |
| `collection.max_days_ahead` | `COLLECTION_MAX_DAYS_AHEAD` | 60 |
| `collection.holidays` | `COLLECTION_HOLIDAYS` (comma-separated `Y-m-d`) | none |
| `collection.collector_max_per_slot` / `_per_day` | `COLLECTOR_MAX_PER_SLOT` / `_PER_DAY` | 4 / 16 |
| `recurring_pickups.generate_days_ahead` | `RECURRING_GENERATE_DAYS_AHEAD` | 3 |
| `recurring_pickups.on_unavailable` | `RECURRING_ON_UNAVAILABLE` (`next_slot` or `skip`) | next_slot |

## Frontend

| Route | Page |
| --- | --- |
| `/dashboard/request-collection` | book a pickup: address, type, category, item, quantity, description, date with live slot availability, instructions |
| `/dashboard/recurring-pickups` | create, edit, pause, resume and cancel recurring schedules |
| `/dashboard/collection-history` | the resident's pickups with search and filters |
| `/dashboard/collections/:id` | one pickup: progress, scheduling, runs, collector, vehicle, collected weight, evidence, missed reports, history, notifications; change date or cancel |
| `/dashboard/missed-pickups` | report a missed pickup and follow the outcome |
| `/admin/collection-scheduling` | stats cards; request list; day/week/month calendar filtered by collector, vehicle, status and area; missed pickup handling; time-slot settings; a panel per request to approve, reject, schedule, reschedule, assign and change status |
| `/admin/collection-history` | all collection records with filters, pagination and totals |
| `/collector/collections` | today's, upcoming and past pickups: map, directions, instructions, progress buttons, collected quantity, partial or failed collection, proof photo |

## Testing

```bash
php artisan test
php artisan test --filter='CollectionRequest|CollectionScheduling|RecurringPickup|MissedPickupAndHistory'
```

| File | Covers |
| --- | --- |
| `tests/Feature/Api/CollectionRequestTest.php` | create and track; guests refused; another user's address; inactive category / mismatched item; invalid dates (past, too far, closed day, started slot, holiday); availability; inactive and out-of-district slots; full slots; back-to-back attempts on the last place; update and cancel; no access to others' requests |
| `tests/Feature/Api/Admin/CollectionSchedulingTest.php` | approve, reject, schedule, stats, calendar; reschedule within capacity; assignment conflicts (slot load, unavailable or unverified collectors, shared vehicle, vehicle type, capacity, required vehicle); reassignment history; collector progress, quantity rule, residents can't complete; partial / failed collection; RBAC; time-slot configuration |
| `tests/Feature/Api/RecurringPickupTest.php` | create, view, edit; generation; no duplicates; pause and resume; cancelled schedules don't generate; end dates; holidays, full slots, `next_slot` and `skip` |
| `tests/Feature/Api/MissedPickupAndHistoryTest.php` | reporting after the slot ends, with photo; one active report; other users' collections refused; review, confirm, reschedule with a new collector; resolution history in the audit log and status history; rejection needs a reason; history filtering, pagination and ownership; admin records and status history |

The tests fix the clock at Monday 4 January 2027, 09:00 Asia/Dhaka. Back-to-back attempts on the
last place are tested in sequence; the slot-row lock is what serialises truly concurrent
requests in MySQL.
