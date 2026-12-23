# Vehicle management (STEP 12)

Staff register the fleet, keep its papers up to date, plan maintenance, hand vehicles to
collectors, and see what each kilometre costs. Collectors log their trips and fuel from
their phone. Every change appears live on every open vehicle page (Reverb WebSockets).

People enter all data: there are no GPS devices, sensors or IoT. `vehicles.current_latitude`
and `current_longitude` are not used: live location is shared per route from the collector's phone
(see [Collection routes](collection-route-management.md), STEP 13).

## Who can do what

| Permission | Granted to | Allows |
| --- | --- | --- |
| `vehicles.view` | Admin, Super Admin | Vehicle list and pages, documents, maintenance, logs |
| `vehicles.manage` | Admin, Super Admin | Register, edit, assign, release, archive, retire, documents, maintenance, logs, void |
| `vehicles.reports` | Admin, Super Admin | Cost per km report and CSV |
| `vehicles.log-usage` | Collection Agent | `/collector/vehicle`: own current vehicle, own trips and fuel |

Residents and recycling-centre managers have no vehicle access. A collector sees only the
vehicle assigned to them now, their own logs and whether its papers are valid. They never
see other vehicles or their costs; other people's entries return 404. Files (photos,
documents, receipts) are on the private disk and open through links that expire after 10 minutes.

## Setup

```bash
cd backend
php artisan migrate                       # 2027_01_02_000001_add_vehicle_management
php artisan db:seed --class=RolePermissionSeeder
php artisan db:seed --class=DevelopmentDataSeeder   # optional sample data (local only)
```

The backend container runs migrations and seeders on every start, so after `docker compose up`
this happens by itself.

**Workers (new in `docker-compose.yml`).** Reminders and emails need two services that were
missing:

- `scheduler` runs `php artisan schedule:work`, so the daily commands run on time.
- `queue-default` sends queued emails. The `queue` service only handles photo analysis.

Before starting `queue-default` for the first time, check the default queue: every waiting
job is sent at once. `php artisan queue:clear --queue=default` drops old test emails. Then:

```bash
docker compose up -d scheduler queue-default
```

## Database

| Table | What it holds |
| --- | --- |
| `vehicles` (extended) | brand, model, year, colour, `energy_type`, chassis number (unique), `capacity` (kg, unchanged), `volume_capacity_m3`, `odometer_km` (highest valid reading), purchase date, private photo, notes, `retired_at` / `retired_reason` |
| `vehicle_documents` | registration, insurance, fitness, tax token: number, issuer, `starts_on`, `expires_on` (empty = never expires), cost, private file. A renewal is a new row and the old one points to it with `renewed_by_id`. |
| `vehicle_maintenance_records` | service, repair, tyre, inspection, cleaning, other; status scheduled → in progress → completed or cancelled; cost, workshop, next due date and km |
| `vehicle_fuel_logs` | when, quantity and unit (litre, m³, kWh), price, `total_cost` (set by the server), odometer, full tank, station, private receipt; voided, never deleted |
| `vehicle_usage_logs` | trips: collector, start and end time and odometer, purpose; voided, never deleted |
| `vehicle_document_reminders` | one row per reminder sent, unique on (document, recipient, stage) |

Money and distance are `DECIMAL`; the currency is BDT. `down()` removes everything again.

## Rules

### Registration and capacity

- An empty code becomes the next `VEH-0001`-style code. Codes, plates and chassis numbers
  are unique across archived vehicles too. They are compared after trimming spaces and
  ignoring upper and lower case, and stored in upper case.
- Capacity must be more than 0 kg. Lowering it never blocks, but the response warns about
  future pickup slots that would be over the new limit.
- Archive (soft delete) and retire are blocked while the vehicle has active pickups or
  cleanup jobs; the error lists them. Archived vehicles can be restored.

### Assignment

Staff hand a vehicle over with `POST /admin/vehicles/{id}/assign`. This reuses
`CollectionAgentService::assignVehicle()`, and `release` ends the current assignment. Every
change is kept in `collector_vehicle_assignments` with dates and notes.

- **No double hand-outs:** the vehicle and collector rows are locked in the transaction, so
  two staff members cannot hand out the same vehicle at once.
- **One to one:** a vehicle has one current collector, and a collector has one current
  vehicle.
- **Who can receive one:** only a verified, active collector.
- **Which vehicles:** a vehicle in maintenance, retired or archived cannot be handed out,
  and neither can one with expired papers (see below).
