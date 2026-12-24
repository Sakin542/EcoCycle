# Collection route management (STEP 13)

Staff group scheduled pickups into routes, order them (by hand or with the optimizer),
assign each route to a collector and vehicle, and follow it live. Collectors work their
route on a phone, stop by stop. Residents see when the collector should reach them.

A route groups **existing** pickups. A `collections` row is still one pickup run, created
by `CollectionAssignmentService`; a route never makes its own runs, and every stop button
goes through the STEP 10 and 11 status flow and proof rules.

Software only: no GPS devices or IoT. Live location comes from the collector's phone
browser (`navigator.geolocation`), only after they agree. No paid map service or API key:
maps are OpenStreetMap tiles, "Navigate" opens a Google Maps link, and distances are
estimated on the server.

## Who can do what

| Permission | Granted to | Allows |
| --- | --- | --- |
| `routes.manage` (new) | Admin, Super Admin | `/admin/collection-routes`: build, order, assign, cancel, follow live, statistics, templates |
| `routes.view-assigned` | Collection Agent | `/collector/routes`: own assigned routes only |
| `collections.update-status` | Collection Agent | Start, stop buttons, location sharing and finish on their own route |
| `pickups.create` | Resident | Tracking of one of their own pickups |

The backend enforces all of this. A collector who opens someone else's route, or a draft
that is not assigned to them yet, gets 404. A resident asking about another resident's
pickup gets 404. Residents never receive the collector's position, the route or other
addresses. The staff pages also read the Step 10 assignment options, which need
`pickups.manage` (admins have both).

## Setup

```bash
cd backend
php artisan migrate                                # 2027_01_03_000001_create_collection_route_tables
php artisan db:seed --class=RolePermissionSeeder   # adds routes.manage for admins
php artisan db:seed --class=DevelopmentDataSeeder  # optional sample template + today's route (local only)
```

The backend container runs migrations and seeders on every start. The sample data uses
`firstOrCreate`, so a restart never resets a route; on a new day the first start adds that
day's sample route (three Dhanmondi pickups for `agent@ecocycle.test`).

The `scheduler` service (or a cron running `php artisan schedule:run`) runs
`ecocycle:prune-route-positions` every 15 minutes.

## Database

| Table | Holds |
| --- | --- |
| `collection_routes` | One route on one service date: `route_code`, name, date, optional slot (none = whole day), collector, vehicle, status, start and end point, planned start, planned distance and minutes, lifecycle stamps, `location_consent_at` |
| `collection_route_stops` | Ordered stops: `stop_type` (`pickup`; `bin` comes in Step 16), `collection_request_id`, `collection_id` (the run, once assigned), position, coordinates, planned arrival, service minutes, status (`pending`, `arrived`, `done`, `skipped`), arrival and finish times, skip reason, the two "resident told" stamps |
| `route_templates`, `route_template_areas` | Reusable rounds: weekdays, slot, preferred collector and vehicle, start and end point, the districts / upazilas / areas covered |
| `route_live_positions` | **One row per route**: the collector's latest latitude, longitude, accuracy and time. No history is kept, and the model is deliberately not audited. |

**One active route per pickup.** `collection_route_stops.active_request_id` holds the
request id while the route is draft, assigned or in progress, and `NULL` after it ends. It
has a UNIQUE index, so the database itself refuses a pickup on two active routes, even when
two staff members add it at the same moment.

**One route per template and date.** `collection_routes (route_template_id, service_date)` is unique.

## Building a route

1. **Choose the date and (optionally) a slot.** The page lists scheduled (or assigned, not yet
   started) pickups on that date that are on no active route. Filter by district, upazila or area.
2. **Tick pickups** and create the draft. Pickups without coordinates are accepted, marked
   **location missing**, and always kept last; they get no arrival time.
3. **Order the stops**: drag them, or use the ↑ ↓ buttons (keyboard and touch).
4. **Suggest a shorter order** shows the optimizer's order with the distance and time before
   and after, plus per-stop warnings. Nothing is saved until staff press **Use this order**.
5. **Assign** to a collector and vehicle.

At most `max_stops` (60) stops per route.

### Assignment: all or nothing

