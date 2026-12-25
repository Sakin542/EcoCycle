# EcoCycle database architecture

MySQL 8.0 (InnoDB, `utf8mb4_unicode_ci`), managed with Laravel 12 migrations.
32 application tables, 47 foreign keys. Relationships and the ER diagram:
[database-relationships.md](database-relationships.md). Running it: [database-setup.md](database-setup.md).

## Conventions

| Topic | Rule |
| --- | --- |
| Primary keys | `id` BIGINT UNSIGNED AUTO_INCREMENT on every table (Laravel `id()`): narrow, monotonic, InnoDB-friendly. |
| Foreign keys | `foreignId()->constrained()` with an explicit `onDelete` rule (see below). Every FK column is indexed. |
| Money | `DECIMAL(12,2)` for balances, `DECIMAL(10,2)` for prices, in BDT. Calculated with `bcmath`, never floats. |
| Weights | `DECIMAL(10,2)` kilograms. Capacities: kg (vehicles, centres per day), litres (smart bins). |
| Coordinates | `DECIMAL(10,7)` latitude/longitude (~1 cm precision), indexed together where searched. |
| Statuses | `VARCHAR(20)` + a PHP backed enum in `app/Enums` cast on the model. No MySQL `ENUM`: new states need no `ALTER TABLE`, and the enum still rejects invalid values in code. |
| Business times | `DATETIME` (`reported_at`, `transaction_date`, `recorded_at`, ...): no 2038 limit, no timezone conversion. Laravel's `created_at`/`updated_at` stay `TIMESTAMP`. All times are UTC. |
| Flexible data | `JSON` only where the shape varies: `user_notifications.data`, `audit_logs.old_values/new_values`. |
| Soft deletes | On records people may need to restore and that history points at: users, addresses, waste categories and items, waste reports, collection requests, collectors, vehicles, smart bins, recycling centres, complaints, organisations, cleanup events. |
| No soft deletes | Ledgers and history (rewards, waste bank transactions, waste/recycling transactions, tracking, bin fill-level readings, audit logs): they are never deleted, only corrected by new rows. |
| Identifiers | Unique: user email/phone, `request_code`, `employee_code`, `vehicle_code`, vehicle/centre/organisation `registration_number`, `bin_code`, category slug/name. |
| Index names | Explicit where Laravel's generated name would exceed MySQL's 64-character limit (`recycling_tx_*`). |
| Composite indexes | Equality column first, then the range/sort column, e.g. `(user_id, status)`, `(status, requested_date)`, `(smart_bin_id, recorded_at)`. |

## Delete rules

Nothing financial, reward-related or audited is cascade-deleted.

| Rule | Used for | Why |
| --- | --- | --- |
| `cascade` | addresses, notifications, organisation/event memberships → user; tracking → collection; bin readings → bin | Pure child data with no meaning on its own. |
| `restrict` | collection requests, collections, complaints, waste reports, rewards, waste bank + ledger, waste/recycling transactions, collectors | History. Deleting the parent fails instead of erasing records. Parents are soft-deleted instead. |
| `set null` | `audit_logs.user_id`, optional links (address of a centre/organisation/bin/report, organiser of an event, reward → collection, waste item on a transaction) | The record stays; only the optional link is cleared. |

Because users are soft-deleted, these rules only matter for a deliberate hard delete. They are the last line of defence, tested in `tests/Feature/Database/AddressOwnershipTest.php` and `ConstraintsTest.php`.

## Design decisions

1. **Roles stay many-to-many** (`role_user`, from STEP 03/04). The STEP 05 brief listed a `users.role_id` column; adding it would duplicate `role_user` and break the RBAC (role levels, multiple roles, permissions). `Role::users()` provides "role has many users". `User::primaryRole()` gives the single display role.
2. **Waste categories keep their STEP 03 columns.** The brief's `recyclable` and `status` already exist as `is_recyclable` and `is_active`, which the live API uses. STEP 05 added `icon` and `is_biodegradable`. Renamed categories (Paper & Cardboard → Paper, E-Waste → Electronic) were updated in place, keeping their ids.
3. **Addresses follow Bangladesh's hierarchy**: division › district › upazila › area › street. The table was empty when reshaped, so nothing was migrated.
4. **In-app notifications live in `user_notifications`** (model `App\Models\Notification`, relation `User::appNotifications()`). Laravel reserves the `notifications` table and `User::notifications()` for its database notification channel.
5. **Balances are caches of ledgers.**
   - *Waste bank* (money): `waste_banks` holds `current_balance`, `total_deposited`, `total_redeemed`; every change is an immutable `waste_bank_transactions` row with `balance_after`. Only `WasteBankService` writes them, inside a transaction with the account row locked (`SELECT … FOR UPDATE`), so `current_balance` always equals the ledger sum. STEP 19 adds `held_balance` (open payouts; available = balance − held), reversals (once), deposits, corrections, adjustments, redemptions and statements: see [waste-bank.md](waste-bank.md).
   - *Reward points*: `rewards` is the ledger (`transaction_type` credit/debit, positive `points`); the balance is computed from approved rows (`User::rewardPointsBalance()`). Spending creates a `reward_redemptions` row and its debit together (`RewardService::redeem`, user row locked against double spending).
   - Ledger rows cannot be updated or deleted: the models throw on `updating`/`deleting`. Corrections are new rows (`reversal`, `adjustment`).