- **Confirm a replacement:** if the vehicle already has a collector, or the collector
  already drives another vehicle, the API answers `409` with `requires_confirmation: true`
  and who has what. Send the request again with `confirm: true` to replace.
- **Status follows the driver:** a vehicle with a driver is `in_service`, and a released one
  goes back to `available`.

### Maintenance

- **Starting:** starting a job puts the vehicle in `maintenance`.
- **Confirm upcoming work:** if pickups or cleanups still use the vehicle, the API answers
  `409` with the list, and staff confirm. Those jobs keep the vehicle until someone
  reassigns them; nothing changes silently.
- **One at a time:** only one job per vehicle can be in progress.
- **Completing:** needs a cost (0 is allowed). The vehicle goes back to `in_service` if it
  has a collector, otherwise to `available`.
- **Next service:** taken from the latest completed job's next due date and next due km.
  The vehicle shows as due soon (within 14 days or 500 km) or overdue, whichever limit
  comes first.

### Fuel and trips

- **Odometer order:** a reading may not be lower than any earlier reading or higher than
  any later one. An entry saved late is checked against its neighbours in time, not only
  against the newest reading. Readings at exactly the same moment are not compared with
  each other.
- **The vehicle's odometer:** `vehicles.odometer_km` is the highest valid reading,
  recalculated when an entry is voided.
- **Manual vehicles:** rickshaw vans have no fuel logs, and the odometer is optional for
  them.
- **Cost:** `total_cost = quantity × unit_price`, calculated on the server.
- **Efficiency:** km per unit is worked out only between two full-tank entries: the
  distance since the previous full tank ÷ the fuel bought after it.
- **Collectors:** they log only for the vehicle assigned to them at that time. They can
  correct their own entry for 24 hours; after that, staff void it with a reason. Logs are
  never deleted.
- **One trip at a time:** a vehicle can have only one trip in progress.

### Availability: one answer everywhere

`VehicleAvailabilityService::check(vehicle, date, slot)` decides whether a vehicle can be
used, and why not. Pickup assignment, cleanup assignment, the vehicle list ("free on")
filter and `GET /admin/vehicles/{id}/availability` all use it, so every screen gives the
same answer. The pickup service keeps its own vehicle type and load checks.

| Blocks (with the reason) | Warning only |
| --- | --- |
| Archived, retired, in maintenance | A missing registration or insurance |
| Expired registration or insurance (if `block_expired_documents`) | Papers expiring within 30 days |
| Another collector's pickup in the same slot | Maintenance planned that day |
| Another cleanup job within 3 hours | Other work that day (when no slot is given) |

The assignment forms show unavailable vehicles disabled, with the reason. A vehicle in
maintenance is never offered as available.

### Expired papers

- **Blocks new jobs:** an expired registration or insurance blocks new assignments of that
  vehicle to pickups, cleanups and collectors. Switch this off with
  `VEHICLE_BLOCK_EXPIRED_DOCUMENTS=false`.
- **Existing jobs stay:** jobs the vehicle already has are kept, and the vehicle page shows a
  clear warning.
- **Missing papers:** a missing document is a warning only, so vehicles without papers on
  file keep working.
- **No expiry date:** a document without an expiry date never expires.

## Expiry reminders

`ecocycle:send-vehicle-document-reminders` runs daily at 09:00 Asia/Dhaka (scheduler).

| Stage | When |
| --- | --- |
| `before_30`, `before_14`, `before_7`, `before_1` | that many days before expiry (`ecocycle.vehicles.reminder_days_before`) |
| `due` | on the expiry day (and the rest of that week) |
| `overdue_1`, `overdue_2`, … | every 7 days while expired |

- **Who gets them:** active users with `vehicles.manage`, in-app always and by email from 7
  days before expiry. The assigned collector gets an in-app message from 7 days before.
- **Never twice:** each (document, recipient, stage) is stored before sending, so running
  the command twice sends nothing more.
- **Missed days:** if the command did not run for some days, only the current stage is sent,
  not every missed one.
- **Skipped:** archived and retired vehicles, archived or renewed documents, and documents
  with no expiry date.

## Cost per km

```text
distance       = last valid odometer reading in the period
                 − reading at the start (latest before the period, else the first inside it)
running cost   = fuel + completed maintenance in the period
document cost  = each document's cost ÷ its valid days × its valid days inside the period
running / km   = running cost ÷ distance
total / km     = (running cost + document cost) ÷ distance
fleet / km     = Σ costs ÷ Σ distance, over vehicles with a distance (not an average)
```