`CollectionRouteService::assign()` runs `CollectionAssignmentService::assignLocked()` for
every stop inside **one** database transaction (a savepoint per stop, so every failure is
reported). Collector limits per slot and day, vehicle type, capacity (the load adds up across
the route), expired papers and availability are checked exactly as for a single pickup. If
any stop fails, everything is rolled back and the answer lists each failing pickup:

```json
{ "message": "1 of 2 pickups could not be assigned, so nothing was changed.",
  "errors": { "stops.42": ["CR-20270105-AB12CD: VEH-0007 can carry 10 kg; this slot would need about 12 kg."] } }
```

Notifications (resident, collector) are sent only after the transaction commits.
`assign()` for a single pickup behaves exactly as before; it now wraps `assignLocked()`.

A collector does not see a route until it is assigned. Reassigning an assigned route checks
every pickup again. Pickups added to an assigned route are assigned at once (all or nothing).

### When pickups change elsewhere

Stops follow their pickup through model events (`RouteStopSync`), so every existing path is
covered without changing those services:

| Happens to the pickup | Stop |
| --- | --- |
| Run arrived or collecting | `arrived` |
| Run collected or partly collected | `done` |
| Run missed, route in progress | `skipped`, with the reason |
| Run missed, route not started | removed |
| Pickup cancelled or rejected, run cancelled | removed |
| Moved to another date or slot (reschedule) | removed |
| Given to another collector | removed |

A removed stop closes the gap, the route is re-timed (if not started), and the route's
creator and assigner get an in-app notification saying which pickup left and why.

On a route **in progress** only pending stops can be reordered; other changes are refused.
**Cancelling** a route leaves its pickups as they are: assigned pickups keep their collector
and can go on another route.

## Optimisation and times (estimates)

`RouteOptimizer` (PHP): nearest neighbour from the start point, then 2-opt with the start and
end points fixed.

- **Deterministic**: ties go to the stop earlier in the current order; 2-opt applies the first
  improving swap in a fixed scan order.
- **Never longer**: if nothing shorter is found, the current order is returned unchanged.
- Without a start point the current first stop stays first; without an end point the route
  ends at the last stop. In progress, only pending stops are reordered, starting from the last
  finished stop.

Distance and time come from the `App\Contracts\RouteDistanceCalculator` interface. The default
`StraightLineDistanceCalculator` uses straight-line (haversine) distance × `road_factor`
(1.3) at `average_speed_kmh` (20), plus `service_minutes` (6) at each stop. **Every figure is
an estimate**: no real roads, one-way streets or traffic, and the pages say so. Bind another
implementation in `AppServiceProvider` to replace it (Step 39).

**Arrival times** (`RouteTimingService`): from the route's start time (its own, else its
slot's start, else the earliest booked slot among its stops, never before opening time),
adding travel and service time stop by stop. A collector who would arrive **before** a stop's
booked slot waits for it to open. A warning is shown when an arrival is **after** the slot, or
outside operating hours. The optimizer minimises distance only, so its order can create such
warnings; staff decide.

## Collector navigation (`/collector/routes`)

A phone-first page for the day's route: the **next stop first** (address, instructions, waste
type, resident name and phone), then the map and the remaining stops.

| Button | Does (through the existing flow) |
| --- | --- |
| Start route | Route → in progress (on the service day only); the first stop's run → on the way (the resident gets the existing "on the way" notice) |
| Navigate | Opens `https://www.google.com/maps/dir/?api=1&destination=LAT,LNG` in a new tab |
| On my way / Arrived | Run → on the way / arrived (arrived implies on the way) |
| Collected / Partly collected | Weight + proof photo, as in Step 11; staff check the proof |
| Skip | Needs a reason; recorded as a missed pickup and the resident is told |
| Finish route | Blocked while stops are open, unless the collector gives a reason for each (each becomes missed). A stop being collected must be completed first |

After a stop is done or skipped, the next stop's run is set on the way automatically.

## Live pickup tracking

**Consent.** After starting the route the collector sees a short explanation and chooses
**Share my location** or **No, thanks**. The route works the same either way, and a
"Share my location" button stays available.

