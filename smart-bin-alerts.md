# Smart bin alerts (STEP 16)

Alerts and emptying jobs for smart bins, built on [smart bin management](smart-bin-management.md) (STEP 14) and
[bin monitoring](bin-monitoring.md) (STEP 15). **No sensors or IoT** (and so no fire, temperature or sensor-failure alerts):
every alert comes from real readings people enter, overflow events, the "no recent update" rule and problem reports.
**Estimates never open an alert.**

Everything is live: alerts and tasks push `smart-bin.changed` (parts `alert`, `task`) on the private `smart-bins` channel, and
in-app messages arrive on each person's `users.{id}` channel. The sidebar's alert count updates by itself.

## Alert types

Limits are the STEP 14 ones in `config/ecocycle.php` → `smart_bins` (`almost_full` 80, `full` 95, `overflowing` 100). They are
not written again anywhere else.

| Type | Severity | Opens when | Resolves automatically when | In-app (default) | Email | Automatic action |
|---|---|---|---|---|---|---|
| `almost_full` | ℹ info | real level from `almost_full` to `full` − 1 | level below `almost_full` − 5 (75 %), or a higher alert | off (alerts page only) | daily summary, off by default | none |
| `full` | ! warning | real level from `full` to `overflowing` − 1, or status full | level below `full` − 5 (90 %), emptied, or overflow | on | 08:00 daily summary | collection task, **high**, due in 24 h |
| `overflow` | ⚠ critical | an open overflow event (level 100 %, or reported by a person) | the overflow event closes (emptied, level below full, resolved by staff) | on, **always** | **at once** | collection task, **urgent**, due in 6 h (an existing task is raised) · the collector of the bin's task or route is told · reminders at 2 h and 6 h if nobody acknowledges |
| `no_recent_update` | ! warning | the STEP 15 rule: no real reading for 48 h (or the bin's own limit), or never updated | a new real reading | on | 08:00 daily summary | none |
| `damaged` | ! warning | an open problem report of type damaged, blocked or lid broken. From **residents only once it is confirmed** | the problem is resolved or rejected | on | 08:00 daily summary | none (staff can turn the report into a maintenance job, STEP 14) |

### Rules

- **One unresolved alert per bin and type**: UNIQUE `open_key` ("bin:type") in the database, and in the code.
- **One level alert per bin**: almost full, full and overflow never show together (UNIQUE `level_key`). When a bin gets worse
  the higher alert opens and the lower one is resolved with **"Replaced by a higher alert."**
- **The 5-point rule** (`bin_alerts.clear_margin`): a level alert is resolved only when the level is 5 points below its limit,
  so a bin hovering at 94–96 % does not open and close alerts all day. Example: full opens at 95 %, stays at 92 %, ends at 89 %
  (and almost full opens again, because 89 ≥ 80).
- **Inactive or archived bins** have no alerts (they are resolved). **In maintenance** only `damaged` stays; the others are
  resolved with "Maintenance started."
- **Resolved by hand** while the cause still exists: a note is required, and the alert does not open again until the cause has
  ended and come back (`suppressed`). An automatic resolve leaves `resolved_by` empty.
- **Acknowledge** (one or many): "someone has seen it"; it stops the overflow reminders.

### When alerts are checked

1. After every saved bin change (readings, emptied, status, maintenance, problems), once the transaction is saved
   (`BinAlertQueue` → `BinAlertService::evaluate`). The STEP 14 events `BinOverflowDetected` and `BinProblemReported` do the same.
2. Every 15 minutes, `ecocycle:check-bin-alerts` checks every bin: missed alerts, "no recent update" (time passing is not an
   event), and old alerts to resolve. It also sends the overflow reminders. **Running it twice changes nothing.**
3. Two events at the same moment lock the bin row; the UNIQUE keys catch anything left: one alert, one message.

## Notifications

| Who | What | How |
|---|---|---|
| Staff with `smart-bins.manage` | every new alert, by their preferences | in-app (almost full off by default; overflow can't be switched off) |
| Staff | overflow | email at once (queued) |
| Staff | full, damaged, no recent update still open | **one** summary email at 08:00 (Dhaka); none when there is nothing |
| Staff | overflow not acknowledged | one reminder after 2 h, one after 6 h, then nothing |
| Staff | more than 5 alerts within 10 minutes | one combined message ("7 bin alerts in the last 10 minutes") instead of many |
| The collector of the bin's task or route | overflow | in-app |
| The collector given a task | the task | in-app |
| Residents who reported the bin | it was emptied or fixed | one in-app message |

- **Sent once per alert and person**: every message is a row in `smart_bin_alert_deliveries` with a UNIQUE
  (user, dedupe key, channel). WorkflowNotifier was not used: it only prevents repeats for 10 minutes and only accepts waste
  reports and collection requests. `BinAlertNotifier` is a small notifier just for bins.
- **Preferences** (`/admin/smart-bin-alerts` → My alert preferences): in-app and email per alert type, per admin. Email for
  overflow is immediate; for the others it means "include in the daily summary".
- **Emails go through the queue** (default queue: the `queue-default` container). The scheduler container runs the commands.
  Both already existed (STEP 12); the jobs table was empty when STEP 16 was added.
- **The seeder sends nothing** (`BinAlertNotifier::quietly`), although it runs on every container start.

## Automatic collection tasks

`smart_bin_collection_tasks` are emptying jobs for bins. They are **not** `collection_requests`: those belong to a resident,
need an address and use a slot booking. No fake residents or addresses are made, and residents' slot places are not used.

| Field | Meaning |
|---|---|
| `task_code` | BT-YYYYMMDD-XXXX |
| `priority` | normal, high (full), urgent (overflow) |
| `status` | pending (waiting for approval) → approved → planned → in_progress → completed; or failed (plan it again) or cancelled |
| `created_automatically`, `due_at` | full: 24 h; overflow: 6 h (`bin_alerts.tasks`) |
| `collector_id`, `vehicle_id`, `planned_date`, `pickup_time_slot_id` | the plan (directly, or the route's) |
| `route_stop_id` | the route stop while on a route |
| `level_before`, `estimated_load_kg` | the real level, and the **estimated** load |
| `completed_at`, `collected_weight`, proof photo, `reading_id` | the "emptied" reading it saved |
| `failure_reason`, `cancellation_reason`, `notes` | |

- **One active task per bin** (UNIQUE `active_bin_id`, and the code). Full turning into overflow **raises** the existing task
  (urgent, due within 6 h).
- **Mode** (`BIN_TASK_MODE`): `approve` (default; staff approve each automatic task) or `automatic` (ready to plan at once).
  The tasks page shows the current mode.
- Staff can also **create a task by hand**.
- **Emptied before it started**: the task is cancelled ("The bin was emptied before the task started.").
- **Planning**: assign it directly to a collector (and vehicle) on a date (and slot), or **add it to a route** as a `bin` stop
  (STEP 13 stop type). The same checks as pickups: the collector's limits (`collector_max_per_slot`, `collector_max_per_day`,
  pickups and bin tasks counted together), vehicle availability (`VehicleAvailabilityService`: status, maintenance, documents,
  other work) and capacity. **Capacity counts pickups and bins together, both ways**: a bin task is refused when the vehicle's
  pickups plus bins would exceed it, and a pickup is refused when the vehicle's bins plus pickups would.
- **Load estimate** = capacity (litres) × real level × kg per litre of the waste category (`bin_alerts.tasks.kg_per_litre`;
  e.g. organic 0.55, plastic 0.05, general 0.25). Every page says "estimate".
- **Completed** by the collector (photo required, weight optional): the bin is saved as **emptied** through the STEP 14
  `SmartBinReadingService`, which closes the overflow event, resolves the alerts and residents' full reports.
- **Failed**: the reason is required, the alert **stays open**, and staff plan it again.

### Bin stops on routes

- The route builder lists the bin tasks ready to plan ("Add bin stops"). On an assigned route a bin is checked at once against
  the route's collector and vehicle; assigning a route checks every bin stop (all or nothing, like pickups).
- Bin stops are **squares labelled "B1, B2…"** on the map and in the list (pickups are round), with a "🗑 Bin stop" badge.
- The optimizer, the arrival times (service time `bin_alerts.tasks.service_minutes`, 8 min) and the capacity include bin stops.
  On-time statistics stay about residents' pickups.
- The collector's route page: Arrived → Emptied (photo, optional weight) or Not emptied (reason). Finishing a route with an
  unvisited bin needs a reason and fails its task. Removing a bin stop or cancelling the route gives the task back, to plan again.

## Access

| Role | Can |
|---|---|
| Admin roles (`smart-bins.manage`) | everything: alerts, preferences, tasks |
| Collectors (`smart-bins.update-level`) | only their own tasks (others answer 404): start, complete, fail |
| Residents | no alerts or tasks (403) |

## Pages

- `/admin/smart-bin-alerts`: summary cards, filters, alerts by severity then age, acknowledge (one or many), resolve with a note,
  preferences. Severity always shows an icon and a word.
- `/admin/bin-collection-tasks`: the mode, the tasks (urgent first), create, approve, plan (assign or add to a route), cancel.
- `/collector/bin-tasks`: the collector's tasks.
- Open alerts on the bin page and on the STEP 15 dashboard (a card and badges in "Needs attention"); the sidebar count.

## Commands

| Command | When | Does |
|---|---|---|
| `ecocycle:check-bin-alerts` | every 15 minutes | missed alerts, no recent update, old ones resolved, overflow reminders |
| `ecocycle:send-bin-alert-summary` | daily 08:00 Dhaka (`BIN_ALERT_SUMMARY_TIME`) | the summary email (none when empty) |

## Configuration (`config/ecocycle.php` → `bin_alerts`)

| Key | Default |
|---|---|
| `clear_margin` | 5 points |
| `burst_count` / `burst_minutes` | 5 / 10 |
| `overflow_reminder_hours` | [2, 6] |
| `summary_time` | 08:00 |
| `defaults` | in-app / email per type (see the table above) |
| `tasks.mode` (`BIN_TASK_MODE`) | approve |
| `tasks.full` / `tasks.overflow` | high, 24 h / urgent, 6 h |
| `tasks.service_minutes` | 8 |
| `tasks.kg_per_litre` | per waste category slug, `default` 0.25 |

## Sample data

The seeder (quietly, nothing is sent) adds BIN-0015 at 96 % and checks every bin: one alert of each type (almost full BIN-0001 /
BIN-0008, full BIN-0015, overflow BIN-0004, no recent update BIN-0010 / BIN-0011, damaged BIN-0002) and two automatic tasks
(urgent for BIN-0004, high for BIN-0015). The sample overflow is acknowledged, so it sends no reminders.

## Left for later

SMS and push messages; predictions (STEP 38); AI route optimisation (STEP 39).
