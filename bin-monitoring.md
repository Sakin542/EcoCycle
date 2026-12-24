# Bin monitoring (STEP 15)

Bin monitoring builds on [smart bin management](smart-bin-management.md) (STEP 14). There are **no sensors, devices or IoT**.
Everything comes from people (residents, collectors, staff) and from the bin's own past readings:

| Part | Who | What it does |
|---|---|---|
| "Bin is full" reports | Residents | Report a public bin as full, overflowing, damaged, blocked or lid broken, with a photo and a note |
| Report checks | Staff, or a collector at the bin | Confirm (with the real level) or mark as not confirmed |
| Quick update | Collectors | Bins near them, oldest update first; one tap saves the level and opens the next bin |
| Fill estimate | System | How full a bin probably is now, from past readings. **Never a reading** |
| "No recent update" flag | System | A bin whose last real reading is too old |
| Inspection schedule | Staff → collectors | Repeating inspections with a checklist |
| Monitoring dashboard | Staff | Cards, "Needs attention", a map and tables, refreshed while the tab is visible |

Everything is live: changes go out on the existing private channels (`smart-bins` for staff and collectors, `live.bin-reports`
and `live.public-bins`, and each resident's `users.{id}`). Pages then load the record again through the API, so every rule
below still applies. The `smart-bins` message carries the bin's estimate, freshness and waiting resident reports, so lists
update in place. Overdue inspections are pushed when the daily command marks them. The hourly estimate refresh pushes only
bins whose estimate changed (state, rate, full time or confidence); between refreshes every page counts the estimated level
up from the stored rate each minute, by the same rule as the server. A resident's open report form refreshes when they
report the bin from another tab or the bin changes.

---

## 1. Residents' "bin is full" reports

Page: **Report a Bin** (`/dashboard/bins`) and **My Bin Reports** (`/dashboard/bin-reports`). Permission: `smart-bins.report`
(residents).

- Residents see **public bins in use only**: active or full, never household bins, never inactive, in maintenance or archived.
  They get the code, name, type, waste category, location and a simple condition (normal, almost full, full, overflowing).
  They never get the fill level, readings, history, serial numbers, notes, costs or staff names.
- They choose a bin (list or map, nearest first when the phone shares its location), then the problem, a note and a photo.
  **A photo is required for full and overflowing.**
- **Photos:** the real file type is read from the bytes (JPG, PNG or WebP), the size is limited (`max_photo_kb`, 5 MB), and the
  image is decoded and re-encoded with GD. That removes EXIF data such as the GPS position and the phone model. Photos are stored
  on the **private** disk and opened only through short-lived signed links. (This now applies to every bin photo, STEP 14 ones
  included.)
- **Location is optional.** When shared and the resident is more than **200 m** from the bin, staff see a warning
  ("1 person reported from more than 200 m away"). The report is **never rejected** for this.
- A report **never sets the level** and never changes the status, condition or overflow events. Staff and collectors see it as
  **"Reported full, not confirmed"** until someone checks it.
- **Grouping:** residents reporting the same open problem on the same bin join one problem report (`reporter_count`, shown as
  "Reported by 3 people"). The same resident cannot report the same open problem twice (`409`).
- **Limit:** 10 reports per resident per day (Dhaka time), `BIN_RESIDENT_DAILY_REPORTS`. Over the limit: `429` with a clear message.
- Residents see their own reports and the result: *Waiting for a check*, *Confirmed*, *Resolved* (the bin was emptied) or
  *Not confirmed* (with the reason). They never see who else reported, and collectors never see residents' names.

### Checking a report

| Who | Where | Rule |
|---|---|---|
| Staff (`smart-bins.manage`) | Dashboard → Resident reports | Anywhere |
| Collector (`smart-bins.update-level`) | Bin Levels → Reports | Must send their location and be within **200 m** of the bin |

- **Confirm full / overflowing** asks for the **real level** and saves it as a **normal reading** through `SmartBinReadingService`
  (same history, status and overflow rules as any reading). Full needs at least 80 %, overflowing at least 95 %; lower than that,
  choose "Not confirmed" and keep the level instead. Confirming overflowing also opens a *reported* overflow event if the level
  did not open one. The report stays open (in progress) until the bin is **emptied**, which resolves it.
- **Confirm damaged / blocked / lid broken**: in progress; staff can turn it into a maintenance job (STEP 14).
- **Not confirmed** needs a reason (the resident sees it). An optional level is saved as a reading. The group closes, so a new
  report later starts a new group.

## 2. Collector updates

**Bin Levels** (`/collector/smart-bins`) keeps its STEP 14 tabs and adds two:

- **Quick update**: bins in use near the collector (3 km) or, without location, in their service area. **Never updated bins
  first, then the oldest update first.** One tap (0 / 25 / 50 / 75 / 100 % or an exact number) saves the level and moves to the
  next bin. Each bin shows its real level, the freshness badge and the estimate (dashed, "Estimated").
- **Retry without duplicates:** every update carries a unique `client_key`. If the request fails (no network, server error), the
  value stays on screen with **Retry**. Retry sends the **same key**; the server returns the reading already saved
  (`duplicate: true`) instead of saving it twice. The same key on another bin or by another person answers `409`.
- **Reports**: residents' reports waiting for a check, nearest first, with their photos and notes (no names).

## 3. Fill estimate

`BinFillEstimator` (`median-rate-v1`) implements `FillLevelEstimator`, bound in `AppServiceProvider`. The machine-learning steps
(34 to 38) can bind their own implementation without touching anything else.

### Formula

1. Take the bin's readings from the last **60 days**, oldest first.
2. Split them into **fill periods**. A new period starts at an **"emptied" reading**, or when the level **drops by 15 points or
   more** from the reading before (the bin was emptied but nobody recorded it). A smaller dip does not split a period.
3. For each period: **rate = rise ÷ hours**, from its first reading to its last (or to its first reading at 100 %, because a full
   bin cannot rise any more). Periods shorter than **1 hour** are ignored. A period that went down counts as 0.
4. It needs at least **3 periods and 6 readings**. Otherwise: **"Not enough data"**, and no number is shown.
5. **Rate = the median** of the period rates (one odd day does not move it).
6. **Estimate = last real level + rate × hours since that reading**, never below the last real level, never above 100.
7. **Reaches 80 % at** = last reading time + (80 − last level) ÷ rate hours; the same for **100 %**. Empty when already there or
   when the rate is 0 ("not filling at the current rate").

No estimate (**"No estimate"**) for inactive bins, bins in maintenance, archived bins, or when the last real reading is older than
**14 days**.

### Confidence

`spread = (upper quartile − lower quartile) ÷ median` of the period rates (0 = every period filled at the same speed).

| Confidence | Rule |
|---|---|
| High | at least 6 periods, spread ≤ 0.35, a real reading in the last 24 h |
| Medium | at least 4 periods, spread ≤ 0.75, a real reading in the last 72 h |
| Low | anything else |

### Worked example

| Reading | Level | Note |
|---|---|---|
| Mon 06:00 | 0 % | emptied → period A starts |
| Mon 14:00 | 30 % | |
| Mon 22:00 | 60 % | A: 60 points in 16 h = **3.75 %/h** |
| Tue 06:00 | 0 % | emptied → period B |
| Tue 12:00 | 25 % | |
| Tue 20:00 | 50 % | B: 50 in 14 h = **3.57 %/h** |
| Wed 06:00 | 10 % | a drop of 40 points → period C (nobody recorded the emptying) |
| Wed 18:00 | 58 % | C: 48 in 12 h = **4.00 %/h** |
| Thu 06:00 | 0 % | emptied → period D |
| Thu 06:30 | 4 % | D is only 0.5 h long: ignored |

3 periods and 10 readings, so there is an estimate. Rates sorted: 3.57, 3.75, 4.00 → **median 3.75 %/h**.

At Thu 12:30 (6 h after the last real reading, 4 %): **4 + 3.75 × 6 = 26.5 → about 27 %**, shown as *"Estimated ~27%"*.
Reaches 80 % after (80 − 4) ÷ 3.75 = 20.3 h → **Fri about 02:46**; 100 % after 96 ÷ 3.75 = 25.6 h → **Fri about 08:06**.
Confidence: **low** (only 3 periods).

### Rules that never bend

- An estimate is **never saved as a reading**. It never changes the level, status, condition or overflow events.
- It is stored apart, in `smart_bin_fill_estimates` (one row per bin), refreshed **inside the transaction of every new reading** and
  **every hour** by `ecocycle:estimate-bin-fill`. Between refreshes the shown level is worked out again from the stored rate.
- Every page shows it in a **different style** (dashed outline) with the word **"Estimated"**.
- **Accuracy:** when a real manual reading arrives, what the stored estimate said for that moment is saved next to the real level
  in `smart_bin_estimate_checks` (`error = actual − estimated`). A clear drop (an unrecorded emptying) is skipped. The dashboard's
  *Estimates vs. real readings* tab shows the average miss, the share within 10 points, the bias and each comparison.
- All numbers are in `config/ecocycle.php` → `bin_monitoring.estimate`.

## 4. "No recent update" flag

Worked out from `last_reading_at` only; there is **no second status column**.

| State | Rule |
|---|---|
| Up to date | the last real reading is within the bin's limit |
| No recent update | the last real reading is older than the limit |
| Never updated | no reading, and the bin was installed (or added, whichever is later) more than one limit ago |

- The limit is **48 hours** (`BIN_STALE_AFTER_HOURS`), or the bin's own `update_limit_hours` (1 to 720, on the bin form).
- A **new bin** gets one full limit after installation before it can be flagged.
- Bins **in maintenance, inactive or archived** are not tracked (no state).
- **Resident reports and estimates do not clear it.** Only a real reading does.
- The same rule exists in PHP (`SmartBin::freshness()`) and in SQL (`SmartBin::scopeFreshness()`); a test checks they agree.

## 5. Inspection schedule

| Table | Holds |
|---|---|
| `smart_bin_inspection_schedules` | bin (one schedule per bin), every N days, `next_due_on`, optional collector, active |
| `smart_bin_inspections` | bin, schedule, `due_on`, status (due, completed, skipped), who, when, level, checklist (body, lid, lock, cleanliness, access, label: ok or problem), result (good, needs cleaning, needs repair), notes, photo |

- Staff set a schedule for **chosen bins**, or for **every bin in an area and / or of a type** (up to 500 at once).
- **Daily** at 00:30 Dhaka, `ecocycle:create-bin-inspections` creates the due inspections. It is safe to run twice:
  `UNIQUE (schedule_id, due_on)` and `UNIQUE open_schedule_id` (one due inspection per schedule at a time). While the last one is
  still due, no new one is made: it is marked **overdue** instead. Only bins in use get inspections.
- **Completing** saves a **normal reading** and sets the next date **from the completion day** (+ every N days). Skipping needs a
  reason and also counts from that day.
- **Needs repair** opens a *damaged* problem report (the failed checklist items are in its text). **Needs cleaning** suggests a
  cleaning job; staff schedule it with one click (a STEP 14 maintenance job).
- Collectors see the due and overdue inspections assigned to them, and those without a collector (**Bin Inspections**,
  `/collector/bin-inspections`).

## 6. Monitoring dashboard

**Bin Monitoring** (`/admin/bin-monitoring`, `smart-bins.manage`):

- **Cards:** total bins, overflowing, full, almost full, no recent update, never updated, resident reports waiting, inspections
  due and overdue, expected full within 24 h.
- **Needs attention**, most urgent first, each bin once with every reason written out:
  1. overflowing, 2. confirmed full (a real level ≥ 95 %), 3. reported full (residents, not confirmed), 4. damaged / blocked / lid
  broken, 5. no recent update or never updated, 6. expected full within 24 hours (estimated). Only bins in use.
- **Map** with the same filters. Pins use **shapes and text as well as colour**: the condition icon, a **square** when a report or
  problem waits, a **dashed ring** when there is no recent update; the tooltip says it in words.
- **Tables:** resident reports (review, with each reporter's photo, note and distance), inspections (with the schedule form, skip
  and "schedule cleaning"), and estimates against the next real reading.
- **Filters** by area, type and waste category; **refreshes every 60 seconds only while the tab is visible**, and at once on live
  changes; shows **"Last refreshed"**.
- **Queries:** the matching bins are loaded once with their open overflow, open problems, estimate, due inspections and category:
  a fixed number of queries (6) whatever the number of bins. A test checks that 10 and 40 bins use the same number.

## 7. Access

| Permission | Role | Can |
|---|---|---|
| `smart-bins.report` (new) | Resident | public bins (public fields only), report them, see their own reports |
| `smart-bins.update-level` | Collection agent | Quick update, check reports at the bin, their inspections |
| `smart-bins.manage` | Admin | dashboard, report review, estimates, schedules, inspections |

Anything outside a role's part answers `403`; a bin or report a person may not see answers `404`.

## 8. Configuration

`config/ecocycle.php` → `bin_monitoring`:

| Key | Default | Meaning |
|---|---|---|
| `stale_after_hours` (`BIN_STALE_AFTER_HOURS`) | 48 | "No recent update" limit |
| `resident_daily_report_limit` (`BIN_RESIDENT_DAILY_REPORTS`) | 10 | reports per resident per day |
| `resident_far_warning_meters` | 200 | warn staff above this distance |
| `resident_nearby_radius_km` | 2 | "bins near you" |
| `collector_confirm_radius_meters` | 200 | a collector must be this close to check a report |
| `quick_update_radius_km` / `quick_update_limit` | 3 / 50 | Quick update list |
| `expected_full_within_hours` | 24 | "expected full" on the dashboard |
| `refresh_seconds` | 60 | dashboard refresh while visible |
| `estimate.*` | see §3 | history 60 days, 3 periods, 6 readings, 1 h, drop 15, 14 days, confidence rules |
| `inspection.*` | 14 / 365 / 500 | default and largest interval, bulk limit |

## 9. Scheduled commands

Both run in the `scheduler` container (`php artisan schedule:work`, added in STEP 12):

| Command | When | Does |
|---|---|---|
| `ecocycle:estimate-bin-fill` | hourly | recalculates every bin's estimate (a fixed number of queries per 200 bins) |
| `ecocycle:create-bin-inspections` | daily 00:30 Dhaka | creates due inspections, marks overdue ones (`--date=Y-m-d` to try a day) |

## 10. Sample data

`DevelopmentDataSeeder` adds, once (`firstOrCreate`; readings and reports only when a bin has none):

| Bin | Shows |
|---|---|
| BIN-0009 | a steady filler: an estimate with high confidence, expected full within a day |
| BIN-0010 | no recent update (last reading 4 days ago) |
| BIN-0011 | never updated (added 5 days ago) |
| BIN-0012 | reported full by two residents, not confirmed |
| BIN-0013 | reported damaged by a resident |
| BIN-0014 | a household bin (never on the residents' map) |
| BIN-0001 / 0005 / 0003 | inspection due today / overdue / done yesterday with "needs cleaning" |

## Left for later

Notifications and automatic collection from bin levels (STEP 16), QR scan at the bin (STEP 22), machine-learning estimates
(STEPS 34 to 38: bind a new `FillLevelEstimator`).