**Phone.** `navigator.geolocation.watchPosition`. At most one position every 20 seconds, and
only when it moved more than 10 m. A still phone re-sends every 2 minutes (asking for a fresh
fix), so the position does not look stale while sharing works. A **"Sharing your location"**
bar with a **Stop** button stays at the top.

**Server checks** (`POST /collector/routes/{id}/position`): only the assigned collector, only a
route in progress, `consent` must be true; refused when older than 120 s or in the future,
less accurate than ±150 m, or outside Bangladesh. An update less than 20 s after the last one,
or older than it, is ignored (`stored: false`).

**Deleted** when the collector presses Stop, when the route is completed or cancelled, and by
`ecocycle:prune-route-positions` when older than 2 hours.

**Live, over WebSockets.** `RouteBroadcaster` sends one push per route after each saved change
(position, stop status, order, start / finish / cancel); never for a rolled-back change.

- **Staff** (private `collection-routes`, needs `routes.manage`) get `route.changed` with the
  progress, stop statuses and the live position, so the route map and list move at once.
- **The collector** gets the same `route.changed` on their own `users.{id}`, so a reorder or a
  removed stop shows on their phone straight away.
- **Residents** get only `pickup.tracking` (`{ collection_request_id }`) on their own `users.{id}`;
  their card then asks `GET /collection-requests/{id}/tracking`. No position is ever pushed to them.
- "Location not updated recently" turns on by the browser clock after 3 minutes, without a request.
- Polling every 25 s is used only as a fallback while the WebSocket connection is down.

**Residents** see, on their own pickup page: "On the way", how many stops come before theirs,
an arrival window (e.g. 10:35–10:55), and the last update time. Never the position, the route
or other addresses. When the last position is older than 3 minutes: "Location not updated
recently", and the window comes from the plan plus the current delay.

**Notices, once each** (stamped on the stop, so never repeated): when the collector is on the
way to them (the existing Step 10 notice, sent when the run goes on the way), and when they
are about 15 minutes away (estimated from the live position).

**Phones and browsers.** The page must stay open: browsers stop location in the background or
when the screen is off. Location needs HTTPS, except on `localhost`.