6. **A request can have several collections** (a failed run is retried), so `collections.collection_request_id` is not unique.
7. **Collector ↔ vehicle is a history**, not a column: `collector_vehicle_assignments` with `released_at` NULL for the current assignment. `CollectionAgentService::assignVehicle` closes the previous assignment of both the collector and the vehicle.
8. **Smart bins hold the latest reading**; every report is kept in `smart_bin_readings` (`SmartBin::recordReading`).
9. **Audit logging is automatic** for collection requests, collections, recycling centres and transactions, complaints and organisations (`RecordsAudit` trait): created/updated (old + new values of changed columns only)/deleted/restored, with the acting user, IP and user agent. Hidden attributes (passwords, tokens) are never logged. `audit_logs` is append-only.
10. **Mass assignment is locked down.** Ownership (`user_id`), statuses set by staff, codes, balances and points are not `$fillable`; they are set explicitly by services. In non-production, strict mode turns any attempt into an exception.
11. **Recycling centres have an optional `manager_id`**, linking the Recycling Center Manager account to the centre they run (not in the brief; needed for that role's permissions).
12. **Routes group existing pickups (STEP 13).** `collection_route_stops` point at `collection_requests` and, once assigned, their `collections` run; a route never creates runs itself. `active_request_id` (UNIQUE, NULL once the route ends) keeps a pickup on one active route at most. `route_live_positions` keeps only the latest position per route (no history, not audited). See [collection-route-management.md](collection-route-management.md).
13. **Smart bins are filled in by people (STEP 14).** Every reading is kept (append-only) with who, when and its source; a late reading stays in history only; the bin row is locked while a reading is written. "Only one" rules use UNIQUE keys that are NULL when closed: `open_bin_id` (one open overflow per bin), `active_bin_id` (one maintenance job in progress), `open_key` (one open report per bin and problem). A bin has its own location; `address_id` is not used. See [smart-bin-management.md](smart-bin-management.md).
14. **Estimates are not readings (STEP 15).** Residents' reports join the STEP 14 problem reports (one group per open problem, one row per resident in `smart_bin_problem_reporters`, UNIQUE per resident) and never set a level. Fill estimates live in `smart_bin_fill_estimates` (one row per bin, never in `smart_bin_readings`) and are compared with the next real reading in `smart_bin_estimate_checks`. "No recent update" is worked out from `last_reading_at`, not stored. A reading's `client_key` (UNIQUE) makes retries safe. Inspections: one schedule per bin, `UNIQUE (schedule_id, due_on)` and UNIQUE `open_schedule_id` (one due at a time). See [bin-monitoring.md](bin-monitoring.md).
15. **Bin alerts and emptying jobs are their own tables (STEP 16).** `smart_bin_alerts` keeps one unresolved alert per bin and type (UNIQUE `open_key`) and one level alert per bin (UNIQUE `level_key`); every message is a `smart_bin_alert_deliveries` row with UNIQUE (user, dedupe key, channel), so it is sent once. Emptying jobs are `smart_bin_collection_tasks`, not `collection_requests` (those belong to residents, need an address and a slot booking); UNIQUE `active_bin_id` keeps one active task per bin. Route stops can be `bin` stops (`smart_bin_id`, `bin_task_id`, UNIQUE `active_bin_task_id`). See [smart-bin-alerts.md](smart-bin-alerts.md).

## Status values

| Column | Enum (`app/Enums`) | Values |
| --- | --- | --- |
| `addresses.address_type` | AddressType | home, work, business, other |
| `waste_reports.status` | WasteReportStatus | pending, under_review, resolved, rejected |
| `collection_requests.status` | CollectionRequestStatus | pending, scheduled, assigned, in_progress, completed, cancelled |
| `collection_requests.preferred_time` | TimeSlot | morning, afternoon, evening |
| `collectors.availability_status` | CollectorAvailability | available, on_duty, off_duty, on_leave |
| `collectors.verification_status` | VerificationStatus | pending, verified, rejected |
| `vehicles.vehicle_type` | VehicleType | van, truck, pickup, rickshaw_van, electric_cart |
| `vehicles.current_status` | VehicleStatus | available, in_service, maintenance, retired |
| `vehicles.energy_type` | VehicleEnergyType | diesel, petrol, cng, lpg, electric, manual |
| `vehicle_documents.type` | VehicleDocumentType | registration, insurance, fitness, tax_token |
| `vehicle_maintenance_records.type` / `status` | MaintenanceType / MaintenanceStatus | service, repair, tyre, inspection, cleaning, other / scheduled, in_progress, completed, cancelled |
| `vehicle_fuel_logs.unit` | FuelUnit | litre, m3, kwh |
| `vehicle_usage_logs.purpose` | UsagePurpose | collection, cleanup, maintenance, other |
| `collections.collection_status` | CollectionStatus | scheduled, en_route, collected, delivered, failed, cancelled |
| `collection_routes.status` | RouteStatus | draft, assigned, in_progress, completed, cancelled |
| `collection_route_stops.status` / `stop_type` | RouteStopStatus / RouteStopType | pending, arrived, done, skipped / pickup (bin in STEP 16) |
| `waste_tracking.status` | TrackingStatus | assigned, en_route, arrived, collected, in_transit, delivered, processed |
| `smart_bins.status` / `bin_type` | SmartBinStatus / BinType | active, full, maintenance, inactive / street, household, community, commercial, underground, recycling_station |
| `smart_bin_readings.source` | BinReadingSource | manual, emptied |
| `smart_bin_overflow_events.cause` | OverflowCause | level, reported |
| `smart_bin_problem_reports.type` / `status` | BinProblemType / BinProblemStatus | damaged, blocked, lid_broken, overflowing, other, full (STEP 15) / open, in_progress, resolved, rejected |
| `smart_bin_problem_reports.source` / `review_result` | BinProblemSource / BinReportReview | staff, resident / confirmed, rejected (NULL = not checked yet) |
| `smart_bin_fill_estimates.state` / `confidence` | FillEstimateState / EstimateConfidence | estimated, not_enough_data, not_applicable / low, medium, high |
| `smart_bin_alerts.type` / `severity` / `status` | BinAlertType / AlertSeverity / BinAlertStatus | almost_full, full, overflow, no_recent_update, damaged / info, warning, critical / open, acknowledged, resolved |
| `smart_bin_collection_tasks.status` / `priority` | BinTaskStatus / BinTaskPriority | pending, approved, planned, in_progress, completed, failed, cancelled / normal, high, urgent |
| `collection_route_stops.stop_type` | RouteStopType | pickup, bin (STEP 16) |
| `smart_bin_inspections.status` / `result` | InspectionStatus / InspectionResult | due, completed, skipped (overdue = due after its date) / good, needs_cleaning, needs_repair |
| `smart_bin_maintenance_records.type` / `status` | BinMaintenanceType / MaintenanceStatus | cleaning, repair, relocation, replacement, inspection, other / scheduled, in_progress, completed, cancelled |
| `recycling_transactions.processing_status` | ProcessingStatus | received, sorting, processing, completed, rejected (next steps only; completed and rejected are final) |
| `recycling_transactions.source` | RecyclingSource | collection, direct, other (STEP 17) |
| `recycling_centers.operating_status` / `verification_status` | CenterOperatingStatus / CenterVerificationStatus | open, temporarily_closed, full, permanently_closed / pending, verified, rejected |
| `recycling_center_materials.approval_status` | MaterialApproval | approved, pending, rejected |
| `recycling_center_reviews.status` / review report `status` | ReviewStatus / ReviewReportStatus | published, hidden / open, dismissed, actioned |
| centres, organisations, waste banks `status` | RecordStatus | active, inactive, suspended |
| `waste_bank_transactions.transaction_type` | BankTransactionType | deposit, withdrawal, adjustment, reversal |
| `direction`, `rewards.transaction_type` | LedgerDirection | credit, debit |
| `rewards.reward_type` | RewardType | collection, recycling, waste_report, cleanup_event, referral, redemption, adjustment, reversal (STEP 19: points taken back; lowers "earned") |
| `material_prices.status` | MaterialPriceStatus | active, suggested, rejected, cancelled |
| `waste_bank_deposits.status` | DepositStatus | pending_price, pending_review, credited, rejected, reversed |
| `waste_bank_corrections.status` | CorrectionStatus | applied, waiting, dismissed |
| `waste_bank_redemptions.status` / `method` | WasteBankRedemptionStatus / RedemptionMethod | pending, approved, paid, rejected, cancelled, expired / cash_at_center, mobile_wallet, bank_transfer |
| `rewards.status` | RewardStatus | pending, approved, cancelled |
| `reward_redemptions.status` | RedemptionStatus | pending, approved, fulfilled, rejected, cancelled |
| `waste_transactions.transaction_type` | WasteTransactionType | collection, drop_off, sale, adjustment |
| `user_notifications.type` | NotificationType | info, pickup, reward, complaint, system, alert |
| `complaints.priority` / `status` | ComplaintPriority / ComplaintStatus | low, medium, high, urgent / open, in_progress, resolved, closed, rejected |
| `cleanup_events.status` | CleanupEventStatus | draft, published, ongoing, completed, cancelled |
| `cleanup_event_participants.status` | ParticipantStatus | registered, attended, cancelled, no_show |
| `organizations.organization_type` | OrganizationType | ngo, business, government, school, community, recycler |
| `organization_users.role` | OrganizationMemberRole | owner, admin, member |
| units (`waste_items`, `waste_transactions`, categories) | WasteUnit | kg, item, liter |

## Supporting tables

The brief asked which supporting tables are needed. All seven are, for a correct relational design:

| Table | Why it exists |
| --- | --- |
| `cleanup_event_participants` | Many-to-many users ↔ events, with registration status. Unique per (event, user). |
| `organization_users` | Many-to-many users ↔ organisations, with the member's role. Unique per (organisation, user). |
| `collector_vehicle_assignments` | Who drove which vehicle, when. A single `vehicle_id` on collectors would lose history. |
| `waste_bank_transactions` | The money ledger behind `waste_banks` balances. |
| `reward_redemptions` | What points were spent on and its fulfilment state; linked 1:1 to its debit in `rewards`. |
| `smart_bin_readings` | Fill-level history entered by people (who, when, source), for trends and predictions. |
| `waste_tracking` | Collection journey checkpoints (also model 17 in the brief). |

## Table reference

Generated from the live schema; after a migration, run `python docs/tools/gen_schema_doc.py docs/tables.tmp.md` from `backend/` and replace this section.

### Users and access

#### `users`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `name` | varchar(255) | no | | |
| `email` | varchar(255) | no | | |
| `phone` | varchar(30) | yes | | |
| `email_verified_at` | timestamp | yes | | |
| `password` | varchar(255) | no | | |
| `status` | varchar(20) | no | `active` | |
| `last_login_at` | timestamp | yes | | |
| `remember_token` | varchar(100) | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (status), unique (email), unique (phone)

#### `roles`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `name` | varchar(100) | no | | |
| `slug` | varchar(100) | no | | |
| `description` | varchar(255) | yes | | |
| `level` | smallint unsigned | no | `0` | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (level), unique (slug)

#### `permissions`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `name` | varchar(150) | no | | |
| `slug` | varchar(150) | no | | |
| `group` | varchar(50) | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (group), unique (slug)

#### `role_user`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `role_id` | bigint unsigned | no | | PK; FK → `roles` (on delete cascade) |
| `user_id` | bigint unsigned | no | | PK; FK → `users` (on delete cascade) |
| `assigned_at` | timestamp | no | `CURRENT_TIMESTAMP` | |

Indexes: (user_id)

#### `permission_role`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `permission_id` | bigint unsigned | no | | PK; FK → `permissions` (on delete cascade) |
| `role_id` | bigint unsigned | no | | PK; FK → `roles` (on delete cascade) |

Indexes: (role_id)

#### `personal_access_tokens`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `tokenable_type` | varchar(255) | no | | |
| `tokenable_id` | bigint unsigned | no | | |
| `name` | text | no | | |
| `token` | varchar(64) | no | | |
| `abilities` | text | yes | | |
| `last_used_at` | timestamp | yes | | |
| `expires_at` | timestamp | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (expires_at), (tokenable_type,tokenable_id), unique (token)

### Addresses and waste catalogue

#### `addresses`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete cascade) |
| `address_type` | varchar(20) | no | `home` | |
| `division` | varchar(50) | no | | |
| `district` | varchar(60) | no | | |
| `upazila` | varchar(60) | yes | | |
| `area` | varchar(100) | yes | | |
| `street_address` | varchar(255) | no | | |
| `postal_code` | varchar(20) | yes | | |
| `latitude` | decimal(10,7) | yes | | |
| `longitude` | decimal(10,7) | yes | | |
| `is_default` | tinyint(1) | no | `0` | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (division,district), (latitude,longitude), (user_id,is_default)

#### `waste_categories`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `name` | varchar(100) | no | | |
| `slug` | varchar(120) | no | | |
| `description` | text | yes | | |
| `icon` | varchar(50) | yes | | |
| `unit` | varchar(10) | no | `kg` | |
| `is_recyclable` | tinyint(1) | no | `1` | |
| `is_biodegradable` | tinyint(1) | no | `0` | |
| `points_per_unit` | decimal(8,2) | no | `0.00` | |
| `is_active` | tinyint(1) | no | `1` | |
| `sort_order` | smallint unsigned | no | `0` | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (is_active), (is_biodegradable), (is_recyclable), unique (name), unique (slug)

#### `waste_items`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `waste_category_id` | bigint unsigned | no | | FK → `waste_categories` (on delete restrict) |
| `name` | varchar(120) | no | | |
| `description` | text | yes | | |
| `unit` | varchar(10) | no | `kg` | |
| `estimated_price` | decimal(10,2) | no | `0.00` | BDT per unit |
| `is_recyclable` | tinyint(1) | no | `1` | |
| `is_active` | tinyint(1) | no | `1` | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (is_active,waste_category_id), unique (waste_category_id,name)

#### `waste_reports`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `address_id` | bigint unsigned | yes | | FK → `addresses` (on delete set null) |
| `waste_category_id` | bigint unsigned | yes | | FK → `waste_categories` (on delete restrict) |
| `title` | varchar(150) | no | | |
| `description` | text | yes | | |
| `image_path` | varchar(255) | yes | | |
| `latitude` | decimal(10,7) | yes | | |
| `longitude` | decimal(10,7) | yes | | |
| `status` | varchar(20) | no | `pending` | |
| `reported_at` | datetime | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (latitude,longitude), (status,reported_at), (user_id,reported_at)

### Collection

#### `collection_requests`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `request_code` | varchar(30) | no | | |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `address_id` | bigint unsigned | no | | FK → `addresses` (on delete restrict) |
| `requested_date` | date | no | | |
| `preferred_time` | varchar(20) | yes | | |
| `status` | varchar(20) | no | `pending` | |
| `notes` | text | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (status,requested_date), (user_id,status), unique (request_code)

#### `collectors`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `employee_code` | varchar(30) | no | | |
| `availability_status` | varchar(20) | no | `off_duty` | |
| `verification_status` | varchar(20) | no | `pending` | |
| `joining_date` | date | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (availability_status), (verification_status), unique (employee_code), unique (user_id)

#### `vehicles`

Extended in STEP 12 (`2027_01_02_000001_add_vehicle_management`). Archived = soft deleted;
codes, plates and chassis numbers stay unique across archived rows.

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `vehicle_code` | varchar(30) | no | | |
| `registration_number` | varchar(40) | no | | |
| `chassis_number` | varchar(50) | yes | | unique |
| `vehicle_type` | varchar(20) | no | | |
| `brand`, `model` | varchar(60) | yes | | |
| `manufacture_year` | smallint unsigned | yes | | |
| `colour` | varchar(30) | yes | | |
| `energy_type` | varchar(15) | yes | | diesel, petrol, cng, lpg, electric, manual |
| `capacity` | decimal(10,2) | no | | kg |
| `volume_capacity_m3` | decimal(8,2) | yes | | |
| `odometer_km` | decimal(10,1) | yes | | highest valid reading (set by the server) |
| `purchase_date` | date | yes | | |
| `photo_path` | varchar(255) | yes | | private disk |
| `notes` | text | yes | | |
| `current_status` | varchar(20) | no | `available` | not mass assignable |
| `retired_at` | datetime | yes | | |
| `retired_reason` | varchar(255) | yes | | |
| `current_latitude` | decimal(10,7) | yes | | not used yet (Step 13) |
| `current_longitude` | decimal(10,7) | yes | | not used yet (Step 13) |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (current_status), (vehicle_type), (energy_type), (current_status,deleted_at), unique (registration_number),
unique (vehicle_code), unique (chassis_number)

#### `vehicle_documents` (STEP 12)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `vehicle_id` | bigint unsigned | no | | FK → `vehicles` (on delete restrict) |
| `type` | varchar(20) | no | | registration, insurance, fitness, tax_token |
| `document_number` | varchar(60) | yes | | |
| `issuer` | varchar(100) | yes | | |
| `starts_on` | date | yes | | |
| `expires_on` | date | yes | | NULL = never expires |
| `cost` | decimal(12,2) | no | 0 | BDT |
| `file_path`, `file_name` | varchar | yes | | private disk |
| `renewed_by_id` | bigint unsigned | yes | | FK → `vehicle_documents` (the renewal; on delete set null) |
| `created_by` | bigint unsigned | yes | | FK → `users` (on delete set null) |
| `archived_at` | datetime | yes | | |
| `created_at`, `updated_at` | timestamp | yes | | |

Indexes: (vehicle_id,type,archived_at), (expires_on,archived_at)

#### `vehicle_maintenance_records` (STEP 12)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `vehicle_id` | bigint unsigned | no | | FK → `vehicles` (on delete restrict) |
| `type` | varchar(15) | no | | service, repair, tyre, inspection, cleaning, other |
| `title` | varchar(150) | no | | |
| `description` | text | yes | | |
| `status` | varchar(15) | no | `scheduled` | scheduled, in_progress, completed, cancelled |
| `scheduled_for` | date | yes | | |
| `started_at`, `completed_at`, `cancelled_at` | datetime | yes | | |
| `odometer_km` | decimal(10,1) | yes | | |
| `workshop` | varchar(150) | yes | | |
| `cost` | decimal(12,2) | yes | | BDT, required to complete |
| `next_due_on` | date | yes | | |
| `next_due_km` | decimal(10,1) | yes | | |
| `created_by` | bigint unsigned | yes | | FK → `users` |
| `created_at`, `updated_at` | timestamp | yes | | |

Indexes: (vehicle_id,status), (status,completed_at)

#### `vehicle_fuel_logs` (STEP 12)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `vehicle_id` | bigint unsigned | no | | FK → `vehicles` (on delete restrict) |
| `collector_id` | bigint unsigned | yes | | FK → `collectors` (on delete set null) |
| `filled_at` | datetime | no | | |
| `energy_type` | varchar(15) | no | | |
| `quantity` | decimal(10,3) | no | | |
| `unit` | varchar(10) | no | | litre, m3, kwh |
| `unit_price` | decimal(10,2) | no | | BDT |
| `total_cost` | decimal(12,2) | no | | quantity × unit_price, set by the server |
| `odometer_km` | decimal(10,1) | yes | | |
| `is_full_tank` | tinyint(1) | no | 0 | |
| `station` | varchar(150) | yes | | |
| `receipt_path` | varchar(255) | yes | | private disk |
| `notes` | text | yes | | |
| `created_by`, `voided_by` | bigint unsigned | yes | | FK → `users` |
| `voided_at` | datetime | yes | | never deleted; voided instead |
| `void_reason` | varchar(255) | yes | | |
| `created_at`, `updated_at` | timestamp | yes | | |

Indexes: (vehicle_id,voided_at,filled_at), (collector_id,filled_at)

#### `vehicle_usage_logs` (STEP 12)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `vehicle_id` | bigint unsigned | no | | FK → `vehicles` (on delete restrict) |
| `collector_id` | bigint unsigned | yes | | FK → `collectors` (on delete set null) |
| `started_at` | datetime | no | | |
| `ended_at` | datetime | yes | | NULL = trip in progress |
| `start_odometer_km`, `end_odometer_km` | decimal(10,1) | yes | | optional for manual vehicles |
| `purpose` | varchar(15) | no | | collection, cleanup, maintenance, other |
| `notes` | text | yes | | |
| `created_by`, `voided_by` | bigint unsigned | yes | | FK → `users` |
| `voided_at` | datetime | yes | | |
| `void_reason` | varchar(255) | yes | | |
| `created_at`, `updated_at` | timestamp | yes | | |

Indexes: (vehicle_id,voided_at,started_at), (collector_id,ended_at)

#### `vehicle_document_reminders` (STEP 12)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `vehicle_document_id` | bigint unsigned | no | | FK → `vehicle_documents` (on delete cascade) |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete cascade) |
| `stage` | varchar(30) | no | | before_30 … due, overdue_N |
| `emailed` | tinyint(1) | no | 0 | |
| `sent_at` | datetime | no | | |

Indexes: unique (vehicle_document_id,user_id,stage), so a reminder is sent once.

#### `collector_vehicle_assignments`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `collector_id` | bigint unsigned | no | | FK → `collectors` (on delete restrict) |
| `vehicle_id` | bigint unsigned | no | | FK → `vehicles` (on delete restrict) |
| `assigned_at` | datetime | no | | |
| `released_at` | datetime | yes | | |
| `notes` | varchar(255) | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (collector_id,released_at), (vehicle_id,released_at)

#### `collections`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `collection_request_id` | bigint unsigned | no | | FK → `collection_requests` (on delete restrict) |
| `collector_id` | bigint unsigned | no | | FK → `collectors` (on delete restrict) |
| `vehicle_id` | bigint unsigned | yes | | FK → `vehicles` (on delete restrict) |
| `actual_collection_date` | datetime | yes | | |
| `actual_weight` | decimal(10,2) | yes | | kg |
| `collection_status` | varchar(20) | no | `scheduled` | |
| `notes` | text | yes | | |
| `proof_image_path` | varchar(255) | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (collection_status,actual_collection_date), (collector_id,collection_status)

#### `waste_tracking`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `collection_id` | bigint unsigned | no | | FK → `collections` (on delete cascade) |
| `status` | varchar(20) | no | | |
| `latitude` | decimal(10,7) | yes | | |
| `longitude` | decimal(10,7) | yes | | |
| `location_description` | varchar(255) | yes | | |
| `recorded_at` | datetime | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (collection_id,recorded_at)

#### `route_templates` (STEP 13)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `name` | varchar(120) | no |  | unique |
| `weekdays` | json | no |  | ISO days 1–7 |
| `pickup_time_slot_id` | bigint unsigned | yes |  | FK → `pickup_time_slots` (on delete set null) |
| `preferred_collector_id` | bigint unsigned | yes |  | FK → `collectors` (on delete set null) |
| `preferred_vehicle_id` | bigint unsigned | yes |  | FK → `vehicles` (on delete set null) |
| `start_label` / `end_label` | varchar(150) | yes |  |  |
| `start_latitude` … `end_longitude` | decimal(10,7) | yes |  |  |
| `notes` | text | yes |  |  |
| `is_active` | tinyint(1) | no | `1` |  |
| `created_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (name), (is_active)

#### `route_template_areas` (STEP 13)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `route_template_id` | bigint unsigned | no |  | FK → `route_templates` (on delete cascade) |
| `district` | varchar(60) | no |  |  |
| `upazila` | varchar(60) | yes |  | NULL = whole district |
| `area` | varchar(120) | yes |  | NULL = every area |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: (route_template_id,district)

#### `collection_routes` (STEP 13)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `route_code` | varchar(30) | no |  | unique, e.g. RT-20270105-4KQ2 |
| `name` | varchar(120) | no |  |  |
| `service_date` | date | no |  |  |
| `pickup_time_slot_id` | bigint unsigned | yes |  | FK → `pickup_time_slots` (on delete set null); NULL = whole day |
| `collector_id` | bigint unsigned | yes |  | FK → `collectors` (on delete restrict) |
| `vehicle_id` | bigint unsigned | yes |  | FK → `vehicles` (on delete restrict) |
| `route_template_id` | bigint unsigned | yes |  | FK → `route_templates` (on delete set null) |
| `status` | varchar(15) | no | `draft` |  |
| `start_label` … `end_longitude` | varchar / decimal(10,7) | yes |  |  |
| `planned_start_at` | datetime | yes |  |  |
| `planned_distance_km` | decimal(8,2) | yes |  | estimate |
| `planned_minutes` | int unsigned | yes |  | estimate |
| `assigned_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `assigned_at` / `started_at` / `completed_at` / `cancelled_at` | datetime | yes |  |  |
| `cancellation_reason` | varchar(255) | yes |  |  |
| `location_consent_at` | datetime | yes |  | collector agreed to share location |
| `created_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `notes` | text | yes |  |  |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (route_code), (service_date,status), (collector_id,service_date), (vehicle_id,service_date), unique (route_template_id,service_date)

#### `collection_route_stops` (STEP 13)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `collection_route_id` | bigint unsigned | no |  | FK → `collection_routes` (on delete cascade) |
| `stop_type` | varchar(10) | no | `pickup` |  |
| `collection_request_id` | bigint unsigned | yes |  | FK → `collection_requests` (on delete restrict) |
| `collection_id` | bigint unsigned | yes |  | FK → `collections` (on delete set null) |
| `active_request_id` | bigint unsigned | yes |  | unique; = request while the route is active |
| `position` | smallint unsigned | no |  |  |
| `latitude` / `longitude` | decimal(10,7) | yes |  | NULL = location missing |
| `planned_arrival_at` | datetime | yes |  |  |
| `service_minutes` | smallint unsigned | no | `6` |  |
| `status` | varchar(10) | no | `pending` |  |
| `arrived_at` / `finished_at` | datetime | yes |  |  |
| `skip_reason` | varchar(255) | yes |  |  |
| `notified_on_way_at` / `notified_near_at` | datetime | yes |  | resident told once |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (active_request_id), (collection_route_id,position), (collection_route_id,status), (collection_request_id)

#### `route_live_positions` (STEP 13)

One row per route: the collector's latest position only, deleted when sharing stops, the route ends, or after 2 hours.

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `collection_route_id` | bigint unsigned | no |  | unique; FK → `collection_routes` (on delete cascade) |
| `latitude` / `longitude` | decimal(10,7) | no |  |  |
| `accuracy_m` | decimal(8,1) | yes |  |  |
| `recorded_at` | datetime | no |  |  |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (collection_route_id), (recorded_at)

#### `smart_bins`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `bin_code` | varchar(30) | no |  | unique (archived bins too) |
| `name` | varchar(120) | yes |  |  |
| `bin_type` | varchar(20) | no | `street` | street, household, community, commercial, underground, recycling_station |
| `waste_category_id` | bigint unsigned | yes |  | FK → `waste_categories` (on delete restrict) |
| `address_id` | bigint unsigned | yes |  | legacy, not used (a bin has its own location) |
| `latitude` | decimal(10,7) | no |  |  |
| `longitude` | decimal(10,7) | no |  |  |
| `division` / `district` / `upazila` | varchar(60) | yes |  |  |
| `area` | varchar(120) | yes |  |  |
| `location_note` | varchar(255) | yes |  |  |
| `capacity` | decimal(8,2) | no |  | litres, CHECK > 0 |
| `manufacturer` / `model` | varchar(80) | yes |  |  |
| `serial_number` | varchar(80) | yes |  | unique |
| `installed_at` | date | yes |  |  |
| `current_fill_percentage` | tinyint unsigned | no | `0` |  |
| `status` | varchar(20) | no | `active` | active, full, maintenance, inactive |
| `last_reading_at` | datetime | yes |  | time of the latest reading |
| `last_emptied_at` | datetime | yes |  |  |
| `update_limit_hours` | smallint unsigned | yes |  | STEP 15: "no recent update" limit; NULL = 48 h |
| `photo_path` | varchar(255) | yes |  | private disk |
| `notes` | text | yes |  |  |
| `created_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `created_at` / `updated_at` / `deleted_at` | timestamp | yes |  |  |

Indexes: (latitude,longitude), (status), (status,current_fill_percentage), (bin_type), (district,area), (deleted_at,status), unique (bin_code), unique (serial_number)

#### `smart_bin_readings`

Append-only: the model refuses updates and deletes.

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `fill_percentage` | tinyint unsigned | no |  | 0–100 |
| `recorded_at` | datetime | no |  |  |
| `recorded_by` | bigint unsigned | yes |  | FK → `users` (on delete set null); NULL = system |
| `source` | varchar(10) | no | `manual` | manual, emptied |
| `note` | varchar(255) | yes |  |  |
| `client_key` | varchar(64) | yes |  | unique; STEP 15 retry key sent by the app |
| `created_at` | timestamp | yes |  |  |

Indexes: (smart_bin_id,recorded_at), (smart_bin_id,source), unique (client_key)

#### `smart_bin_overflow_events` (STEP 14)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `open_bin_id` | bigint unsigned | yes |  | unique; = bin while open |
| `cause` | varchar(10) | no |  | level, reported |
| `highest_level` | tinyint unsigned | no |  |  |
| `started_at` | datetime | no |  |  |
| `resolved_at` | datetime | yes |  |  |
| `reported_by` / `resolved_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `note` | varchar(255) | yes |  |  |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (open_bin_id), (smart_bin_id,started_at), (resolved_at)

#### `smart_bin_problem_reports` (STEP 14)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `reported_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `source` | varchar(10) | no | `staff` | STEP 15: staff, resident |
| `reporter_count` / `far_reporter_count` | int unsigned | no | `0` | STEP 15: residents in the group / more than 200 m away |
| `type` | varchar(15) | no |  | damaged, blocked, lid_broken, overflowing, other, full |
| `description` | text | yes |  |  |
| `photo_path` | varchar(255) | yes |  | private disk |
| `status` | varchar(15) | no | `open` | open, in_progress, resolved, rejected |
| `review_result` | varchar(10) | yes |  | STEP 15: confirmed, rejected |
| `reviewed_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `reviewed_at` | datetime | yes |  |  |
| `review_note` | varchar(255) | yes |  |  |
| `confirmed_level` | tinyint unsigned | yes |  | the real level found |
| `confirmed_reading_id` | bigint unsigned | yes |  | FK → `smart_bin_readings` (on delete set null) |
| `open_key` | varchar(40) | yes |  | unique; "bin:type" while open |
| `resolved_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `resolved_at` | datetime | yes |  |  |
| `resolution_note` | varchar(255) | yes |  |  |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (open_key), (smart_bin_id,status), (status,created_at), (source,status,review_result)

#### `smart_bin_problem_reporters` (STEP 15)

Each resident in a grouped report.

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `problem_report_id` | bigint unsigned | no |  | FK → `smart_bin_problem_reports` (on delete cascade) |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `user_id` | bigint unsigned | no |  | FK → `users` (on delete cascade) |
| `type` | varchar(15) | no |  | as the report |
| `note` | text | yes |  |  |
| `photo_path` | varchar(255) | yes |  | private disk, location data removed |
| `latitude` / `longitude` | decimal(10,7) | yes |  | the phone, only if shared |
| `distance_m` | int unsigned | yes |  | from the bin |
| `far_from_bin` | boolean | no | `false` | more than 200 m |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (problem_report_id,user_id), (user_id,created_at)

#### `smart_bin_fill_estimates` (STEP 15)

The latest estimate per bin. Never a reading.

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | unique; FK → `smart_bins` (on delete cascade) |
| `state` | varchar(20) | no |  | estimated, not_enough_data, not_applicable |
| `reason` | varchar(255) | yes |  | why there is no estimate |
| `estimated_level` | tinyint unsigned | yes |  | as of `calculated_at` |
| `rate_per_hour` | decimal(8,4) | yes |  | percent per hour (median) |
| `based_on_level` / `based_on_reading_at` | tinyint unsigned / datetime | yes |  | the last real reading |
| `almost_full_at` / `full_at` | datetime | yes |  | 80 % / 100 % |
| `confidence` / `confidence_reason` | varchar(10) / varchar(255) | yes |  | low, medium, high |
| `periods_used` / `readings_used` | smallint unsigned | no | `0` |  |
| `method` | varchar(40) | no |  | e.g. median-rate-v1 |
| `calculated_at` | datetime | no |  |  |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (smart_bin_id), (state,full_at)

#### `smart_bin_estimate_checks` (STEP 15)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `reading_id` | bigint unsigned | no |  | unique; FK → `smart_bin_readings` (on delete cascade) |
| `estimated_level` / `actual_level` | tinyint unsigned | no |  |  |
| `error` | smallint | no |  | actual − estimated |
| `hours_ahead` | decimal(8,2) | no |  | hours after the last real reading |
| `confidence` / `method` | varchar | yes / no |  |  |
| `estimate_calculated_at` | datetime | no |  |  |
| `created_at` | timestamp | yes |  |  |

Indexes: unique (reading_id), (smart_bin_id,created_at), (created_at)

#### `smart_bin_inspection_schedules` (STEP 15)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | unique; FK → `smart_bins` (on delete cascade) |
| `every_days` | smallint unsigned | no |  |  |
| `next_due_on` | date | no |  | Dhaka day |
| `collector_id` | bigint unsigned | yes |  | FK → `collectors` (on delete set null); NULL = any collector |
| `active` | boolean | no | `true` |  |
| `created_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (smart_bin_id), (active,next_due_on)

#### `smart_bin_inspections` (STEP 15)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `schedule_id` | bigint unsigned | yes |  | FK → `smart_bin_inspection_schedules` (on delete set null) |
| `open_schedule_id` | bigint unsigned | yes |  | unique; = schedule while due |
| `due_on` | date | no |  |  |
| `status` | varchar(10) | no | `due` | due, completed, skipped |
| `overdue_at` | datetime | yes |  | marked by the daily command |
| `inspected_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `inspected_at` | datetime | yes |  |  |
| `fill_percentage` | tinyint unsigned | yes |  |  |
| `reading_id` | bigint unsigned | yes |  | FK → `smart_bin_readings` (on delete set null) |
| `checklist` | json | yes |  | body, lid, lock, cleanliness, access, label: ok / problem |
| `result` | varchar(15) | yes |  | good, needs_cleaning, needs_repair |
| `notes` | text | yes |  |  |
| `photo_path` | varchar(255) | yes |  | private disk |
| `problem_report_id` | bigint unsigned | yes |  | FK → `smart_bin_problem_reports` (on delete set null) |
| `cleaning_suggested` | boolean | no | `false` |  |
| `maintenance_record_id` | bigint unsigned | yes |  | FK → `smart_bin_maintenance_records` (on delete set null) |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (schedule_id,due_on), unique (open_schedule_id), (status,due_on), (smart_bin_id,status)

#### `smart_bin_alerts` (STEP 16)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `type` | varchar(20) | no |  | almost_full, full, overflow, no_recent_update, damaged |
| `severity` | varchar(10) | no |  | info, warning, critical |
| `status` | varchar(15) | no | `open` | open, acknowledged, resolved |
| `title` / `details` | varchar(160) / text | no / yes |  |  |
| `source_type` / `source_id` | varchar(40) / bigint unsigned | yes |  | overflow_event, problem_report, reading |
| `open_key` | varchar(40) | yes |  | unique; "bin:type" while unresolved |
| `level_key` | bigint unsigned | yes |  | unique; = bin while an unresolved level alert |
| `level_at_open` | tinyint unsigned | yes |  |  |
| `opened_at` | datetime | no |  |  |
| `acknowledged_by` / `acknowledged_at` | bigint unsigned / datetime | yes |  | FK → `users` (on delete set null) |
| `resolved_at` / `resolved_by` | datetime / bigint unsigned | yes |  | FK → `users`; NULL = automatic |
| `resolution_note` | varchar(255) | yes |  |  |
| `suppressed` | boolean | no | `false` | resolved by hand while the cause existed |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (open_key), unique (level_key), (status,severity), (smart_bin_id,type,status), (type,status), (opened_at)

#### `smart_bin_alert_deliveries` (STEP 16)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `user_id` | bigint unsigned | no |  | FK → `users` (on delete cascade) |
| `alert_id` | bigint unsigned | yes |  | FK → `smart_bin_alerts` (on delete cascade) |
| `kind` | varchar(30) | no |  | opened, reminder, burst, summary, collector, resident |
| `channel` | varchar(10) | no |  | in_app, email |
| `dedupe_key` | varchar(120) | no |  |  |
| `created_at` | timestamp | yes |  |  |

Indexes: unique (user_id,dedupe_key,channel), (alert_id,kind)

#### `smart_bin_alert_preferences` (STEP 16)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `user_id` | bigint unsigned | no |  | FK → `users` (on delete cascade) |
| `alert_type` | varchar(20) | no |  |  |
| `in_app` / `email` | boolean | no |  | overflow in_app is always on |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (user_id,alert_type)

#### `smart_bin_collection_tasks` (STEP 16)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `task_code` | varchar(30) | no |  | unique |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `alert_id` | bigint unsigned | yes |  | FK → `smart_bin_alerts` (on delete set null) |
| `active_bin_id` | bigint unsigned | yes |  | unique; = bin while active |
| `reason` | varchar(255) | no |  |  |
| `priority` | varchar(10) | no |  | normal, high, urgent |
| `status` | varchar(15) | no | `pending` | pending, approved, planned, in_progress, completed, failed, cancelled |
| `created_automatically` | boolean | no | `false` |  |
| `due_at` | datetime | no |  |  |
| `planned_date` / `pickup_time_slot_id` | date / bigint unsigned | yes |  | FK → `pickup_time_slots` (on delete set null) |
| `collector_id` / `vehicle_id` | bigint unsigned | yes |  | FK → `collectors` / `vehicles` (on delete set null) |
| `route_stop_id` | bigint unsigned | yes |  | the stop while on a route |
| `level_before` | tinyint unsigned | yes |  |  |
| `estimated_load_kg` | decimal(8,2) | yes |  | estimate |
| `started_at` / `completed_at` / `failed_at` / `cancelled_at` | datetime | yes |  |  |
| `collected_weight` | decimal(8,2) | yes |  | kg |
| `proof_photo_path` | varchar(255) | yes |  | private disk |
| `reading_id` | bigint unsigned | yes |  | FK → `smart_bin_readings` (on delete set null) |
| `failure_reason` / `cancellation_reason` | varchar(255) | yes |  |  |
| `notes` | text | yes |  |  |
| `approved_by` / `approved_at` / `created_by` | | yes |  | FK → `users` (on delete set null) |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (task_code), unique (active_bin_id), (status,due_at), (collector_id,status), (vehicle_id,planned_date), (planned_date)

`collection_route_stops` (STEP 16): `smart_bin_id` (FK → `smart_bins`, set null), `bin_task_id` (FK → `smart_bin_collection_tasks`, set null), `active_bin_task_id` (unique while the route is active).

#### `smart_bin_maintenance_records` (STEP 14)

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `smart_bin_id` | bigint unsigned | no |  | FK → `smart_bins` (on delete cascade) |
| `problem_report_id` | bigint unsigned | yes |  | FK → `smart_bin_problem_reports` (on delete set null) |
| `active_bin_id` | bigint unsigned | yes |  | unique; = bin while in progress |
| `type` | varchar(15) | no |  | cleaning, repair, relocation, replacement, inspection, other |
| `status` | varchar(15) | no | `scheduled` | scheduled, in_progress, completed, cancelled |
| `scheduled_for` | date | yes |  |  |
| `started_at` / `completed_at` / `cancelled_at` | datetime | yes |  |  |
| `assigned_to` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `cost` | decimal(12,2) | yes |  | BDT |
| `notes` | text | yes |  |  |
| `created_by` | bigint unsigned | yes |  | FK → `users` (on delete set null) |
| `created_at` / `updated_at` | timestamp | yes |  |  |

Indexes: unique (active_bin_id), (smart_bin_id,status), (status,scheduled_for)

### Recycling, waste bank and rewards

#### `recycling_centers`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `name` | varchar(150) | no | | |
| `registration_number` | varchar(60) | no | | |
| `address_id` | bigint unsigned | yes | | FK → `addresses` (on delete set null) |
| `manager_id` | bigint unsigned | yes | | FK → `users` (on delete set null) |
| `contact_person` | varchar(120) | no | | |
| `phone` | varchar(30) | no | | |
| `email` | varchar(255) | yes | | |
| `latitude` | decimal(10,7) | yes | | |
| `longitude` | decimal(10,7) | yes | | |
| `processing_capacity` | decimal(12,2) | no | `0.00` | kg per day |
| `status` | varchar(20) | no | `active` | account status (RecordStatus) |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

STEP 17 (`2027_01_08_000001_add_recycling_center_management`) adds: `center_code` varchar(20) unique · `description` text ·
`website` · `license_number` · `license_expires_on` date · `license_file_path` (private disk) · `license_warned_for` date ·
the center's **own location** `division`, `district`, `upazila`, `area`, `street_address` (copied from `address_id`, which is
kept as a legacy link) · `storage_capacity_kg` decimal(12,2) · `operating_status` (default `open`) · `status_note` ·
`reopens_on` date · `photo_path` (private disk) · `verification_status` (default `pending`; existing centers were set to
`verified`) · `verified_at` · `verified_by` FK → users · `rejection_reason` · `pending_changes` json (manager changes waiting for
an admin) · `pending_changes_at` · `created_by` FK → users. Status, verification, manager, code and files are not mass assignable.

