# EcoCycle database relationships

How the 32 tables connect, as foreign keys and as Eloquent relationships.
Columns and constraints: [database-architecture.md](database-architecture.md).

## Entity–relationship diagram

Crow's-foot notation: `||` exactly one, `o|` zero or one, `|{` one or more, `o{` zero or more.
Only keys and a few defining columns are shown per table.

```mermaid
erDiagram
    users ||--o{ role_user : "has"
    roles ||--o{ role_user : "granted to"
    roles ||--o{ permission_role : "has"
    permissions ||--o{ permission_role : "granted to"
    users ||--o{ personal_access_tokens : "signs in with"

    users ||--o{ addresses : "owns"
    users ||--o{ waste_reports : "reports"
    users ||--o{ collection_requests : "books"
    users |o--o| collectors : "works as"
    users |o--o{ recycling_centers : "manages"
    users ||--o| waste_banks : "holds"
    users ||--o{ rewards : "earns"
    users ||--o{ reward_redemptions : "redeems"
    users ||--o{ waste_transactions : "generates"
    users ||--o{ user_notifications : "receives"
    users ||--o{ complaints : "files"
    users ||--o{ organization_users : "member of"
    users ||--o{ cleanup_event_participants : "joins"
    users |o--o{ audit_logs : "acts in"

    waste_categories ||--o{ waste_items : "contains"
    waste_categories |o--o{ waste_reports : "classifies"
    waste_categories |o--o{ smart_bins : "accepted by"
    waste_categories ||--o{ recycling_transactions : "processed as"
    waste_categories ||--o{ waste_transactions : "measured as"
    waste_items |o--o{ waste_transactions : "itemises"

    addresses ||--o{ collection_requests : "pickup at"
    addresses |o--o{ waste_reports : "located at"
    addresses |o--o{ smart_bins : "placed at"
    addresses |o--o{ recycling_centers : "located at"
    addresses |o--o{ organizations : "located at"

    collection_requests ||--o{ collections : "fulfilled by"
    collection_requests |o--o{ complaints : "subject of"
    collectors ||--o{ collections : "performs"
    vehicles |o--o{ collections : "used in"
    collectors ||--o{ collector_vehicle_assignments : "assigned"
    vehicles ||--o{ collector_vehicle_assignments : "assigned"
    collections ||--o{ waste_tracking : "tracked by"
    collections |o--o{ recycling_transactions : "delivered as"
    collections |o--o{ rewards : "earns"
    collections |o--o{ waste_bank_transactions : "credits"
    collections |o--o{ waste_transactions : "records"

    smart_bins ||--o{ smart_bin_readings : "fill levels"
    smart_bins ||--o{ smart_bin_overflow_events : overflows
    smart_bins ||--o{ smart_bin_maintenance_records : "maintained"
    smart_bins ||--o{ smart_bin_problem_reports : "problems"
    smart_bin_problem_reports |o--o{ smart_bin_maintenance_records : "fixed by"
    smart_bin_problem_reports ||--o{ smart_bin_problem_reporters : "residents (STEP 15)"
    users ||--o{ smart_bin_problem_reporters : reports
    smart_bins ||--o| smart_bin_fill_estimates : "estimate (not a reading)"
    smart_bins ||--o{ smart_bin_estimate_checks : "estimate vs reading"
    smart_bin_readings ||--o| smart_bin_estimate_checks : "checks"
    smart_bins ||--o| smart_bin_inspection_schedules : "inspected every N days"
    smart_bin_inspection_schedules ||--o{ smart_bin_inspections : "creates"
    collectors |o--o{ smart_bin_inspection_schedules : "assigned"
    smart_bin_inspections |o--o| smart_bin_readings : "saves"
    smart_bins ||--o{ smart_bin_alerts : "alerts (STEP 16)"
    smart_bin_alerts ||--o{ smart_bin_alert_deliveries : "sent once"
    users ||--o{ smart_bin_alert_preferences : "chooses"
    smart_bins ||--o{ smart_bin_collection_tasks : "emptying jobs"
    smart_bin_alerts |o--o{ smart_bin_collection_tasks : "creates"
    collectors |o--o{ smart_bin_collection_tasks : "does"
    collection_route_stops |o--o| smart_bin_collection_tasks : "bin stop"
    users |o--o{ smart_bin_readings : records
    recycling_centers ||--o{ recycling_transactions : "receives"
    recycling_centers ||--o{ recycling_center_materials : "accepts"
    recycling_centers ||--o{ recycling_center_hours : "opens"
    recycling_centers ||--o{ recycling_center_special_hours : "special dates"
    recycling_centers ||--o{ recycling_center_reviews : "reviewed in"
    users ||--o{ recycling_center_reviews : "writes"
    recycling_center_reviews ||--o{ recycling_center_review_reports : "reported in"
    recycling_transactions ||--o{ recycling_processing_logs : "history"
    users ||--o{ recycling_submissions : "submits"
    recycling_centers ||--o{ recycling_submissions : "receives"
    collection_requests |o--o| recycling_submissions : "pickup for"
    recycling_submissions ||--o{ recycling_submission_items : "materials"
    recycling_submissions ||--o{ recycling_submission_histories : "history"
    recycling_submission_items ||--o{ recycling_item_photos : "photos"
    recycling_item_photos ||--o| recycling_item_photo_analyses : "AI check"
    recycling_submission_items |o--o| recycling_transactions : "recorded as"
    recycling_submission_items |o--o| waste_transactions : "credited as"
    waste_categories ||--o{ material_grading_guides : "graded by"
    waste_categories ||--o{ recycling_center_materials : "accepted as"
    waste_banks ||--o{ waste_bank_transactions : "ledger"
    waste_banks ||--o{ waste_bank_deposits : "earns"
    recycling_submissions ||--o| waste_bank_deposits : "paid as"
    waste_bank_deposits ||--o{ waste_bank_deposit_items : "lines"
    material_prices |o--o{ waste_bank_deposit_items : "priced"
    waste_bank_deposits ||--o{ waste_bank_corrections : "corrected by"
    waste_bank_deposits |o--o{ rewards : "points"
    waste_banks ||--o{ waste_bank_adjustments : "adjusted by"
    waste_banks ||--o{ waste_bank_redemptions : "pays out"
    waste_bank_redemptions ||--o{ waste_bank_redemption_histories : "history"
    waste_banks ||--o{ waste_bank_statements : "monthly"
    waste_categories ||--o{ material_prices : "priced at"
    rewards |o--o| reward_redemptions : "pays for"

    organizations ||--o{ organization_users : "has members"
    organizations |o--o{ cleanup_events : "organises"
    cleanup_events ||--o{ cleanup_event_participants : "has"

    users {
        bigint id PK
        string email UK
        string phone UK
        string status
        datetime email_verified_at
    }
    roles {
        bigint id PK
        string slug UK
        int level
    }
    addresses {
        bigint id PK
        bigint user_id FK
        string division
        string district
        string upazila
        decimal latitude
        decimal longitude
    }
    waste_categories {
        bigint id PK
        string slug UK
        boolean is_recyclable
        boolean is_biodegradable
    }
    waste_items {
        bigint id PK
        bigint waste_category_id FK
        decimal estimated_price
    }
    collection_requests {
        bigint id PK
        string request_code UK
        bigint user_id FK
        bigint address_id FK
        date requested_date
        string status
    }
    collectors {
        bigint id PK
        bigint user_id FK "unique"
        string employee_code UK
    }
    vehicles {
        bigint id PK
        string vehicle_code UK
        string registration_number UK
    }
    vehicle_documents {
        bigint id PK
        bigint vehicle_id FK
        bigint renewed_by_id FK
        date expires_on
    }
    vehicle_maintenance_records {
        bigint id PK
        bigint vehicle_id FK
        string status
    }
    vehicle_fuel_logs {
        bigint id PK
        bigint vehicle_id FK
        bigint collector_id FK
        decimal total_cost
    }
    vehicle_usage_logs {
        bigint id PK
        bigint vehicle_id FK
        bigint collector_id FK
    }
    vehicle_document_reminders {
        bigint id PK
        bigint vehicle_document_id FK
        bigint user_id FK
        string stage
    }
    collections {
        bigint id PK
        bigint collection_request_id FK
        bigint collector_id FK
        bigint vehicle_id FK
        decimal actual_weight
    }
    recycling_centers {
        bigint id PK
        string center_code UK
        string registration_number UK
        bigint manager_id FK
        string verification_status
        string operating_status
    }
    recycling_transactions {
        bigint id PK
        bigint recycling_center_id FK
        bigint collection_id FK "unique"
        string source
        decimal received_weight
        decimal recycled_weight
    }
    recycling_center_reviews {
        bigint id PK
        bigint recycling_center_id FK
        bigint user_id FK
        tinyint rating
        string status
    }
    waste_banks {
        bigint id PK
        bigint user_id FK "unique"
        decimal current_balance
    }
    waste_bank_transactions {
        bigint id PK
        bigint waste_bank_id FK
        string direction
        decimal amount
        decimal balance_after
    }
    rewards {
        bigint id PK
        bigint user_id FK
        string transaction_type
        int points
    }
    smart_bins {
        bigint id PK
        string bin_code UK
        int current_fill_percentage
    }
    audit_logs {
        bigint id PK
        bigint user_id FK
        string entity_type
        bigint entity_id
        json old_values
        json new_values
    }
    vehicles ||--o{ vehicle_documents : "has papers"
    vehicle_documents |o--o| vehicle_documents : "renewed by"
    vehicles ||--o{ vehicle_maintenance_records : "is maintained"
    vehicles ||--o{ vehicle_fuel_logs : "is fuelled"
    vehicles ||--o{ vehicle_usage_logs : "makes trips"
    collectors |o--o{ vehicle_fuel_logs : logs
    collectors |o--o{ vehicle_usage_logs : drives
    vehicle_documents ||--o{ vehicle_document_reminders : "reminded"
    users ||--o{ vehicle_document_reminders : receives

    collection_routes ||--o{ collection_route_stops : "ordered stops"
    collection_requests |o--o{ collection_route_stops : "routed as"
    collections |o--o{ collection_route_stops : "run of"
    collectors |o--o{ collection_routes : drives
    vehicles |o--o{ collection_routes : "used on"
    route_templates |o--o{ collection_routes : "made from"
    route_templates ||--o{ route_template_areas : covers
    collection_routes ||--o| route_live_positions : "latest position"
```