**Rate limits.** The general API allows `API_RATE_LIMIT` requests a minute. Position updates
(`route-positions`, 10 a minute) and the live-status endpoints (`route-live`, 30 a minute: the
fallback polling and the resident's tracking refresh) have their own per-user limits instead.

## Progress and statistics

Progress: stops done, skipped and left, percent, and the delay in minutes (how far the next
stop is past its planned time, or how late the last arrival was).

**On time** = arrived inside the pickup's slot, with `on_time_tolerance_minutes` (10) either
side. Earlier is *early*, later is *late*. A stop without an arrival time (skipped, not
reached, or completed without pressing Arrived) is **not measured**, and never counted as on
time. The rate is on-time ÷ measured. `/admin/collection-routes/statistics` shows it in total
and by collector, route and area, for a date range (default: the last 30 days).

## Templates

A template stores weekdays, slot, preferred collector and vehicle, start and end point, and
the areas it covers. **Make route** for a date creates a **draft** route from the matching
unrouted pickups. It must be one of the template's weekdays. Pressing it twice for the same
date returns the same route (`created: false`); the unique index also covers two presses at
once. The route copies the template's values, so editing the template later never changes
routes already made.

## API

All under `/api/v1`. Full list: [API.md](API.md#collection-routes-step-13) and `backend/docs/openapi.yaml`.

| Method | Path | Who |
| --- | --- | --- |
| GET | `/admin/collection-routes` | `routes.manage` (filters `date`, `from`, `to`, `status`, `collector_id`, `search`) |
| GET | `/admin/collection-routes/unrouted?date=&pickup_time_slot_id=&area=` | `routes.manage` |
| POST | `/admin/collection-routes` | `routes.manage` |
| GET / PUT | `/admin/collection-routes/{id}` | `routes.manage` (PUT also `add_request_ids`, `remove_stop_ids`) |
| GET | `/admin/collection-routes/{id}/optimize` | `routes.manage` (preview, not saved) |
| PATCH | `/admin/collection-routes/{id}/reorder` | `routes.manage` (`stop_ids`) |
| PATCH | `/admin/collection-routes/{id}/assign` | `routes.manage` (`collector_id`, `vehicle_id`) |
| PATCH | `/admin/collection-routes/{id}/cancel` | `routes.manage` (`reason`) |
| GET | `/admin/collection-routes/{id}/progress` | `routes.manage` |
| GET | `/admin/collection-routes/{id}/live` | `routes.manage`, limit `route-live` |
| GET | `/admin/collection-routes/statistics?from=&to=&collector_id=` | `routes.manage` |
| GET / POST | `/admin/collection-routes/templates` | `routes.manage` |
| PUT | `/admin/collection-routes/templates/{id}` | `routes.manage` |
| POST | `/admin/collection-routes/templates/{id}/generate` | `routes.manage` (`date`) |
| GET | `/collector/routes?scope=today\|upcoming\|history` | `routes.view-assigned` |
| GET | `/collector/routes/{id}` | own route |
| PATCH | `/collector/routes/{id}/start` | own route |
| POST | `/collector/routes/{id}/stops/{stop}` | own route (`action`; multipart with `photo` for collected / partial) |
| POST | `/collector/routes/{id}/finish` | own route (`reasons: { stopId: text }`) |
| POST / DELETE | `/collector/routes/{id}/position` | own route, limit `route-positions` |
| GET | `/collection-requests/{id}/tracking` | own pickup, limit `route-live` |

## Frontend

| Page | Path |
| --- | --- |
| Route list | `/admin/collection-routes` |
| Route builder | `/admin/collection-routes/new` |
| Route detail with live map, reorder, optimise, assign, cancel | `/admin/collection-routes/:id` |
| On-time statistics | `/admin/collection-routes/statistics` |
| Templates | `/admin/collection-routes/templates` |
| Collector route list | `/collector/routes` |
| Collector route (phone) | `/collector/routes/:id` |
| Resident tracking card | on `/dashboard/collections/:id` |

Shared pieces are in `frontend/src/components/routes/` (`routeKit.jsx`: map, drag list,
polling that pauses on hidden tabs; `PickupTracking.jsx`).

## Configuration (`config/ecocycle.php`, `routes`)

| Key | Default | Env |
| --- | --- | --- |
| `road_factor` | 1.3 | `ROUTE_ROAD_FACTOR` |
| `average_speed_kmh` | 20 | `ROUTE_AVERAGE_SPEED_KMH` |
| `service_minutes` | 6 | `ROUTE_SERVICE_MINUTES` |
| `max_stops` | 60 | `ROUTE_MAX_STOPS` |
| `on_time_tolerance_minutes` | 10 | `ROUTE_ON_TIME_TOLERANCE_MINUTES` |
| `position_max_age_seconds` | 120 | `ROUTE_POSITION_MAX_AGE_SECONDS` |
| `position_max_accuracy_m` | 150 | `ROUTE_POSITION_MAX_ACCURACY_M` |
| `position_rate_per_minute` | 10 | `ROUTE_POSITION_RATE_LIMIT` |
| `live_rate_per_minute` | 30 | `ROUTE_LIVE_RATE_LIMIT` |
| `position_min_interval_seconds`, `position_stale_minutes`, `position_retention_hours`, `near_notice_minutes`, `bangladesh_bounds` | 20, 3, 2, 15, `[20.5, 88.0, 26.7, 92.75]` | |

## Testing

```bash
docker exec ecocycle-backend php artisan test --filter='CollectionRouteTest|RouteOptimizerTest'
```

`tests/Feature/Api/CollectionRouteTest.php` covers permissions, one collector opening another's
route, resident privacy, all-or-nothing assignment, capacity and collector limits, two staff
adding the same pickup, missing coordinates, arrival times and warnings, cancelled /
rescheduled / reassigned pickups, position rules, deletion after stop and finish, pruning, the
"15 minutes away" notice sent once, on-time statistics and templates run twice.
`tests/Unit/RouteOptimizerTest.php` covers the optimizer with 0, 1, 2 and many stops,
determinism, ties and "never longer".

## Later

- Smart bin stops (`stop_type = bin`): Step 16.
- Road-network distances, traffic and AI optimisation: Step 39 (replace `RouteDistanceCalculator`).