Readings come from fuel logs and trips together, so no distance counts twice. With no
distance, or a distance of 0, the report says "Not enough data" and why, never 0 or
infinity. Voided logs, cancelled or unfinished maintenance and archived documents are left
out. Dates follow Asia/Dhaka. Each row also shows km per unit (between full tanks) and the
change from the previous period of the same length.

### Example

January, one truck:

- **Distance:** odometer 1,000 km on 31 Dec (before the period) and 1,500 km on 20 Jan, so
  **500 km**.
- **Fuel:** ৳2,000 on 10 Jan and ৳3,000 on 20 Jan. A voided ৳9,999 entry is ignored.
- **Maintenance:** a service completed on 15 Jan for ৳1,500.
- **Running cost:** ৳6,500, which is **৳13.00 per km**.
- **Insurance:** ৳3,650, valid 1 Jul to 30 Jun (365 days, so ৳10 a day). January has 31
  days, so **৳310**.
- **Total cost:** ৳6,810, which is **৳13.62 per km**.

A second truck in the same month has ৳500 of fuel but only one odometer reading, so it shows
"Not enough data". The fleet total cost is ৳7,310, but the fleet cost per km stays ৳13.62,
because the second truck has no distance.

The CSV export (`/admin/vehicles/cost-report/csv`) uses the same filters. Text cells that
start with `=`, `+`, `-`, `@`, tab or carriage return get a leading `'`, so spreadsheets do
not run them as formulas.

## Live updates

Each change to a vehicle, its papers, maintenance, logs or assignment broadcasts one
`vehicle.changed` event per vehicle after the database commit.

- **Staff** listen on the private `vehicles` channel, which needs `vehicles.view`.
- **The collector** listens on their own `users.{id}` channel; a released collector hears
  about it too.
- **Payload:** only `{ vehicle_id, parts }`. Pages reload what they are allowed to see, so no
  costs reach collectors.
- **Pages:** the vehicle list, the vehicle page, the cost report and `/collector/vehicle`
  update without a reload.

## API

See [API.md](API.md#vehicle-management-step-12) for every endpoint. Fixed paths such as
`/summary` and `/cost-report` come before `/{vehicle}`. Uploads use the real file type
(PDF, JPG, PNG, WebP, up to 5 MB) and the `vehicle-uploads` limit (20 a minute). CSV
exports and download links use the `vehicle-exports` limit (10 a minute).

## Frontend

| Page | Who |
| --- | --- |
| `/admin/vehicles` | Summary cards (total, available, in service, maintenance, expiring soon, expired), filters, table, register form |
| `/admin/vehicles/:id` | Tabs: Overview, Assignment, Documents, Maintenance, Fuel & trips, Costs |
| `/admin/vehicles/cost-report` | Filters, fleet summary, chart by month, table, CSV |
| `/collector/vehicle` | Phone page: my vehicle, start or end a trip, add fuel, paper warnings, my entries |

Paper badges show text and an icon (✓ Valid, ! Expiring soon, ✕ Expired, ? Missing), not
only colour. Retire, archive, release and void ask for confirmation.

## Configuration (`config/ecocycle.php`, `vehicles`)

| Key | Env | Default |
| --- | --- | --- |
| `block_expired_documents` | `VEHICLE_BLOCK_EXPIRED_DOCUMENTS` | true |
| `expiring_soon_days` | `VEHICLE_EXPIRING_SOON_DAYS` | 30 |
| `required_documents` | | registration, insurance |
| `reminder_days_before` | | 30, 14, 7, 1 |
| `overdue_repeat_days` | | 7 |
| `email_from_days` / `collector_from_days` | | 7 / 7 |
| `cleanup_block_hours` | | 3 |
| `log_correction_hours` | | 24 |

## Testing

```bash
cd backend && php artisan test --filter=Vehicle
```

The tests are in `tests/Feature/Api/Admin/`:

- `VehicleManagementTest`: access per role, codes and plates, capacity warnings, archive and
  retire, assignment, concurrent hand-overs, maintenance.
- `VehicleLogsAndAvailabilityTest`: odometer order, late and voided entries, manual
  vehicles, collector logs and the 24-hour window, papers and the switch, availability in
  pickups and cleanups.
- `VehicleRemindersAndCostsTest`: every reminder stage, running twice, missed days, renewed
  and retired vehicles, the cost report with known numbers, CSV, seeding twice.
- `VehicleRealtimeTest`: live updates and channel access.