## Eloquent relationships

`(N:M via table)` marks many-to-many relations with their pivot columns.

| Model | Relationship → target |
| --- | --- |
| **User** | `roles()` N:M Role via role_user · `addresses()` · `defaultAddress()` hasOne · `wasteReports()` · `collectionRequests()` · `collector()` hasOne · `managedRecyclingCenters()` · `wasteBank()` hasOne · `rewards()` · `rewardRedemptions()` · `wasteTransactions()` · `appNotifications()` (user_notifications) · `complaints()` · `organizations()` N:M via organization_users (role, joined_at) · `cleanupEvents()` N:M via cleanup_event_participants (status, registered_at) · `auditLogs()` |
| **Role** | `users()` N:M User · `permissions()` N:M Permission |
| **Permission** | `roles()` N:M Role |
| **Address** | `user()` · `collectionRequests()` · `wasteReports()` |
| **WasteCategory** | `wasteItems()` · `wasteReports()` · `smartBins()` · `recyclingTransactions()` · `wasteTransactions()` |
| **WasteItem** | `category()` · `wasteTransactions()` |
| **WasteReport** | `user()` · `address()` · `category()` |
| **CollectionRequest** | `user()` · `address()` (includes soft-deleted) · `collections()` · `complaints()` |
| **Collection** | `collectionRequest()` · `collector()` · `vehicle()` · `trackingEvents()` (WasteTracking, oldest first) · `recyclingTransactions()` · `rewards()` · `wasteTransactions()` |
| **Collector** | `user()` · `collections()` · `vehicleAssignments()` · `vehicles()` N:M via collector_vehicle_assignments · `currentVehicle()` helper |
| **Vehicle** | `collections()` · `assignments()` · `currentAssignment()` hasOne · `collectors()` N:M via collector_vehicle_assignments · `documents()` · `maintenanceRecords()` · `activeMaintenance()` hasOne · `fuelLogs()` · `usageLogs()` |
| **VehicleDocument** | `vehicle()` · `renewedBy()` (the newer document) · `creator()` · scope `current()` |
| **VehicleMaintenanceRecord** | `vehicle()` · `creator()` |
| **VehicleFuelLog** / **VehicleUsageLog** | `vehicle()` · `collector()` · `creator()` · scope `valid()` (not voided) |
| **CollectorVehicleAssignment** | `collector()` · `vehicle()` |
| **CollectionRoute** (STEP 13) | `stops()` (by position) · `timeSlot()` · `collector()` · `vehicle()` · `template()` · `creator()` · `assigner()` · `livePosition()` hasOne · scope `active()` |
| **CollectionRouteStop** | `route()` · `collectionRequest()` · `run()` (Collection) |
| **RouteTemplate** | `areas()` · `routes()` · `timeSlot()` · `preferredCollector()` · `preferredVehicle()` |
| **RouteTemplateArea** / **RouteLivePosition** | `template()` / `route()` |
| **WasteTracking** | `collection()` |
| **SmartBin** | `category()` · `creator()` · `readings()` · `overflowEvents()` · `openOverflow()` hasOne · `maintenanceRecords()` · `problemReports()` · `condition()` · scopes `needsEmptying()`, `condition()` |
| **SmartBinReading** | `smartBin()` · `recorder()` (append-only) |
| **SmartBin** (STEP 15) | `fillEstimate()` hasOne · `inspectionSchedule()` hasOne · `inspections()` · `dueInspections()` · `openProblems()` · `freshness()` · `inService()` · scopes `publicBins()`, `freshness()` |
| **SmartBinProblemReport** (STEP 15) | `reporters()` · `reviewer()` · `confirmedReading()` · `awaitingReview()` · `reviewLabel()` |
| **SmartBinProblemReporter** / **SmartBinFillEstimate** / **SmartBinEstimateCheck** / **SmartBinInspectionSchedule** / **SmartBinInspection** (STEP 15) | `smartBin()` · `problem()` / `user()` · `reading()` · `collector()` / `inspections()` · `schedule()` · `inspector()` · `problemReport()` · `maintenanceRecord()` |
| **SmartBinOverflowEvent** / **SmartBinMaintenanceRecord** / **SmartBinProblemReport** (STEP 14) | `smartBin()` · people (`reporter()`, `resolver()`, `assignee()`, `creator()`) · `problemReport()` / `maintenance()` |
| **RecyclingCenter** | `address()` (legacy link, never shown) · `manager()` (User) · `verifier()` · `recyclingTransactions()` · `materials()` · `hours()` · `specialHours()` · `reviews()` · `publishedReviews()` (STEP 17) |
| **RecyclingTransaction** | `recyclingCenter()` · `collection()` · `category()` · `logs()` (RecyclingProcessingLog, append-only) · `receiver()` (User) |
| **RecyclingCenterReview** | `center()` · `user()` · `replier()` · `reports()` (RecyclingCenterReviewReport) |
| **RecyclingSubmission** | `user()` · `center()` · `collectionRequest()` · `address()` · `timeSlot()` · `items()` · `histories()` (append-only) · `receiver()` (STEP 18) |
| **RecyclingSubmissionItem** | `submission()` · `category()` · `item()` · `originalCategory()` · `originalItem()` · `photos()` · `grader()` · `recyclingTransaction()` · `wasteTransaction()` |
| **RecyclingItemPhoto** | `item()` · `analysis()` (RecyclingItemPhotoAnalysis) |
| **RecyclingCenterMaterial** | `center()` · `category()` · `item()` (null = the whole category) |
| **WasteBank** | `user()` · `transactions()` (newest first) · `deposits()` · `redemptions()` · `statements()` · `available()` · `isFrozen()` |
| **WasteBankTransaction** | `wasteBank()` · `collection()` · `reversed()` · `reversal()` · `creator()` |
| **MaterialPrice** | `category()` · `item()` · `center()` · `creator()` · `approver()` · `depositItems()` · scopes `sameScope`, `validOn` |
| **WasteBankDeposit** | `bank()` · `submission()` · `center()` · `items()` · `corrections()` · `transaction()` · `reviewer()` |
| **WasteBankRedemption** | `bank()` · `center()` · `histories()` · `approver()` · `payer()` · `transaction()` (receiver details hidden, encrypted) |
| **Reward** | `user()` · `collection()` · `redemption()` hasOne |
| **RewardRedemption** | `user()` · `reward()` (its debit) |
| **WasteTransaction** | `user()` · `category()` · `item()` · `collection()` |
| **Notification** | `user()` |
| **Complaint** | `user()` · `collectionRequest()` |
| **Organization** | `address()` · `cleanupEvents()` · `members()` N:M User via organization_users |
| **CleanupEvent** | `organization()` · `participants()` N:M User via cleanup_event_participants |
| **AuditLog** | `user()` |