Indexes: (latitude,longitude), (status), unique (registration_number), unique (center_code), (verification_status,status),
(district,area), (operating_status), (license_expires_on)

#### `recycling_center_materials` (STEP 17)

`recycling_center_id` FK (cascade) · `waste_category_id` FK (restrict) · `waste_item_id` FK nullable (null = the whole category) ·
`item_key` (= item id or 0, for the unique key) · `is_excluded` · `min_kg`, `max_kg`, `daily_limit_kg` · `condition_note` ·
`active` · `approval_status` (approved | pending | rejected; hazardous, e-waste and medical start pending) · `approved_by`,
`approved_at`. Unique (recycling_center_id, waste_category_id, item_key).

#### `recycling_center_hours` and `recycling_center_special_hours` (STEP 17)

Hours: `recycling_center_id`, `weekday` (ISO 1–7), `opens_at`, `closes_at` (earlier than `opens_at` = after midnight). Special
hours: `recycling_center_id`, `date` (unique per center), `is_closed`, `opens_at`, `closes_at`, `reason`. "Open now" is computed
in Asia/Dhaka and never stored.

#### `recycling_center_reviews` and `recycling_center_review_reports` (STEP 17)

Reviews: `recycling_center_id`, `user_id` (unique together), `recycling_transaction_id` and `collection_id` (what made the
resident eligible), `rating` (CHECK 1–5), `comment`, `status` (published | hidden), `reply`, `replied_by`, `replied_at`,
`hidden_reason`, `hidden_by`, `hidden_at`. Reports: `review_id`, `reported_by` (unique together), `reason`, `status`.

#### `recycling_processing_logs` (STEP 17)

Append-only history of each record: `recycling_transaction_id`, `old_status`, `new_status`, `recycled_weight`,
`rejected_weight`, `note`, `changed_by`, `created_at`. The model refuses updates and deletes.

#### `recycling_submissions` (STEP 18)

`submission_code` unique · `user_id` · `recycling_center_id` · `method` (drop_off | pickup) ·
`collection_request_id` nullable UNIQUE (one normal pickup) · `address_id`, `pickup_time_slot_id` (pickups) ·
`planned_date` · `status` (draft, submitted, accepted, received, completed, rejected, cancelled, expired; not
mass assignable) · `notes`, `reason` · `submitted_at`, `accepted_at`, `decided_by`, `received_by`,
`received_at`, `completed_at`, `cancelled_at`, `expired_at` · `reminded_for`. Indexes `rs_user_status_index`,
`rs_center_status_date_index`, `rs_status_date_index`.

#### `recycling_submission_items` (STEP 18)

`recycling_submission_id` (cascade) · `position` · `waste_category_id`, `waste_item_id` ·
`estimated_quantity` DECIMAL(10,2) + `estimated_unit` (the resident's estimate, never a final weight) ·
`original_waste_category_id`, `original_waste_item_id` (what the resident entered when staff changed it) ·
`added_by_center` · `received_weight_kg`, `accepted_weight_kg`, `rejected_weight_kg` DECIMAL(10,2)
(accepted + rejected = received) · `grade` (A | B | C | rejected), `grade_reason`, `grade_reason_text`,
`graded_by`, `graded_at` · `note` · AI record: `ai_suggestion_shown`, `ai_shown_before_choice`,
`ai_suggested_grade`, `ai_confidence`, `ai_model`, `ai_agreed` (never the grade itself).

#### `recycling_item_photos` and `recycling_item_photo_analyses` (STEP 18)

Photos: `recycling_submission_item_id`, `taken_by` (resident | center), `path` (private disk),
`size_bytes`, `uploaded_by`. Analyses (one per photo, UNIQUE): `status` (pending, completed, failed),
`predicted_category`, `confidence`, `top_predictions`, `detections`, `classifier_model`, `check_result`
(ok, different_material, mixed, unclear), `check_message`, and only from a trained grader:
`suggested_grade`, `grade_confidence`, `grade_probabilities`, `grader_model`, `grade_note`; `error`,
`attempts`, `analysed_at`.

#### `recycling_submission_histories` and `material_grading_guides` (STEP 18)

Histories: `recycling_submission_id`, `old_status`, `new_status`, `changed_by`, `note`, `created_at`;
never edited or deleted. Guides: `waste_category_id`, `waste_item_id`, `item_key`, `grade`,
`description`, `example_photo_path`, `active`, `updated_by`; UNIQUE (category, item_key, grade) `mgg_unique`.

STEP 18 also adds `recycling_submission_item_id` (nullable, UNIQUE) to `recycling_transactions` (with
`grade`) and to `waste_transactions`: one processing record and one ledger row per submitted material.

#### `recycling_transactions`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `recycling_center_id` | bigint unsigned | no | | FK → `recycling_centers` (on delete restrict) |
| `collection_id` | bigint unsigned | yes | | FK → `collections` (on delete restrict) |
| `waste_category_id` | bigint unsigned | no | | FK → `waste_categories` (on delete restrict) |
| `received_weight` | decimal(10,2) | no | | kg |
| `recycled_weight` | decimal(10,2) | no | `0.00` | kg |
| `rejected_weight` | decimal(10,2) | no | `0.00` | kg |
| `processing_status` | varchar(20) | no | `received` | |
| `transaction_date` | datetime | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

STEP 17 adds: `source` (collection | direct | other) · `supplier_note` · `received_by` FK → users · `notes` · `loss_note` (why
recycled + rejected is less than received) · `completed_at` · `corrected_at`, `corrected_by`, `correction_reason` (admin
corrections of final records). Records are never deleted.

Indexes: (processing_status,transaction_date), (recycling_center_id,transaction_date), unique (collection_id) (a pickup is
received once), `recycling_tx_center_status_index` (recycling_center_id,processing_status)

#### `waste_banks`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `account_code` | varchar(20) | yes | | unique (STEP 19), e.g. WB-000001 |
| `current_balance` | decimal(12,2) | no | `0.00` | BDT; the ledger sum |
| `held_balance` | decimal(12,2) | no | `0.00` | open payout requests (STEP 19) |
| `total_deposited` | decimal(12,2) | no | `0.00` | |
| `total_redeemed` | decimal(12,2) | no | `0.00` | |
| `status` | varchar(20) | no | `active` | |
| `frozen_reason` | varchar(255) | yes | | STEP 19 |
| `frozen_by` | bigint unsigned | yes | | FK → `users` (set null) |
| `frozen_at` | datetime | yes | | frozen = no payouts |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (status), unique (user_id), unique `wb_account_code_unique`

#### `waste_bank_transactions`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `waste_bank_id` | bigint unsigned | no | | FK → `waste_banks` (on delete restrict) |
| `transaction_type` | varchar(20) | no | | |
| `direction` | varchar(10) | no | | credit \| debit |
| `amount` | decimal(12,2) | no | | |
| `balance_after` | decimal(12,2) | no | | |
| `collection_id` | bigint unsigned | yes | | FK → `collections` (on delete restrict) |
| `reference_type` | varchar(30) | yes | | deposit \| correction \| redemption \| adjustment (STEP 19) |
| `reference_id` | bigint unsigned | yes | | |
| `reversed_transaction_id` | bigint unsigned | yes | | FK → `waste_bank_transactions`, unique (reversed once) |
| `description` | varchar(255) | yes | | |
| `created_by` | bigint unsigned | yes | | FK → `users` (set null) |
| `client_key` | varchar(64) | yes | | unique (retry key) |
| `transacted_at` | datetime | no | | |
| `created_at` | timestamp | yes | | |

Indexes: (waste_bank_id,transacted_at), unique `wbt_reference_unique` (reference_type,reference_id,transaction_type)

#### `material_prices`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `waste_category_id` | bigint unsigned | no |  | FK → `waste_categories` (restrict) |
| `waste_item_id` | bigint unsigned | yes |  | FK → `waste_items` (restrict); NULL = every item |
| `recycling_center_id` | bigint unsigned | yes |  | FK → `recycling_centers` (restrict); NULL = every center |
| `grade` | varchar(1) | no |  | A \| B \| C |
| `price_per_kg` | decimal(10,2) | no |  | BDT |
| `starts_on` | date | no |  |  |
| `ends_on` | date | yes |  | NULL = until the next price |
| `status` | varchar(12) | no | `suggested` | MaterialPriceStatus |
| `source` | varchar(12) | no | `manual` | manual \| csv \| suggestion \| estimate \| sample |
| `created_by`, `approved_by`, `decided_by` | bigint unsigned | yes |  | FK → `users` (set null) |
| `approved_at`, `decided_at` | datetime | yes |  |  |
| `note` | varchar(255) | yes |  |  |
| `created_at`, `updated_at` | timestamp | yes |  |  |

Indexes: `mp_cat_grade_status_start_index`, `mp_status_start_index`, `mp_center_status_index`

No two active prices of one scope overlap: checked by `MaterialPriceService` in a transaction that locks the category row (NULLs repeat in MySQL unique keys). A used price never changes (model guard).

#### `waste_bank_deposits`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `deposit_code` | varchar(20) | no |  | unique |
| `waste_bank_id` | bigint unsigned | no |  | FK → `waste_banks` (restrict) |
| `recycling_submission_id` | bigint unsigned | no |  | FK → `recycling_submissions` (restrict), **unique** |
| `recycling_center_id` | bigint unsigned | no |  | FK → `recycling_centers` (restrict) |
| `received_on` | date | no |  | Asia/Dhaka date: the price date |
| `total_weight_kg`, `rejected_weight_kg` | decimal(10,2) | no | `0.00` |  |
| `total_value` | decimal(12,2) | no | `0.00` | sum of rounded lines |
| `points` | int unsigned | no | `0` |  |
| `status` | varchar(15) | no |  | DepositStatus |
| `waste_bank_transaction_id` | bigint unsigned | yes |  | FK → `waste_bank_transactions`, unique |
| `credited_at`, `reviewed_at` | datetime | yes |  |  |
| `reviewed_by` | bigint unsigned | yes |  | FK → `users` (set null) |
| `reason` | varchar(255) | yes |  |  |
| `missing_prices` | json | yes |  |  |
| `created_at`, `updated_at` | timestamp | yes |  |  |

Indexes: `wbd_status_date_index`, `wbd_bank_created_index`

#### `waste_bank_deposit_items`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `waste_bank_deposit_id` | bigint unsigned | no |  | FK → `waste_bank_deposits` (cascade) |
| `recycling_submission_item_id` | bigint unsigned | no |  | FK, **unique** |
| `waste_category_id`, `waste_item_id` | bigint unsigned | no / yes |  | FK (restrict) |
| `grade` | varchar(10) | no |  | final grade by staff |
| `accepted_weight_kg`, `rejected_weight_kg` | decimal(10,2) | no |  |  |
| `rejected_reason` | varchar(255) | yes |  |  |
| `price_per_kg` | decimal(10,2) | yes |  | copy of the price used |
| `material_price_id` | bigint unsigned | yes |  | FK → `material_prices` (restrict) |
| `value` | decimal(12,2) | yes |  | kg × price, rounded half up |
| `points_basis` | decimal(12,4) | no | `0` | before rounding down |
| `created_at`, `updated_at` | timestamp | yes |  |  |

Indexes: `wbdi_price_index`, unique `wbdi_item_unique`

#### `waste_bank_corrections`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `waste_bank_deposit_id` | bigint unsigned | no |  | FK (restrict) |
| `recycling_submission_item_id` | bigint unsigned | no |  | FK (restrict) |
| `before`, `after` | json | no |  | kg, grade, price, value, points basis |
| `value_change` | decimal(12,2) | no |  | negative = taken back |
| `points_change` | int | no |  |  |
| `status` | varchar(15) | no |  | CorrectionStatus |
| `reason` | varchar(255) | no |  |  |
| `corrected_by`, `decided_by` | bigint unsigned | yes |  | FK → `users` (set null) |
| `waste_bank_transaction_id` | bigint unsigned | yes |  | FK, unique |
| `reward_id` | bigint unsigned | yes |  | FK → `rewards`, unique |
| `decided_at` | datetime | yes |  |  |
| `decision_note` | varchar(255) | yes |  |  |
| `created_at`, `updated_at` | timestamp | yes |  |  |

Indexes: `wbc_status_created_index`

#### `waste_bank_adjustments`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `waste_bank_id` | bigint unsigned | no |  | FK (restrict) |
| `kind` | varchar(10) | no |  | credit \| debit \| reversal |
| `amount` | decimal(12,2) | no |  |  |
| `target_transaction_id` | bigint unsigned | yes |  | FK → `waste_bank_transactions` (the reversed entry) |
| `reason` | varchar(255) | no |  |  |
| `status` | varchar(10) | no |  | pending \| applied \| rejected |
| `requested_by` | bigint unsigned | no |  | FK → `users` (restrict) |
| `decided_by` | bigint unsigned | yes |  | FK → `users` (set null) |
| `decided_at` | datetime | yes |  |  |
| `decision_note` | varchar(255) | yes |  |  |
| `waste_bank_transaction_id` | bigint unsigned | yes |  | FK, unique |
| `created_at`, `updated_at` | timestamp | yes |  |  |

Indexes: `wba_status_created_index`

#### `waste_bank_redemptions`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `redemption_code` | varchar(20) | no |  | unique |
| `waste_bank_id` | bigint unsigned | no |  | FK (restrict) |
| `amount` | decimal(12,2) | no |  | BDT |
| `method` | varchar(20) | no |  | RedemptionMethod |
| `recycling_center_id` | bigint unsigned | yes |  | FK (cash) |
| `receiver_details` | text | yes |  | **encrypted**, hidden |
| `receiver_masked` | varchar(60) | yes |  |  |
| `status` | varchar(12) | no |  | WasteBankRedemptionStatus |
| `requested_on` | date | no |  | Dhaka day, for the daily limit |
| `cash_code_hash` | varchar(255) | yes |  | hash only |
| `cash_code_expires_at`, `cash_code_locked_at` | datetime | yes |  |  |
| `cash_code_tries` | tinyint unsigned | no | `0` |  |
| `reference_number` | varchar(100) | yes |  |  |
| `approved_by`, `paid_by`, `decided_by` | bigint unsigned | yes |  | FK → `users` (set null) |
| `approved_at`, `paid_at`, `decided_at` | datetime | yes |  |  |
| `reason` | varchar(255) | yes |  |  |
| `client_key` | varchar(64) | yes |  | unique |
| `waste_bank_transaction_id` | bigint unsigned | yes |  | FK, unique (the one withdrawal) |
| `created_at`, `updated_at` | timestamp | yes |  |  |

Indexes: `wbr_bank_status_index`, `wbr_bank_day_index`, `wbr_status_approved_index`, `wbr_center_status_index`

#### `waste_bank_redemption_histories`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `waste_bank_redemption_id` | bigint unsigned | no |  | FK (restrict) |
| `old_status`, `new_status` | varchar(12) | yes / no |  |  |
| `changed_by` | bigint unsigned | yes |  | FK → `users` (set null) |
| `note` | varchar(255) | yes |  |  |
| `created_at` | timestamp | yes |  |  |

Indexes: `wbrh_redemption_index`

Append-only (model guard).

#### `waste_bank_statements`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no |  | PK |
| `waste_bank_id` | bigint unsigned | no |  | FK (restrict) |
| `month` | char(7) | no |  | YYYY-MM (Dhaka) |
| `path` | varchar(255) | yes |  | private disk, hidden |
| `opening_balance`, `total_in`, `total_out`, `closing_balance`, `held_at_end` | decimal(12,2) | no | `0.00` |  |
| `entries` | int unsigned | no | `0` |  |
| `points` | int | no | `0` |  |
| `status` | varchar(10) | no |  | ready \| failed |
| `error` | varchar(255) | yes |  |  |
| `created_at`, `updated_at` | timestamp | yes |  |  |

Indexes: unique `wbs_bank_month_unique` (waste_bank_id,month), `wbs_month_status_index`

#### `rewards`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `collection_id` | bigint unsigned | yes | | FK → `collections` (on delete set null) |
| `reward_type` | varchar(20) | no | | |
| `points` | int unsigned | no | | |
| `description` | varchar(255) | yes | | |
| `transaction_type` | varchar(10) | no | | credit \| debit |
| `status` | varchar(20) | no | `approved` | |
| `awarded_at` | datetime | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (user_id,awarded_at), (user_id,status,transaction_type)

#### `reward_redemptions`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `reward_id` | bigint unsigned | yes | | FK → `rewards` (on delete restrict) |
| `points` | int unsigned | no | | |
| `redeemed_for` | varchar(150) | no | | |
| `status` | varchar(20) | no | `pending` | |
| `requested_at` | datetime | no | | |
| `fulfilled_at` | datetime | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (user_id,status), unique (reward_id)

#### `waste_transactions`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `waste_category_id` | bigint unsigned | no | | FK → `waste_categories` (on delete restrict) |
| `waste_item_id` | bigint unsigned | yes | | FK → `waste_items` (on delete set null) |
| `collection_id` | bigint unsigned | yes | | FK → `collections` (on delete restrict) |
| `quantity` | decimal(10,2) | no | | |
| `unit` | varchar(10) | no | `kg` | |
| `transaction_type` | varchar(20) | no | | |
| `transaction_date` | datetime | no | | |
| `notes` | text | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (user_id,transaction_date), (waste_category_id,transaction_date)

### Communication and community

#### `user_notifications`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete cascade) |
| `title` | varchar(150) | no | | |
| `message` | text | no | | |
| `type` | varchar(20) | no | `info` | |
| `data` | json | yes | | |
| `read_at` | datetime | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (user_id,created_at), (user_id,read_at)

#### `complaints`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete restrict) |
| `collection_request_id` | bigint unsigned | yes | | FK → `collection_requests` (on delete set null) |
| `subject` | varchar(150) | no | | |
| `description` | text | no | | |
| `image_path` | varchar(255) | yes | | |
| `priority` | varchar(10) | no | `medium` | |
| `status` | varchar(20) | no | `open` | |
| `resolution_notes` | text | yes | | |
| `resolved_at` | datetime | yes | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (status,priority), (user_id,status)

#### `organizations`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `name` | varchar(150) | no | | |
| `organization_type` | varchar(20) | no | | |
| `registration_number` | varchar(60) | yes | | |
| `contact_person` | varchar(120) | yes | | |
| `email` | varchar(255) | yes | | |
| `phone` | varchar(30) | yes | | |
| `address_id` | bigint unsigned | yes | | FK → `addresses` (on delete set null) |
| `description` | text | yes | | |
| `status` | varchar(20) | no | `active` | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (organization_type), (status), unique (email), unique (registration_number)

#### `organization_users`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `organization_id` | bigint unsigned | no | | FK → `organizations` (on delete cascade) |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete cascade) |
| `role` | varchar(20) | no | `member` | |
| `joined_at` | datetime | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (user_id), unique (organization_id,user_id)

#### `cleanup_events`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `organization_id` | bigint unsigned | yes | | FK → `organizations` (on delete set null) |
| `title` | varchar(150) | no | | |
| `description` | text | yes | | |
| `location` | varchar(255) | no | | |
| `latitude` | decimal(10,7) | yes | | |
| `longitude` | decimal(10,7) | yes | | |
| `event_date` | date | no | | |
| `start_time` | time | no | | |
| `end_time` | time | yes | | |
| `participant_limit` | int unsigned | yes | | |
| `status` | varchar(20) | no | `draft` | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |
| `deleted_at` | timestamp | yes | | |

Indexes: (status,event_date)

#### `cleanup_event_participants`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `cleanup_event_id` | bigint unsigned | no | | FK → `cleanup_events` (on delete cascade) |
| `user_id` | bigint unsigned | no | | FK → `users` (on delete cascade) |
| `status` | varchar(20) | no | `registered` | |
| `registered_at` | datetime | no | | |
| `created_at` | timestamp | yes | | |
| `updated_at` | timestamp | yes | | |

Indexes: (user_id), unique (cleanup_event_id,user_id)

### Security

#### `audit_logs`

| Column | Type | Null | Default | Key / reference |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | | PK |
| `user_id` | bigint unsigned | yes | | FK → `users` (on delete set null) |
| `action` | varchar(50) | no | | |
| `entity_type` | varchar(100) | no | | |
| `entity_id` | bigint unsigned | yes | | |
| `old_values` | json | yes | | |
| `new_values` | json | yes | | |
| `ip_address` | varchar(45) | yes | | |
| `user_agent` | varchar(500) | yes | | |
| `created_at` | datetime | no | `CURRENT_TIMESTAMP` | |

Indexes: (action,created_at), (entity_type,entity_id), (user_id,created_at)