Every unmarked relationship is `belongsTo` on the side holding the foreign key and `hasMany` on the other.

## Query scopes and helpers

| Model | Scopes / helpers |
| --- | --- |
| Address | `default()`, `inDistrict($district)`, `formatted` (one-line address) |
| WasteCategory | `active()`, `recyclable()` |
| WasteItem | `active()` |
| WasteReport | `status($enum)` |
| CollectionRequest | `status($enum)`, `open()`; `request_code` generated on create (`CR-YYYYMMDD-XXXXXX`) |
| Collection | `status($enum)` |
| Collector / Vehicle | `available()` |
| CollectorVehicleAssignment | `current()` |
| SmartBin | `needsEmptying($threshold = 80)`, `recordReading(...)`, `publicBins()` and `freshness(BinFreshness)` (STEP 15), `alerts()`, `openAlerts()`, `activeTask()` (STEP 16) |
| SmartBinAlert (STEP 16) | `unresolved()`, `openKey(bin, type)` · `smartBin()` · `acknowledger()` · `resolver()` |
| SmartBinCollectionTask (STEP 16) | `smartBin()` · `alert()` · `collector()` · `vehicle()` · `timeSlot()` · `routeStop()` · `creator()` · `approver()` |
| CollectionRouteStop (STEP 16) | `smartBin()` · `binTask()` · `isBin()` |
| RecyclingCenter / Organization | `active()`; RecyclingCenter also `publicVisible()` (active + verified) and `isPublic()` |
| RecyclingTransaction | `between($from, $to)`, `recoveryRate()` |
| Reward | `approved()`, `credits()`, `debits()` |
| Notification | `unread()`, `markAsRead()`, `isRead()` |
| Complaint | `open()` |
| CleanupEvent | `upcoming()`, `hasCapacity()` |
| WasteTransaction | `forUser($user)` |
| AuditLog | `forEntity($model)`, `AuditLog::record(...)` |
| User | `rewardPointsBalance()` (from the ledger) |

## Services that write related records together

| Service | Method | Writes, in one transaction |
| --- | --- | --- |
| `WasteBankService` | `deposit`, `withdraw`, `accountFor`, `entry`, `reverse`, `hold`, `release`, `payHeld`, `freeze` | ledger row + cached balances and holds (account row locked) |
| `WasteBank\DepositService` | `createFor`, `recalculate`, `approve`, `corrected` | deposit + lines + one ledger entry + one points award; corrections (one entry each) |
| `WasteBank\RedemptionService` | `request`, `approve`, `payCash`, `payTransfer`, `cancel`, `reject`, `expireDue` | payout + hold, or hold release + one withdrawal, + history |
| `WasteBank\StatementService` | `generate` | statement row + private PDF, once per account and month |
| `RewardService` | `award`, `redeem` | credit row; or debit row + redemption (user row locked) |
| `CollectionAgentService` | `assignVehicle` | closes open assignments of the collector and vehicle, opens a new one |
