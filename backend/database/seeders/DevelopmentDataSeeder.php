<?php

namespace Database\Seeders;

use App\Enums\AddressType;
use App\Enums\BinAlertStatus;
use App\Enums\BinAlertType;
use App\Enums\BinMaintenanceType;
use App\Enums\BinProblemSource;
use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Enums\BinReadingSource;
use App\Enums\BinType;
use App\Enums\CenterOperatingStatus;
use App\Enums\CenterVerificationStatus;
use App\Enums\CleanupEventStatus;
use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\CollectorAvailability;
use App\Enums\ComplaintPriority;
use App\Enums\ComplaintStatus;
use App\Enums\InspectionResult;
use App\Enums\InspectionStatus;
use App\Enums\MaintenanceStatus;
use App\Enums\MaintenanceType;
use App\Enums\MaterialApproval;
use App\Enums\NotificationType;
use App\Enums\OrganizationMemberRole;
use App\Enums\OrganizationType;
use App\Enums\OverflowCause;
use App\Enums\ParticipantStatus;
use App\Enums\ProcessingStatus;
use App\Enums\RecordStatus;
use App\Enums\RecyclingSource;
use App\Enums\ReviewStatus;
use App\Enums\RewardType;
use App\Enums\RouteStatus;
use App\Enums\RouteStopStatus;
use App\Enums\SmartBinStatus;
use App\Enums\SubmissionStatus;
use App\Enums\TimeSlot;
use App\Enums\TrackingStatus;
use App\Enums\UsagePurpose;
use App\Enums\VehicleDocumentType;
use App\Enums\VehicleEnergyType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Enums\VerificationStatus;
use App\Enums\WasteReportStatus;
use App\Enums\WasteTransactionType;
use App\Enums\WasteUnit;
use App\Models\Address;
use App\Models\CleanupEvent;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\Collector;
use App\Models\Complaint;
use App\Models\MaterialGradingGuide;
use App\Models\MaterialPrice;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\PickupTimeSlot;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterHour;
use App\Models\RecyclingCenterMaterial;
use App\Models\RecyclingCenterReview;
use App\Models\RecyclingCenterSpecialHour;
use App\Models\RecyclingProcessingLog;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionHistory;
use App\Models\RecyclingSubmissionItem;
use App\Models\RecyclingTransaction;
use App\Models\Reward;
use App\Models\RouteTemplate;
use App\Models\SmartBin;
use App\Models\SmartBinAlert;
use App\Models\SmartBinInspection;
use App\Models\SmartBinInspectionSchedule;
use App\Models\SmartBinMaintenanceRecord;
use App\Models\SmartBinOverflowEvent;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinProblemReporter;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleFuelLog;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleUsageLog;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankTransaction;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Models\WasteReport;
use App\Models\WasteTransaction;
use App\Services\CollectionAgentService;
use App\Services\RewardService;
use App\Services\Routing\RouteTimingService;
use App\Services\SmartBins\Alerts\BinAlertNotifier;
use App\Services\SmartBins\Alerts\BinAlertService;
use App\Services\SmartBins\Estimation\FillEstimateService;
use App\Services\SmartBins\SmartBinReadingService;
use App\Services\VehicleLogService;
use App\Services\WasteBank\DepositService;
use App\Services\WasteBank\MaterialPriceService;
use App\Services\WasteBank\RedemptionService;
use App\Services\WasteBank\WasteBankNotifier;
use App\Services\WasteBankService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * LOCAL ONLY: a realistic slice of EcoCycle built around the development
 * accounts. Every block is keyed on a natural identifier (codes, registration
 * numbers, titles) so re-running updates instead of duplicating, and ledger
 * entries (rewards, bank deposits) are written only if missing.
 */
class DevelopmentDataSeeder extends Seeder
{
    public function __construct(
        private readonly CollectionAgentService $agents,
        private readonly RewardService $rewards,
        private readonly WasteBankService $banks,
    ) {}

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('DevelopmentDataSeeder only runs when APP_ENV=local; skipped.');

            return;
        }

        $users = User::whereIn('email', array_keys(DevelopmentUserSeeder::ACCOUNTS))->get()->keyBy('email');

        if ($users->count() < count(DevelopmentUserSeeder::ACCOUNTS)) {
            $this->command?->warn('Run DevelopmentUserSeeder first; development data skipped.');

            return;
        }

        $categories = WasteCategory::pluck('id', 'slug');

        // STEP 16: seeding opens sample alerts and tasks, but never sends notifications or emails
        // (this seeder runs on every container start).
        BinAlertNotifier::quietly(fn () => Model::unguarded(fn () => DB::transaction(function () use ($users, $categories) {
            $addresses = $this->addresses($users);
            $collectors = $this->collectorsAndVehicles($users);
            $this->vehicleRecords($users['admin@ecocycle.test']);
            $centers = $this->recyclingCenters($users['manager@ecocycle.test'], $users['admin@ecocycle.test']);
            $this->smartBins($categories, $users['admin@ecocycle.test'], $users['agent@ecocycle.test']);
            $this->binMonitoring($categories, $users);
            $this->collections($users, $addresses, $collectors, $centers, $categories);
            $this->recyclingCenterExtras($users, $centers, $categories);
            $this->recyclingSubmissions($users, $centers, $categories);
            $this->routes($users, $collectors, $centers, $categories);
            $this->community($users);
            $this->reportsAndComplaints($users, $categories);
        })));
        BinAlertNotifier::quietly(fn () => Model::unguarded(fn () => $this->binAlerts($categories, $users)));
        // STEP 19: sample prices, a deposit and payouts, through the services and without messages.
        WasteBankNotifier::quietly(fn () => $this->wasteBank($users, $categories));

        $this->command?->info('Development data ready.');
    }

    /** @return array<string, Address> keyed by email */
    private function addresses(SupportCollection $users): array
    {
        $rows = [
            // City neighbourhoods are not upazilas: they go in `area`, upazila stays empty.
            'resident@ecocycle.test' => ['Dhaka', 'Dhaka', null, 'Dhanmondi', 'House 12, Road 27', '1209', 23.7461, 90.3742],
            'resident2@ecocycle.test' => ['Dhaka', 'Dhaka', null, 'Mirpur Section 10', 'House 5, Lane 3', '1216', 23.8069, 90.3687],
            'resident3@ecocycle.test' => ['Chattogram', 'Chattogram', null, 'Panchlaish', 'House 9, Road 2', '4203', 22.3634, 91.8195],
        ];

        $out = [];
        foreach ($rows as $email => [$division, $district, $upazila, $area, $street, $postcode, $lat, $lng]) {
            $out[$email] = Address::updateOrCreate(
                ['user_id' => $users[$email]->id, 'street_address' => $street],
                ['address_type' => AddressType::Home, 'division' => $division, 'district' => $district, 'upazila' => $upazila,
                    'area' => $area, 'postal_code' => $postcode, 'latitude' => $lat, 'longitude' => $lng, 'is_default' => true],
            );
        }

        return $out;
    }

    /** @return array<int, Collector> */
    private function collectorsAndVehicles(SupportCollection $users): array
    {
        $vehicles = [];
        foreach ([
            ['VEH-0001', 'DHAKA METRO-TA 11-0001', VehicleType::Truck, 5000, ['brand' => 'Tata', 'model' => 'LPT 1109', 'manufacture_year' => 2019, 'colour' => 'Green', 'energy_type' => VehicleEnergyType::Diesel, 'volume_capacity_m3' => 12]],
            ['VEH-0002', 'DHAKA METRO-NA 12-0002', VehicleType::Van, 1500, ['brand' => 'Toyota', 'model' => 'HiAce', 'manufacture_year' => 2017, 'colour' => 'White', 'energy_type' => VehicleEnergyType::Petrol, 'volume_capacity_m3' => 6]],
            ['VEH-0003', 'DHAKA METRO-MA 13-0003', VehicleType::RickshawVan, 300, ['brand' => 'Local', 'model' => 'Cargo rickshaw van', 'colour' => 'Blue', 'energy_type' => VehicleEnergyType::Manual]],
            ['VEH-0004', 'CHATTA METRO-TA 14-0004', VehicleType::Pickup, 1500, ['brand' => 'Mahindra', 'model' => 'Bolero Pik-Up', 'manufacture_year' => 2020, 'colour' => 'Silver', 'energy_type' => VehicleEnergyType::Diesel, 'volume_capacity_m3' => 4]],
        ] as [$code, $plate, $type, $capacity, $details]) {
            // firstOrCreate (STEP 12): a restart must not reset the status or details staff changed.
            $vehicle = Vehicle::withTrashed()->firstOrCreate(['vehicle_code' => $code], [
                'registration_number' => $plate, 'vehicle_type' => $type, 'capacity' => $capacity,
                'current_status' => VehicleStatus::Available,
            ] + $details);
            // Older databases: fill only the STEP 12 details that are still empty.
            foreach ($details as $key => $value) {
                if ($vehicle->{$key} === null) {
                    $vehicle->{$key} = $value;
                }
            }
            $vehicle->save();
            $vehicles[] = $vehicle;
        }

        $collectors = [];
        foreach (['agent@ecocycle.test' => 'EMP-0001', 'agent2@ecocycle.test' => 'EMP-0002'] as $i => $code) {
            // firstOrCreate (STEP 11): re-seeding on every container start must not reset a
            // collector's availability or verification that staff changed since.
            $collector = Collector::firstOrCreate(['user_id' => $users[$i]->id], [
                'employee_code' => $code,
                'service_area' => $i === 'agent@ecocycle.test' ? 'Dhanmondi' : 'Mirpur',
                'availability_status' => CollectorAvailability::Available,
                'verification_status' => VerificationStatus::Verified,
                'joining_date' => '2025-03-01',
            ]);

            if (! $collector->vehicleAssignments()->whereNull('released_at')->exists()) {
                $this->agents->assignVehicle($collector, $vehicles[count($collectors)], 'Initial assignment');
            }

            $collectors[] = $collector;
        }

        return $collectors;
    }

    /**
     * STEP 12 sample records: documents (VEH-0002's insurance expires soon, VEH-0004's has
     * expired; no sample collector drives VEH-0004), maintenance, fuel and trips with odometer
     * readings that give a real cost per km. firstOrCreate, so restarts add nothing twice.
     */
    private function vehicleRecords(User $admin): void
    {
        $tz = config('ecocycle.collection.timezone');
        $today = now($tz)->startOfDay();
        $v = Vehicle::withTrashed()->whereIn('vehicle_code', ['VEH-0001', 'VEH-0002', 'VEH-0003', 'VEH-0004'])->get()->keyBy('vehicle_code');
        if ($v->count() < 4) {
            return;
        }
        $day = fn (int $offset, int $hour = 9) => $today->copy()->addDays($offset)->setTime($hour, 0)->utc(); // stored in UTC

        // Documents: [vehicle, type, number, starts (days), expires (days or null), cost]
        foreach ([
            ['VEH-0001', VehicleDocumentType::Registration, 'REG-11-0001', -400, 330, 9500],
            ['VEH-0001', VehicleDocumentType::Insurance, 'INS-TA-55120', -120, 245, 18000],
            ['VEH-0001', VehicleDocumentType::Fitness, 'FIT-11-0001', -200, 165, 3500],
            ['VEH-0002', VehicleDocumentType::Registration, 'REG-12-0002', -300, 430, 7500],
            ['VEH-0002', VehicleDocumentType::Insurance, 'INS-NA-30418', -345, 20, 12000],
            ['VEH-0003', VehicleDocumentType::Registration, 'CC-RV-0003', -500, null, 1200],
            ['VEH-0004', VehicleDocumentType::Registration, 'REG-14-0004', -200, 530, 8000],
            ['VEH-0004', VehicleDocumentType::Insurance, 'INS-CTG-7781', -375, -10, 14000],
        ] as [$code, $type, $number, $starts, $expires, $cost]) {
            VehicleDocument::firstOrCreate(['vehicle_id' => $v[$code]->id, 'type' => $type, 'document_number' => $number], [
                'issuer' => $type === VehicleDocumentType::Insurance ? 'Green Delta Insurance' : 'BRTA',
                'starts_on' => $today->copy()->addDays($starts)->toDateString(),
                'expires_on' => $expires === null ? null : $today->copy()->addDays($expires)->toDateString(),
                'cost' => $cost, 'created_by' => $admin->id,
            ]);
        }

        // Maintenance
        foreach ([
            ['VEH-0001', MaintenanceType::Service, 'Engine oil and filter service', MaintenanceStatus::Completed, -20, 4500, 70, 51000, 45400],
            ['VEH-0002', MaintenanceType::Tyre, 'Two new rear tyres', MaintenanceStatus::Completed, -10, 6000, null, null, 88500],
            ['VEH-0004', MaintenanceType::Inspection, 'Brake inspection', MaintenanceStatus::Scheduled, 5, null, null, null, null],
        ] as [$code, $type, $title, $status, $offset, $cost, $nextDays, $nextKm, $odometer]) {
            $done = $status === MaintenanceStatus::Completed;
            VehicleMaintenanceRecord::firstOrCreate(['vehicle_id' => $v[$code]->id, 'title' => $title], [
                'type' => $type, 'status' => $status, 'workshop' => 'Tejgaon Auto Works',
                'scheduled_for' => $day($offset)->toDateString(),
                'started_at' => $done ? $day($offset, 9) : null, 'completed_at' => $done ? $day($offset, 16) : null,
                'cost' => $cost, 'odometer_km' => $odometer,
                'next_due_on' => $nextDays ? $today->copy()->addDays($nextDays)->toDateString() : null, 'next_due_km' => $nextKm,
                'created_by' => $admin->id,
            ]);
        }

        // Fuel: [vehicle, days ago, litres, price, odometer, full tank]
        foreach ([
            ['VEH-0001', -25, 60, 114, 45200, true], ['VEH-0001', -15, 55, 114, 45620, true], ['VEH-0001', -5, 58, 114, 46050, true],
            ['VEH-0002', -22, 40, 125, 88100, true], ['VEH-0002', -12, 38, 125, 88420, true], ['VEH-0002', -3, 20, 125, 88700, false],
            ['VEH-0004', -18, 45, 114, 30500, true], ['VEH-0004', -8, 42, 114, 30880, true],
        ] as [$code, $offset, $qty, $price, $km, $full]) {
            $vehicle = $v[$code];
            VehicleFuelLog::firstOrCreate(['vehicle_id' => $vehicle->id, 'odometer_km' => $km], [
                'collector_id' => $vehicle->currentAssignment()->value('collector_id'),
                'filled_at' => $day($offset, 8), 'energy_type' => $vehicle->energy_type, 'unit' => $vehicle->energy_type?->unit(),
                'quantity' => $qty, 'unit_price' => $price, 'total_cost' => round($qty * $price, 2), 'is_full_tank' => $full,
                'station' => 'Meghna Filling Station', 'created_by' => $admin->id,
            ]);
        }

        // Trips: [vehicle, days ago, start km, end km] (VEH-0003 is manual: no odometer)
        foreach ([
            ['VEH-0001', -14, 45625, 45710], ['VEH-0001', -6, 45980, 46040],
            ['VEH-0002', -11, 88425, 88480], ['VEH-0004', -7, 30885, 30950], ['VEH-0003', -2, null, null],
        ] as [$code, $offset, $start, $end]) {
            $vehicle = $v[$code];
            VehicleUsageLog::firstOrCreate(['vehicle_id' => $vehicle->id, 'started_at' => $day($offset, 10)], [
                'collector_id' => $vehicle->currentAssignment()->value('collector_id'),
                'ended_at' => $day($offset, 15), 'start_odometer_km' => $start, 'end_odometer_km' => $end,
                'purpose' => UsagePurpose::Collection, 'notes' => 'Morning collection round', 'created_by' => $admin->id,
            ]);
        }

        // vehicles.odometer_km = highest valid reading.
        $logs = app(VehicleLogService::class);
        foreach ($v as $vehicle) {
            $logs->refreshOdometer($vehicle);
        }
    }

    /**
     * STEP 17: the sample centers keep their own location (no profile address is created or
     * changed; an older database keeps its address_id link). firstOrCreate, so a restart never
     * resets what an admin or the manager changed. RC-DEV-0004 is a manager's application that
     * stays hidden until an admin verifies or rejects it.
     *
     * @return array<int, RecyclingCenter>
     */
    private function recyclingCenters(User $manager, User $admin): array
    {
        $tz = config('ecocycle.recycling_centers.timezone');
        $today = now($tz)->startOfDay();
        $centers = [];
        foreach ([
            // reg, name, division, district, upazila, area, street, lat, lng, daily kg, storage kg, license expires (days), description
            ['RC-DEV-0001', 'Tejgaon Green Recycling Centre', 'Dhaka', 'Dhaka', null, 'Tejgaon I/A', 'Plot 18, Tejgaon I/A', 23.7639, 90.3925, 10000, 2500, 300, 'Plastic, paper and metal from Dhaka pickups. Bring sorted, dry material.'],
            ['RC-DEV-0002', 'Gazipur Circular Materials', 'Dhaka', 'Gazipur', 'Gazipur Sadar', 'Tongi', 'Kalmeshwar Road 4', 23.8915, 90.4023, 5000, 400, 180, 'Plastic, glass and paper. Small storage yard: call before large deliveries.'],
            ['RC-DEV-0003', 'Chattogram Port Recyclers', 'Chattogram', 'Chattogram', null, 'Agrabad', 'Agrabad C/A, Lane 6', 22.3263, 91.8123, 8000, null, 20, 'Metal and e-waste. Night shift for port deliveries.'],
        ] as $i => [$reg, $name, $division, $district, $upazila, $area, $street, $lat, $lng, $capacity, $storage, $licenseDays, $description]) {
            $center = RecyclingCenter::withTrashed()->firstOrCreate(['registration_number' => $reg], [
                'name' => $name, 'description' => $description, 'manager_id' => $i === 0 ? $manager->id : null,
                'division' => $division, 'district' => $district, 'upazila' => $upazila, 'area' => $area, 'street_address' => $street,
                'contact_person' => 'Centre Desk', 'phone' => '+880170000'.(1000 + $i), 'email' => 'centre'.($i + 1).'@ecocycle.test',
                'latitude' => $lat, 'longitude' => $lng, 'processing_capacity' => $capacity, 'storage_capacity_kg' => $storage,
                'license_number' => 'DoE-RC-'.(2400 + $i), 'license_expires_on' => $today->copy()->addDays($licenseDays)->toDateString(),
                'status' => RecordStatus::Active, 'operating_status' => CenterOperatingStatus::Open,
                'verification_status' => CenterVerificationStatus::Verified, 'verified_at' => now(), 'verified_by' => $admin->id,
                'created_by' => $admin->id,
            ]);
            $this->fillCenterGaps($center, ['center_code' => sprintf('RC-%04d', $center->id), 'storage_capacity_kg' => $storage, 'description' => $description,
                'license_number' => 'DoE-RC-'.(2400 + $i), 'license_expires_on' => $today->copy()->addDays($licenseDays)->toDateString()]);
            $centers[] = $center;
        }

        // A manager's application waiting for an admin (hidden from residents).
        $pending = RecyclingCenter::withTrashed()->firstOrCreate(['registration_number' => 'RC-DEV-0004'], [
            'name' => 'Narayanganj Plastic Works', 'description' => 'New plastic recycling line (application).',
            'manager_id' => $manager->id, 'division' => 'Dhaka', 'district' => 'Narayanganj', 'upazila' => 'Narayanganj Sadar',
            'area' => 'Chashara', 'street_address' => 'BSCIC Road 2', 'latitude' => 23.6238, 'longitude' => 90.4996,
            'contact_person' => 'Centre Desk', 'phone' => '+8801700001004', 'email' => 'centre4@ecocycle.test',
            'processing_capacity' => 3000, 'storage_capacity_kg' => 1500, 'license_number' => 'DoE-RC-2410',
            'license_expires_on' => $today->copy()->addYear()->toDateString(),
            'status' => RecordStatus::Active, 'operating_status' => CenterOperatingStatus::Open,
            'verification_status' => CenterVerificationStatus::Pending, 'created_by' => $manager->id,
        ]);
        $this->fillCenterGaps($pending, ['center_code' => sprintf('RC-%04d', $pending->id)]);

        return $centers;
    }

    /** Fill only empty columns (older databases); never overwrite what staff changed. */
    private function fillCenterGaps(RecyclingCenter $center, array $values): void
    {
        foreach ($values as $key => $value) {
            if ($center->{$key} === null && $value !== null) {
                $center->{$key} = $value;
            }
        }
        if ($center->isDirty()) {
            $center->save();
        }
    }

    /**
     * STEP 17 sample hours, special dates, materials, records and reviews. Each part is added
     * only to a center that has none yet (or firstOrCreate on a natural key), so restarts never
     * duplicate or reset anything. Nothing here sends a notification.
     *
     * @param  array<int, RecyclingCenter>  $centers
     */
    private function recyclingCenterExtras(SupportCollection $users, array $centers, SupportCollection $categories): void
    {
        $tz = config('ecocycle.recycling_centers.timezone');
        $today = now($tz)->startOfDay();
        $admin = $users['admin@ecocycle.test'];
        $manager = $users['manager@ecocycle.test'];
        [$tejgaon, $gazipur, $port] = $centers;

        // Weekly hours (ISO weekday 1 = Monday … 7 = Sunday).
        $weekly = [
            // Tejgaon: Saturday to Thursday 08:00–18:00, closed on Friday.
            $tejgaon->id => array_map(fn ($d) => [$d, '08:00', '18:00'], [1, 2, 3, 4, 6, 7]),
            // Gazipur: every day 09:00–13:00 and 14:00–17:00 (two periods, lunch break).
            $gazipur->id => array_merge(...array_map(fn ($d) => [[$d, '09:00', '13:00'], [$d, '14:00', '17:00']], range(1, 7))),
            // Port: night shift past midnight, Monday to Saturday 20:00–02:00.
            $port->id => array_map(fn ($d) => [$d, '20:00', '02:00'], [1, 2, 3, 4, 5, 6]),
        ];
        foreach ($centers as $center) {
            if (! RecyclingCenterHour::where('recycling_center_id', $center->id)->exists()) {
                foreach ($weekly[$center->id] as [$day, $opens, $closes]) {
                    RecyclingCenterHour::create(['recycling_center_id' => $center->id, 'weekday' => $day, 'opens_at' => $opens, 'closes_at' => $closes]);
                }
            }
        }
        if (! RecyclingCenterSpecialHour::where('recycling_center_id', $tejgaon->id)->exists()) {
            RecyclingCenterSpecialHour::create(['recycling_center_id' => $tejgaon->id, 'date' => $today->copy()->addDays(7)->toDateString(),
                'is_closed' => true, 'reason' => 'Yearly machine maintenance']);
            RecyclingCenterSpecialHour::create(['recycling_center_id' => $tejgaon->id, 'date' => $today->copy()->addDays(10)->toDateString(),
                'is_closed' => false, 'opens_at' => '10:00', 'closes_at' => '14:00', 'reason' => 'Short day (staff training)']);
        }

        // Materials: whole categories, one excluded item, and an e-waste row approved by an admin
        // plus a hazardous row still waiting for one.
        $materials = [
            $tejgaon->id => [['plastic', MaterialApproval::Approved, 'Washed and dry'], ['paper', MaterialApproval::Approved, 'Dry, no food stains'], ['metal', MaterialApproval::Approved, null]],
            $gazipur->id => [['plastic', MaterialApproval::Approved, null], ['glass', MaterialApproval::Approved, 'Unbroken bottles and jars'], ['paper', MaterialApproval::Approved, null]],
            $port->id => [['metal', MaterialApproval::Approved, null], ['e-waste', MaterialApproval::Approved, 'Batteries removed'], ['hazardous', MaterialApproval::Pending, 'Sealed containers only']],
        ];
        foreach ($centers as $center) {
            if (RecyclingCenterMaterial::where('recycling_center_id', $center->id)->exists()) {
                continue;
            }
            foreach ($materials[$center->id] as [$slug, $approval, $note]) {
                if (! isset($categories[$slug])) {
                    continue;
                }
                $approved = $approval === MaterialApproval::Approved && in_array($slug, ['e-waste', 'hazardous'], true);
                RecyclingCenterMaterial::create(['recycling_center_id' => $center->id, 'waste_category_id' => $categories[$slug],
                    'waste_item_id' => null, 'item_key' => 0, 'is_excluded' => false, 'condition_note' => $note, 'active' => true,
                    'max_kg' => $slug === 'e-waste' ? 200 : null, 'approval_status' => $approval,
                    'approved_by' => $approved ? $admin->id : null, 'approved_at' => $approved ? now() : null]);
            }
            if ($center->is($tejgaon) && isset($categories['plastic'])
                && ($item = WasteItem::where('waste_category_id', $categories['plastic'])->orderBy('id')->first())) {
                RecyclingCenterMaterial::create(['recycling_center_id' => $center->id, 'waste_category_id' => $categories['plastic'],
                    'waste_item_id' => $item->id, 'item_key' => $item->id, 'is_excluded' => true, 'active' => true,
                    'condition_note' => 'Not accepted here', 'approval_status' => MaterialApproval::Approved]);
            }
        }

        // Direct deliveries (no pickup) still in storage: Tejgaon low, Gazipur over the 80 % warning.
        foreach ([
            // center, supplier note, category, kg, status, hours ago
            [$tejgaon, 'Sample: Karwan Bazar traders', 'plastic', 120, ProcessingStatus::Received, 2],
            [$tejgaon, 'Sample: Farmgate print shop', 'paper', 80, ProcessingStatus::Sorting, 26],
            [$gazipur, 'Sample: Tongi bottle collectors', 'glass', 330, ProcessingStatus::Processing, 30],
        ] as [$center, $supplier, $slug, $kg, $status, $hoursAgo]) {
            if (! isset($categories[$slug])) {
                continue;
            }
            $tx = RecyclingTransaction::firstOrCreate(['recycling_center_id' => $center->id, 'supplier_note' => $supplier], [
                'collection_id' => null, 'source' => RecyclingSource::Direct, 'waste_category_id' => $categories[$slug],
                'received_weight' => $kg, 'processing_status' => $status, 'received_by' => $manager->id,
                'transaction_date' => now()->subHours($hoursAgo), 'notes' => 'Sample delivery (development data).',
            ]);
            if ($tx->wasRecentlyCreated) {
                $steps = [ProcessingStatus::Received, ProcessingStatus::Sorting, ProcessingStatus::Processing];
                $old = null;
                foreach (array_slice($steps, 0, array_search($status, $steps, true) + 1) as $step) {
                    RecyclingProcessingLog::create(['recycling_transaction_id' => $tx->id, 'old_status' => $old?->value, 'new_status' => $step->value,
                        'note' => $old ? null : 'Received at the gate', 'changed_by' => $manager->id]);
                    $old = $step;
                }
            }
        }

        // Reviews from residents whose pickups Tejgaon received; one has the manager's reply.
        foreach ([
            ['resident@ecocycle.test', 5, 'Quick and tidy. The collector dropped everything off the same day.', 'Thank you! See you next pickup.'],
            ['resident2@ecocycle.test', 4, 'Good service, the metal pickup took a little longer than planned.', null],
        ] as [$email, $rating, $comment, $reply]) {
            $tx = RecyclingTransaction::where('recycling_center_id', $tejgaon->id)
                ->whereHas('collection.collectionRequest', fn ($q) => $q->where('user_id', $users[$email]->id))->first();
            if (! $tx) {
                continue;
            }
            RecyclingCenterReview::firstOrCreate(['recycling_center_id' => $tejgaon->id, 'user_id' => $users[$email]->id], [
                'recycling_transaction_id' => $tx->id, 'collection_id' => $tx->collection_id, 'rating' => $rating, 'comment' => $comment,
                'status' => ReviewStatus::Published, 'reply' => $reply, 'replied_by' => $reply ? $manager->id : null,
                'replied_at' => $reply ? now() : null,
            ]);
        }
    }

    /**
     * STEP 18 sample: grading guides and recycling submissions in several states (submitted,
     * accepted, completed with records and ledger rows, rejected). Fixed codes with firstOrCreate,
     * so restarts add nothing twice; rows are written directly, so seeding sends no messages.
     * No AI results are seeded: the photo check and grade suggestions only come from the models.
     *
     * @param  array<int, RecyclingCenter>  $centers
     */
    private function recyclingSubmissions(SupportCollection $users, array $centers, SupportCollection $categories): void
    {
        $guides = [
            'plastic' => ['A' => 'Clean, dry bottles and containers, sorted by type, caps off.', 'B' => 'Mostly clean; a little food or a few mixed plastics.', 'C' => 'Dirty or mixed with paper or metal: needs washing or sorting.', 'rejected' => 'Burnt, oily, or not plastic at all.'],
            'paper' => ['A' => 'Dry, flat, sorted paper and cardboard.', 'B' => 'A little dirt or a few greasy pieces.', 'C' => 'Damp, crumpled or mixed with plastic: needs sorting.', 'rejected' => 'Wet through, food-soaked or mouldy.'],
            'metal' => ['A' => 'Clean cans and scrap, sorted (aluminium apart from steel).', 'B' => 'Some labels or food left on.', 'C' => 'Mixed with other waste or rusty: needs sorting.', 'rejected' => 'Sealed pressure cans or hazardous containers.'],
            'glass' => ['A' => 'Clean bottles and jars, no lids.', 'B' => 'Some labels or lids left on.', 'C' => 'Dirty or mixed colours: needs cleaning or sorting.', 'rejected' => 'Window glass, mirrors, ceramics or light bulbs.'],
        ];
        $admin = $users['admin@ecocycle.test'];
        foreach ($guides as $slug => $grades) {
            if (! isset($categories[$slug])) {
                continue;
            }
            foreach ($grades as $grade => $text) {
                MaterialGradingGuide::firstOrCreate(['waste_category_id' => $categories[$slug], 'item_key' => 0, 'grade' => $grade],
                    ['waste_item_id' => null, 'description' => $text, 'active' => true, 'updated_by' => $admin->id]);
            }
        }
        if (! isset($categories['plastic'], $categories['paper'])) {
            return;
        }
        $tz = config('ecocycle.recycling.timezone');
        $today = now($tz)->startOfDay();
        $tejgaon = $centers[0];
        $manager = $users['manager@ecocycle.test'];
        $samples = [
            // code, resident, status, planned (days), items: [slug, estimate kg, received, accepted, rejected, grade, reason]
            ['RS-DEV-0001', 'resident@ecocycle.test', SubmissionStatus::Submitted, 1, [['plastic', 4], ['paper', 2]]],
            ['RS-DEV-0002', 'resident2@ecocycle.test', SubmissionStatus::Accepted, 0, [['plastic', 6]]],
            ['RS-DEV-0003', 'resident@ecocycle.test', SubmissionStatus::Completed, -3, [['plastic', 5, 5.4, 5.4, 0, 'A', null], ['paper', 3, 3.2, 2.6, 0.6, 'C', 'wet']]],
            ['RS-DEV-0004', 'resident3@ecocycle.test', SubmissionStatus::Rejected, -1, [['paper', 10]]],
        ];
        foreach ($samples as [$code, $email, $status, $days, $items]) {
            $date = $today->copy()->addDays($days);
            $s = RecyclingSubmission::firstOrCreate(['submission_code' => $code], [
                'user_id' => $users[$email]->id, 'recycling_center_id' => $tejgaon->id, 'method' => 'drop_off', 'planned_date' => $date->toDateString(),
                'status' => $status, 'notes' => 'Sample submission (development data).', 'submitted_at' => $date->copy()->subDay(),
                'accepted_at' => in_array($status, [SubmissionStatus::Accepted, SubmissionStatus::Completed], true) ? $date->copy()->subHours(12) : null,
                'decided_by' => $status === SubmissionStatus::Submitted ? null : $manager->id,
                'received_at' => $status === SubmissionStatus::Completed ? $date->copy()->setTime(10, 0) : null,
                'received_by' => $status === SubmissionStatus::Completed ? $manager->id : null,
                'completed_at' => $status === SubmissionStatus::Completed ? $date->copy()->setTime(10, 30) : null,
                'reason' => $status === SubmissionStatus::Rejected ? 'Storage is full this week. Please choose another center.' : null,
            ]);
            if (! $s->wasRecentlyCreated) {
                continue;
            }
            $steps = match ($status) {
                SubmissionStatus::Submitted => ['draft', 'submitted'],
                SubmissionStatus::Accepted => ['draft', 'submitted', 'accepted'],
                SubmissionStatus::Completed => ['draft', 'submitted', 'accepted', 'received', 'completed'],
                SubmissionStatus::Rejected => ['draft', 'submitted', 'rejected'],
            };
            $old = null;
            foreach ($steps as $step) {
                RecyclingSubmissionHistory::forceCreate(['recycling_submission_id' => $s->id, 'old_status' => $old, 'new_status' => $step,
                    'changed_by' => in_array($step, ['draft', 'submitted'], true) ? $s->user_id : $manager->id, 'created_at' => $date->copy()->subDay()]);
                $old = $step;
            }
            foreach ($items as $i => $row) {
                [$slug, $estimate] = $row;
                $item = RecyclingSubmissionItem::forceCreate(['recycling_submission_id' => $s->id, 'position' => $i, 'waste_category_id' => $categories[$slug],
                    'estimated_quantity' => $estimate, 'estimated_unit' => 'kg']);
                if (count($row) < 7) {
                    continue;
                }
                [, , $received, $accepted, $rejected, $grade, $reason] = $row;
                $item->forceFill(['received_weight_kg' => $received, 'accepted_weight_kg' => $accepted, 'rejected_weight_kg' => $rejected,
                    'grade' => $grade, 'grade_reason' => $reason, 'graded_by' => $manager->id, 'graded_at' => $s->completed_at])->save();
                $tx = RecyclingTransaction::forceCreate(['recycling_center_id' => $tejgaon->id, 'recycling_submission_item_id' => $item->id, 'source' => RecyclingSource::Direct,
                    'waste_category_id' => $categories[$slug], 'received_weight' => $received, 'recycled_weight' => $i === 0 ? $accepted : 0, 'rejected_weight' => $rejected,
                    'grade' => $grade, 'processing_status' => $i === 0 ? ProcessingStatus::Completed : ProcessingStatus::Received,
                    'transaction_date' => $s->received_at, 'received_by' => $manager->id, 'completed_at' => $i === 0 ? $s->completed_at : null]);
                RecyclingProcessingLog::forceCreate(['recycling_transaction_id' => $tx->id, 'new_status' => 'received', 'note' => "Received with submission {$code}", 'changed_by' => $manager->id, 'created_at' => $s->received_at]);
                if ($i === 0) {
                    RecyclingProcessingLog::forceCreate(['recycling_transaction_id' => $tx->id, 'old_status' => 'received', 'new_status' => 'completed', 'recycled_weight' => $accepted, 'rejected_weight' => $rejected, 'changed_by' => $manager->id, 'created_at' => $s->completed_at]);
                }
                WasteTransaction::forceCreate(['user_id' => $s->user_id, 'waste_category_id' => $categories[$slug], 'recycling_submission_item_id' => $item->id,
                    'quantity' => $accepted, 'unit' => WasteUnit::Kilogram, 'transaction_type' => WasteTransactionType::DropOff,
                    'transaction_date' => $s->completed_at, 'notes' => "Recycling submission {$code}"]);
            }
        }
    }

    /**
     * STEP 19 sample waste bank data, all through the services, safe on every container start:
     * - EXAMPLE prices (source "sample", marked as not market prices), added once;
     * - the deposit of completed submission RS-DEV-0003 (DepositService finds it the next time);
     * - one paid cash payout (resident@) and one waiting wallet payout (resident2@), each with a
     *   fixed client key, so a restart finds them instead of holding or paying again.
     * The older sample pickups paid at a fixed 6.50 BDT/kg (collections()) stay as they are and
     * are never paid again.
     */
    private function wasteBank(SupportCollection $users, SupportCollection $categories): void
    {
        $deposits = app(DepositService::class);
        if (! $deposits->ready()) {
            return;
        }
        $admin = $users['admin@ecocycle.test'];
        if (! MaterialPrice::query()->where('source', 'sample')->exists()) {
            $sample = ['plastic' => ['A' => '28.00', 'B' => '22.00', 'C' => '15.00'], 'paper' => ['A' => '18.00', 'B' => '14.00', 'C' => '9.00'],
                'metal' => ['A' => '75.00', 'B' => '60.00', 'C' => '40.00'], 'glass' => ['A' => '6.00', 'B' => '4.50', 'C' => '3.00']];
            foreach ($sample as $slug => $grades) {
                if (! isset($categories[$slug])) {
                    continue;
                }
                foreach ($grades as $grade => $price) {
                    app(MaterialPriceService::class)->create($admin, ['waste_category_id' => $categories[$slug], 'grade' => $grade, 'price_per_kg' => $price,
                        'starts_on' => '2026-12-01', 'note' => 'Example price for development. Not a market price.'], true, 'sample');
                }
            }
        }
        if ($s = RecyclingSubmission::query()->where('submission_code', 'RS-DEV-0003')->where('status', SubmissionStatus::Completed->value)->first()) {
            $deposits->createFor($s->id, true);
        }
        $redemptions = app(RedemptionService::class);
        $resident = $users['resident@ecocycle.test'];
        $bank = app(WasteBankService::class)->accountFor($resident)->refresh();
        if (! WasteBankRedemption::query()->where('client_key', 'seed-wb-cash-1')->exists() && bccomp($bank->available(), '100.00', 2) >= 0) {
            $r = $redemptions->open($resident, ['amount' => '100.00', 'method' => 'cash_at_center', 'recycling_center_id' => RecyclingCenter::query()
                ->where('registration_number', 'RC-DEV-0001')->value('id'), 'client_key' => 'seed-wb-cash-1']);
            $redemptions->approve($r, $admin);
            $code = $redemptions->newCashCode($r, $resident)['code'];
            $redemptions->payCash($r, $users['manager@ecocycle.test'], $code);
        }
        $resident2 = $users['resident2@ecocycle.test'];
        if (! WasteBankRedemption::query()->where('client_key', 'seed-wb-wallet-1')->exists()
            && bccomp(app(WasteBankService::class)->accountFor($resident2)->refresh()->available(), '100.00', 2) >= 0) {
            $redemptions->open($resident2, ['amount' => '100.00', 'method' => 'mobile_wallet', 'receiver' => ['provider' => 'bkash', 'number' => '01700000000'],
                'client_key' => 'seed-wb-wallet-1']);
        }
    }

    /**
     * STEP 14 sample bins: types, their own locations (never a person's address), readings
     * entered by people, one overflow (BIN-0004), one maintenance job (BIN-0006) and one
     * problem report (BIN-0002). firstOrCreate everywhere: a restart never resets a bin's
     * status or level, and readings are added only to a bin that has none.
     */
    private function smartBins(SupportCollection $categories, User $admin, User $collector): void
    {
        // code, category, lat, lng, litres, name, type, district, area, note, last level
        $bins = [
            ['BIN-0001', 'plastic', 23.7465, 90.3760, 240, 'Road 27 market bin', BinType::Street, 'Dhaka', 'Dhanmondi', 'Road 27 market entrance', 42],
            ['BIN-0002', 'paper', 23.7512, 90.3801, 240, 'Dhanmondi Lake paper bin', BinType::Community, 'Dhaka', 'Dhanmondi', 'Lake gate 4, by the tea stall', 61],
            ['BIN-0003', 'organic', 23.8080, 90.3690, 660, 'Mirpur 10 organic bin', BinType::Community, 'Dhaka', 'Mirpur Section 10', 'Behind the kitchen market', 83],
            ['BIN-0004', 'general-waste', 23.8101, 90.3712, 1100, 'Mirpur bus stand bin', BinType::Street, 'Dhaka', 'Mirpur Section 10', 'Bus stand, north side', 100],
            ['BIN-0005', 'glass', 23.7801, 90.4152, 120, 'Gulshan 1 glass bank', BinType::RecyclingStation, 'Dhaka', 'Gulshan 1', 'Gulshan circle 1, east corner', 20],
            ['BIN-0006', 'metal', 23.7934, 90.4043, 120, 'Banani metal bank', BinType::RecyclingStation, 'Dhaka', 'Banani', 'Road 11, opposite the park', 35],
            ['BIN-0007', 'plastic', 22.3640, 91.8201, 240, 'GEC circle bin', BinType::Commercial, 'Chattogram', 'Panchlaish', 'GEC circle, shopping mall side', 56],
            ['BIN-0008', 'organic', 22.3593, 91.8150, 660, 'Panchlaish underground bin', BinType::Underground, 'Chattogram', 'Panchlaish', 'Road 2, residential block', 74],
        ];
        $readings = app(SmartBinReadingService::class);

        foreach ($bins as [$code, $slug, $lat, $lng, $capacity, $name, $type, $district, $area, $note, $level]) {
            $division = $district === 'Chattogram' ? 'Chattogram' : 'Dhaka';
            $bin = SmartBin::withTrashed()->firstOrCreate(['bin_code' => $code], [
                'waste_category_id' => $categories[$slug] ?? null, 'latitude' => $lat, 'longitude' => $lng, 'capacity' => $capacity,
                'status' => SmartBinStatus::Active, 'current_fill_percentage' => 0,
                'name' => $name, 'bin_type' => $type, 'division' => $division, 'district' => $district, 'area' => $area,
                'location_note' => $note, 'installed_at' => today()->subMonths(8)->toDateString(), 'created_by' => $admin->id,
            ]);
            // Bins seeded before STEP 14: fill in only the details that are still empty.
            if ($bin->name === null) {
                $bin->forceFill(['name' => $name, 'bin_type' => $type, 'division' => $division, 'district' => $district, 'area' => $area, 'location_note' => $note]);
                $bin->installed_at ??= today()->subMonths(8)->toDateString();
                $bin->save();
            }

            // The pre-STEP 14 seeder reset statuses to active on every start: put a bin in use back to
            // full at 100 % (or active below). Once correct, nothing changes on later runs.
            if ($bin->last_reading_at && $bin->status->inService()) {
                $expected = $bin->current_fill_percentage >= 100 ? SmartBinStatus::Full : SmartBinStatus::Active;
                if ($bin->status !== $expected) {
                    $bin->forceFill(['status' => $expected])->save();
                }
            }

            if (! $bin->trashed() && $bin->status !== SmartBinStatus::Inactive && ! $bin->readings()->exists()) {
                // Six readings over the last day, filling up to its last level, entered by the collector.
                foreach (range(5, 0) as $step) {
                    $readings->record($bin, $collector, (int) round($level * (6 - $step) / 6), now()->subHours($step * 4), $step === 0 ? 'Checked on the morning round.' : null);
                }
            }
        }

        $byCode = SmartBin::withTrashed()->whereIn('bin_code', ['BIN-0002', 'BIN-0004', 'BIN-0006'])->get()->keyBy('bin_code');

        // One overflow: BIN-0004 (at 100 %). Its readings open it; older databases get it once.
        if (($b4 = $byCode['BIN-0004'] ?? null) && ! SmartBinOverflowEvent::where('smart_bin_id', $b4->id)->exists()) {
            SmartBinOverflowEvent::create([
                'smart_bin_id' => $b4->id, 'open_bin_id' => $b4->id, 'cause' => OverflowCause::Level, 'highest_level' => 100,
                'started_at' => now()->subHours(1), 'reported_by' => $collector->id, 'note' => 'Sample overflow.',
            ]);
        }

        // One maintenance job: a cleaning scheduled for BIN-0006.
        if ($b6 = $byCode['BIN-0006'] ?? null) {
            SmartBinMaintenanceRecord::firstOrCreate(['smart_bin_id' => $b6->id, 'notes' => 'Sample: deep clean and new liner.'], [
                'type' => BinMaintenanceType::Cleaning, 'status' => MaintenanceStatus::Scheduled, 'scheduled_for' => today()->addDays(2)->toDateString(),
                'assigned_to' => $collector->id, 'created_by' => $admin->id,
            ]);
        }

        // One problem report: a broken lid on BIN-0002, reported by the collector.
        if ($b2 = $byCode['BIN-0002'] ?? null) {
            SmartBinProblemReport::firstOrCreate(['smart_bin_id' => $b2->id, 'type' => BinProblemType::LidBroken, 'description' => 'Sample: the lid hinge is broken and the lid will not close.'], [
                'reported_by' => $collector->id, 'status' => BinProblemStatus::Open,
                'open_key' => SmartBinProblemReport::where('open_key', SmartBinProblemReport::openKey($b2->id, BinProblemType::LidBroken))->exists() ? null : SmartBinProblemReport::openKey($b2->id, BinProblemType::LidBroken),
            ]);
        }
    }

    /**
     * STEP 15 sample bins, one per monitoring state, added once (firstOrCreate; readings and
     * reports only when the bin has none). The seeder runs on every container start.
     *  BIN-0009 steady filler (an estimate, expected full within a day) · BIN-0010 no recent update
     *  BIN-0011 never updated · BIN-0012 reported full by two residents (not confirmed)
     *  BIN-0013 reported damaged by a resident · BIN-0014 a household bin (never public)
     * Inspections: BIN-0001 due today, BIN-0005 overdue, BIN-0003 done with "needs cleaning".
     */
    private function binMonitoring(SupportCollection $categories, SupportCollection $users): void
    {
        $admin = $users['admin@ecocycle.test'];
        $agent = $users['agent@ecocycle.test'];
        $readings = app(SmartBinReadingService::class);
        $rows = [
            ['BIN-0009', 'plastic', 23.7440, 90.3725, 'Satmasjid Road bin', BinType::Street, 'Dhanmondi', 'Satmasjid Road, near the bank'],
            ['BIN-0010', 'paper', 23.7489, 90.3702, 'Road 9A corner bin', BinType::Street, 'Dhanmondi', 'Road 9A and Satmasjid Road corner'],
            ['BIN-0011', 'general-waste', 23.7395, 90.3830, 'New Market gate bin', BinType::Community, 'Dhanmondi', 'New Market, gate 2 (installed this week)'],
            ['BIN-0012', 'general-waste', 23.7478, 90.3795, 'Road 15 school bin', BinType::Street, 'Dhanmondi', 'Opposite the school gate'],
            ['BIN-0013', 'organic', 23.8065, 90.3668, 'Mirpur 10 bazaar bin', BinType::Community, 'Mirpur Section 10', 'Bazaar back lane'],
            ['BIN-0014', 'plastic', 23.7520, 90.3772, 'House 12 household bin', BinType::Household, 'Dhanmondi', 'House 12, Road 6 (private)'],
        ];
        $bins = [];
        foreach ($rows as [$code, $slug, $lat, $lng, $name, $type, $area, $note]) {
            $bin = SmartBin::withTrashed()->firstOrCreate(['bin_code' => $code], [
                'waste_category_id' => $categories[$slug] ?? null, 'latitude' => $lat, 'longitude' => $lng, 'capacity' => 240,
                'status' => SmartBinStatus::Active, 'current_fill_percentage' => 0, 'name' => $name, 'bin_type' => $type,
                'division' => 'Dhaka', 'district' => 'Dhaka', 'area' => $area, 'location_note' => $note,
                'installed_at' => today()->subMonths(3)->toDateString(), 'created_by' => $admin->id,
            ]);
            if ($bin->wasRecentlyCreated && $code === 'BIN-0011') {
                // Added five days ago and never updated: past its first 48 hours.
                $bin->forceFill(['created_at' => now()->subDays(5), 'installed_at' => today()->subDays(5)->toDateString()])->saveQuietly();
            }
            $bins[$code] = $bin;
        }

        $empty = fn (SmartBin $b) => ! $b->trashed() && $b->status->inService() && ! $b->readings()->exists();
        // BIN-0009: seven days of fill periods (emptied each morning, about 4 %/h), last reading 6 h ago.
        if ($empty($b = $bins['BIN-0009'])) {
            $start = now()->subHours(6 + 24 * 7);
            for ($d = 0; $d < 7; $d++) {
                $t = $start->copy()->addHours(24 * $d);
                $readings->record($b, $agent, 0, $t, 'Emptied', BinReadingSource::Emptied);
                $readings->record($b, $agent, 30, $t->copy()->addHours(8));
                $readings->record($b, $agent, 60, $t->copy()->addHours(16));
                $readings->record($b, $agent, 85, $t->copy()->addHours(22));
            }
            $readings->record($b, $agent, 0, now()->subHours(14), 'Emptied', BinReadingSource::Emptied);
            $readings->record($b, $agent, 30, now()->subHours(6), 'Morning round.');
        }
        // BIN-0010: the last real reading is four days old.
        if ($empty($b = $bins['BIN-0010'])) {
            $readings->record($b, $agent, 10, now()->subDays(5));
            $readings->record($b, $agent, 35, now()->subDays(4), 'Last visit before the road works.');
        }
        foreach (['BIN-0012' => 45, 'BIN-0013' => 20, 'BIN-0014' => 15] as $code => $level) {
            if ($empty($b = $bins[$code])) {
                $readings->record($b, $agent, $level, now()->subHours(5));
            }
        }

        // Resident reports (grouped): BIN-0012 full (two residents), BIN-0013 damaged (one).
        $photo = $this->samplePhoto();
        foreach ([
            ['BIN-0012', BinProblemType::Full, ['resident@ecocycle.test' => 'Bags on the pavement since morning.', 'resident2@ecocycle.test' => null]],
            ['BIN-0013', BinProblemType::Damaged, ['resident3@ecocycle.test' => 'The side is cracked and leaking.']],
        ] as [$code, $type, $people]) {
            $b = $bins[$code];
            if (SmartBinProblemReporter::where('smart_bin_id', $b->id)->exists()) {
                continue;
            }
            $key = SmartBinProblemReport::openKey($b->id, $type);
            if (SmartBinProblemReport::where('open_key', $key)->exists()) {
                continue;
            }
            $first = $users[array_key_first($people)] ?? null;
            $report = SmartBinProblemReport::create([
                'smart_bin_id' => $b->id, 'reported_by' => $first?->id, 'source' => BinProblemSource::Resident, 'type' => $type,
                'description' => reset($people), 'photo_path' => $photo, 'status' => BinProblemStatus::Open, 'open_key' => $key,
                'reporter_count' => 0, 'far_reporter_count' => 0,
            ]);
            $n = 0;
            foreach ($people as $email => $text) {
                if (! ($user = $users[$email] ?? null)) {
                    continue;
                }
                SmartBinProblemReporter::create([
                    'problem_report_id' => $report->id, 'smart_bin_id' => $b->id, 'user_id' => $user->id, 'type' => $type,
                    'note' => $text, 'photo_path' => $photo, 'latitude' => $b->latitude, 'longitude' => $b->longitude, 'distance_m' => 12 + 30 * $n,
                ]);
                $n++;
            }
            $report->forceFill(['reporter_count' => $n])->save();
        }

        // Inspection schedules and inspections.
        $collectorId = Collector::where('user_id', $agent->id)->value('id');
        $today = today(config('ecocycle.collection.timezone'));
        $byCode = SmartBin::whereIn('bin_code', ['BIN-0001', 'BIN-0003', 'BIN-0005'])->get()->keyBy('bin_code');
        foreach ([['BIN-0001', 7, 0], ['BIN-0005', 14, -3], ['BIN-0003', 14, -1]] as [$code, $every, $days]) {
            if (! ($b = $byCode[$code] ?? null)) {
                continue;
            }
            $schedule = SmartBinInspectionSchedule::firstOrCreate(['smart_bin_id' => $b->id], [
                'every_days' => $every, 'next_due_on' => $today->copy()->addDays($days)->toDateString(),
                'collector_id' => $collectorId, 'active' => true, 'created_by' => $admin->id,
            ]);
            if ($schedule->wasRecentlyCreated && $code !== 'BIN-0003') {
                SmartBinInspection::firstOrCreate(['schedule_id' => $schedule->id, 'due_on' => $schedule->next_due_on->toDateString()], [
                    'smart_bin_id' => $b->id, 'open_schedule_id' => $schedule->id, 'status' => InspectionStatus::Due,
                    'overdue_at' => $days < 0 ? now() : null,
                ]);
            }
            if ($schedule->wasRecentlyCreated && $code === 'BIN-0003') {
                // Done yesterday: "needs cleaning", so staff see the suggestion.
                $reading = $readings->record($b, $agent, 70, now()->subDay(), 'Inspection')['reading'];
                SmartBinInspection::firstOrCreate(['schedule_id' => $schedule->id, 'due_on' => $schedule->next_due_on->toDateString()], [
                    'smart_bin_id' => $b->id, 'status' => InspectionStatus::Completed, 'inspected_by' => $agent->id, 'inspected_at' => now()->subDay(),
                    'fill_percentage' => 70, 'reading_id' => $reading->id, 'result' => InspectionResult::NeedsCleaning, 'cleaning_suggested' => true,
                    'checklist' => ['body' => 'ok', 'lid' => 'ok', 'lock' => 'ok', 'cleanliness' => 'problem', 'access' => 'ok', 'label' => 'ok'],
                    'notes' => 'Sample: sticky residue inside, smells.',
                ]);
                $schedule->forceFill(['next_due_on' => $today->copy()->addDays($every - 1)->toDateString()])->save();
            }
        }

        // Estimates for every bin (they are never readings).
        app(FillEstimateService::class)->refreshAll();
    }

    /**
     * STEP 16 samples: one alert of each type and two automatic collection tasks, from the real
     * state of the sample bins (BIN-0015 is full at 96 %). Run quietly: nothing is sent. The
     * sample overflow is acknowledged so it never sends reminders.
     */
    private function binAlerts(SupportCollection $categories, SupportCollection $users): void
    {
        $admin = $users['admin@ecocycle.test'];
        $bin = SmartBin::withTrashed()->firstOrCreate(['bin_code' => 'BIN-0015'], [
            'waste_category_id' => $categories['general-waste'] ?? null, 'latitude' => 23.7502, 'longitude' => 90.3744, 'capacity' => 660,
            'status' => SmartBinStatus::Active, 'current_fill_percentage' => 0, 'name' => 'Road 2 corner bin', 'bin_type' => BinType::Street,
            'division' => 'Dhaka', 'district' => 'Dhaka', 'area' => 'Dhanmondi', 'location_note' => 'Road 2 and Mirpur Road corner',
            'installed_at' => today()->subMonths(5)->toDateString(), 'created_by' => $admin->id,
        ]);
        if (! $bin->trashed() && $bin->status->inService() && ! $bin->readings()->exists()) {
            app(SmartBinReadingService::class)->record($bin, $users['agent@ecocycle.test'], 96, now()->subHour(), 'Sample: full before the evening round.');
        }

        app(BinAlertService::class)->evaluateAll();

        $overflow = SmartBinAlert::query()->where('type', BinAlertType::Overflow->value)->where('status', BinAlertStatus::Open->value)
            ->whereHas('smartBin', fn ($q) => $q->where('bin_code', 'BIN-0004'))->first();
        $overflow?->forceFill(['status' => BinAlertStatus::Acknowledged, 'acknowledged_by' => $admin->id, 'acknowledged_at' => now()])->save();
    }

    /** A small grey JPEG on the private disk for the sample resident reports (made once). */
    private function samplePhoto(): string
    {
        $path = 'smart-bins/samples/resident-report.jpg';
        if (! Storage::disk('local')->exists($path)) {
            $img = imagecreatetruecolor(320, 240);
            imagefill($img, 0, 0, imagecolorallocate($img, 120, 130, 120));
            ob_start();
            imagejpeg($img, null, 80);
            Storage::disk('local')->put($path, (string) ob_get_clean());
            imagedestroy($img);
        }

        return $path;
    }

    private function collections(SupportCollection $users, array $addresses, array $collectors, array $centers, SupportCollection $categories): void
    {
        // code, resident, status, days from today, weight kg, category, collector index
        $requests = [
            ['CR-DEV-0001', 'resident@ecocycle.test', CollectionRequestStatus::Completed, -9, 12.50, 'plastic', 0],
            ['CR-DEV-0002', 'resident@ecocycle.test', CollectionRequestStatus::Completed, -4, 8.20, 'paper', 0],
            ['CR-DEV-0003', 'resident2@ecocycle.test', CollectionRequestStatus::Completed, -2, 15.75, 'metal', 1],
            ['CR-DEV-0004', 'resident2@ecocycle.test', CollectionRequestStatus::Assigned, 1, null, 'glass', 1],
            ['CR-DEV-0005', 'resident3@ecocycle.test', CollectionRequestStatus::Pending, 3, null, 'plastic', null],
            // STEP 11: pickups for today, so the collector screens have work to show.
            ['CR-DEV-0006', 'resident@ecocycle.test', CollectionRequestStatus::Assigned, 0, null, 'paper', 0, 'Late afternoon'],
            ['CR-DEV-0007', 'resident3@ecocycle.test', CollectionRequestStatus::Assigned, 0, null, 'metal', 1, 'Evening'],
        ];

        foreach ($requests as $row) {
            [$code, $email, $status, $days, $weight, $slug, $collectorIndex] = $row;
            $slotId = PickupTimeSlot::where('name', $row[7] ?? 'Morning')->value('id');
            $user = $users[$email];
            $date = today(config('ecocycle.collection.timezone'))->addDays($days);

            // firstOrCreate (STEP 11): seeding again must not reset a pickup's progress.
            $request = CollectionRequest::withTrashed()->firstOrCreate(['request_code' => $code], [
                'user_id' => $user->id, 'address_id' => $addresses[$email]->id, 'requested_date' => $date,
                'preferred_time' => TimeSlot::Morning, 'status' => $status, 'notes' => 'Sorted waste at the gate.',
                // STEP 10 booking fields.
                'request_type' => 'recyclable', 'waste_category_id' => $categories[$slug], 'pickup_time_slot_id' => $slotId,
                'estimated_quantity' => $weight ?? 6, 'quantity_unit' => 'kg', 'waste_description' => 'Sorted '.$slug.' in bags.',
            ]);

            if ($collectorIndex === null) {
                continue;
            }

            $collector = $collectors[$collectorIndex];
            $done = $status === CollectionRequestStatus::Completed;
            $collection = Collection::firstOrCreate(['collection_request_id' => $request->id], [
                'collector_id' => $collector->id,
                'vehicle_id' => $collector->currentVehicle()?->id,
                'collection_status' => $done ? CollectionStatus::Delivered : CollectionStatus::Assigned,
                'scheduled_date' => $date, 'pickup_time_slot_id' => $slotId,
                'actual_collection_date' => $done ? $date->copy()->setTime(10, 15) : null,
                'actual_weight' => $weight,
            ]);

            if (! $collection->trackingEvents()->exists()) {
                $steps = $done
                    ? [TrackingStatus::Assigned, TrackingStatus::EnRoute, TrackingStatus::Arrived, TrackingStatus::Collected, TrackingStatus::Delivered]
                    : [TrackingStatus::Assigned];
                foreach ($steps as $i => $step) {
                    $collection->trackingEvents()->create([
                        'status' => $step, 'latitude' => $addresses[$email]->latitude, 'longitude' => $addresses[$email]->longitude,
                        'location_description' => $step === TrackingStatus::Delivered ? $centers[0]->name : null,
                        'recorded_at' => Carbon::parse($date)->setTime(9, 0)->addMinutes($i * 25),
                    ]);
                }
            }

            if (! $done) {
                continue;
            }

            $categoryId = $categories[$slug];
            // firstOrCreate (STEP 17): a restart must not reset a record the center has changed.
            RecyclingTransaction::firstOrCreate(['collection_id' => $collection->id], [
                'recycling_center_id' => $centers[0]->id, 'waste_category_id' => $categoryId, 'source' => RecyclingSource::Collection,
                'received_weight' => $weight, 'recycled_weight' => round($weight * 0.92, 2), 'rejected_weight' => round($weight * 0.08, 2),
                'processing_status' => ProcessingStatus::Completed, 'transaction_date' => $date->copy()->setTime(15, 0),
                'completed_at' => $date->copy()->setTime(17, 0), 'loss_note' => null,
            ]);

            WasteTransaction::updateOrCreate(['collection_id' => $collection->id, 'user_id' => $user->id], [
                'waste_category_id' => $categoryId, 'quantity' => $weight, 'unit' => WasteUnit::Kilogram,
                'transaction_type' => WasteTransactionType::Collection, 'transaction_date' => $date->copy()->setTime(10, 15),
            ]);

            // Ledgers: only if this collection has not been credited yet.
            if (! Reward::where('collection_id', $collection->id)->exists()) {
                $this->rewards->award($user, (int) round($weight * 10), RewardType::Collection, "Pickup {$code}", $collection);
            }

            if (! WasteBankTransaction::where('collection_id', $collection->id)->exists()) {
                $this->banks->deposit($user, bcmul((string) $weight, '6.50', 2), "Recyclables from {$code}", $collection);
            }
        }
    }

    /**
     * STEP 13 sample: one route template and one route for TODAY for agent@ (three Dhanmondi
     * pickups, assigned). Keyed with firstOrCreate on the template and the date, so a container
     * restart never resets a route staff or the collector have changed; a new day simply gets
     * its own sample route the first time the stack starts that day.
     */
    private function routes(SupportCollection $users, array $collectors, array $centers, SupportCollection $categories): void
    {
        $tz = config('ecocycle.collection.timezone');
        $today = today($tz);
        $collector = $collectors[0];
        $vehicle = $collector->currentVehicle();
        $depot = $centers[0];

        $template = RouteTemplate::firstOrCreate(['name' => 'Dhanmondi daily round'], [
            'weekdays' => [1, 2, 3, 4, 5, 6, 7], 'pickup_time_slot_id' => null,
            'preferred_collector_id' => $collector->id, 'preferred_vehicle_id' => $vehicle?->id,
            'start_label' => $depot->name, 'start_latitude' => $depot->latitude, 'start_longitude' => $depot->longitude,
            'end_label' => $depot->name, 'end_latitude' => $depot->latitude, 'end_longitude' => $depot->longitude,
            'notes' => 'Sample template: Dhanmondi pickups, back to the Tejgaon centre.', 'is_active' => true,
            'created_by' => $users['admin@ecocycle.test']->id,
        ]);
        if ($template->wasRecentlyCreated) {
            $template->areas()->create(['district' => 'Dhaka', 'area' => 'Dhanmondi']);
        }

        $route = CollectionRoute::firstOrCreate(['route_template_id' => $template->id, 'service_date' => $today->toDateString()], [
            'name' => 'Dhanmondi daily round', 'status' => RouteStatus::Assigned,
            'collector_id' => $collector->id, 'vehicle_id' => $vehicle?->id,
            'start_label' => $template->start_label, 'start_latitude' => $template->start_latitude, 'start_longitude' => $template->start_longitude,
            'end_label' => $template->end_label, 'end_latitude' => $template->end_latitude, 'end_longitude' => $template->end_longitude,
            'created_by' => $users['admin@ecocycle.test']->id, 'assigned_by' => $users['admin@ecocycle.test']->id, 'assigned_at' => now(),
            'notes' => 'Sample route for today (development data).',
        ]);
        if (! $route->wasRecentlyCreated) {
            return;
        }

        $resident = $users['resident@ecocycle.test'];
        $stops = [
            // street, lat, lng, slot, category
            ['House 4, Road 8A', 23.7509, 90.3712, 'Afternoon', 'plastic'],
            ['House 31, Road 15', 23.7442, 90.3768, 'Late afternoon', 'paper'],
            ['House 12, Road 27', 23.7461, 90.3742, 'Evening', 'glass'],
        ];
        foreach ($stops as $n => [$street, $lat, $lng, $slotName, $slug]) {
            $address = Address::updateOrCreate(['user_id' => $resident->id, 'street_address' => $street], [
                'address_type' => AddressType::Home, 'division' => 'Dhaka', 'district' => 'Dhaka', 'area' => 'Dhanmondi',
                'postal_code' => '1209', 'latitude' => $lat, 'longitude' => $lng,
            ]);
            $slotId = PickupTimeSlot::where('name', $slotName)->value('id');
            $request = CollectionRequest::withTrashed()->firstOrCreate(['request_code' => 'CR-RT'.$today->format('ymd').'-'.($n + 1)], [
                'user_id' => $resident->id, 'address_id' => $address->id, 'requested_date' => $today->toDateString(),
                'preferred_time' => TimeSlot::Morning, 'status' => CollectionRequestStatus::Assigned, 'notes' => 'Bags by the gate.',
                'request_type' => 'recyclable', 'waste_category_id' => $categories[$slug] ?? $categories->first(), 'pickup_time_slot_id' => $slotId,
                'estimated_quantity' => 5, 'quantity_unit' => 'kg', 'waste_description' => "Sorted {$slug} in bags.", 'scheduled_at' => now(),
            ]);
            $run = Collection::firstOrCreate(['collection_request_id' => $request->id], [
                'collector_id' => $collector->id, 'vehicle_id' => $vehicle?->id, 'collection_status' => CollectionStatus::Assigned,
                'scheduled_date' => $today->toDateString(), 'pickup_time_slot_id' => $slotId, 'assigned_at' => now(),
                'assigned_by' => $users['admin@ecocycle.test']->id,
            ]);
            if (! $run->trackingEvents()->exists()) {
                $run->trackingEvents()->create(['status' => TrackingStatus::Assigned, 'recorded_at' => now()]);
            }
            if (! CollectionRouteStop::where('active_request_id', $request->id)->exists()) {
                CollectionRouteStop::create([
                    'collection_route_id' => $route->id, 'collection_request_id' => $request->id, 'collection_id' => $run->id,
                    'active_request_id' => $request->id, 'position' => $n + 1, 'latitude' => $lat, 'longitude' => $lng,
                    'service_minutes' => (int) config('ecocycle.routes.service_minutes'), 'status' => RouteStopStatus::Pending,
                ]);
            }
        }
        app(RouteTimingService::class)->apply($route->refresh());
    }

    private function community(SupportCollection $users): void
    {
        $orgs = [];
        foreach ([
            ['ORG-DEV-001', 'Green Dhaka Volunteers', OrganizationType::Ngo, 'greendhaka@ecocycle.test'],
            ['ORG-DEV-002', 'Karnaphuli Youth Society', OrganizationType::Community, 'karnaphuli@ecocycle.test'],
        ] as [$reg, $name, $type, $email]) {
            $orgs[] = Organization::updateOrCreate(['registration_number' => $reg], [
                'name' => $name, 'organization_type' => $type, 'contact_person' => 'Volunteer Desk', 'email' => $email,
                'phone' => '+8801700009'.substr($reg, -3), 'description' => 'Community group running regular cleanups.', 'status' => RecordStatus::Active,
            ]);
        }

        $orgs[0]->members()->syncWithoutDetaching([
            $users['admin@ecocycle.test']->id => ['role' => OrganizationMemberRole::Owner->value, 'joined_at' => now()->subMonths(6)],
            $users['resident@ecocycle.test']->id => ['role' => OrganizationMemberRole::Member->value, 'joined_at' => now()->subMonths(2)],
        ]);
        $orgs[1]->members()->syncWithoutDetaching([
            $users['resident3@ecocycle.test']->id => ['role' => OrganizationMemberRole::Admin->value, 'joined_at' => now()->subMonth()],
        ]);

        foreach ([
            [$orgs[0], 'Buriganga Riverbank Cleanup', 'Sadarghat, Dhaka', 23.7058, 90.4100, 12, 60, CleanupEventStatus::Published],
            [$orgs[0], 'Dhanmondi Lake Morning Sweep', 'Dhanmondi Lake, Dhaka', 23.7461, 90.3742, -14, 40, CleanupEventStatus::Completed],
            [$orgs[1], 'Patenga Beach Plastic Drive', 'Patenga, Chattogram', 22.2350, 91.7900, 20, null, CleanupEventStatus::Published],
        ] as [$org, $title, $location, $lat, $lng, $days, $limit, $status]) {
            $event = CleanupEvent::withTrashed()->updateOrCreate(['title' => $title, 'organization_id' => $org->id], [
                'description' => 'Gloves and bags provided. Please wear closed shoes.', 'location' => $location,
                'latitude' => $lat, 'longitude' => $lng, 'event_date' => today()->addDays($days),
                'start_time' => '07:30:00', 'end_time' => '10:30:00', 'participant_limit' => $limit, 'status' => $status,
            ]);

            $participantStatus = $status === CleanupEventStatus::Completed ? ParticipantStatus::Attended : ParticipantStatus::Registered;
            $event->participants()->syncWithoutDetaching(
                collect(['resident@ecocycle.test', 'resident2@ecocycle.test'])
                    ->mapWithKeys(fn ($e) => [$users[$e]->id => ['status' => $participantStatus->value, 'registered_at' => now()->subDays(3)]])
                    ->all()
            );
        }
    }

    private function reportsAndComplaints(SupportCollection $users, SupportCollection $categories): void
    {
        $resident = $users['resident@ecocycle.test'];

        // firstOrCreate: re-seeding never resets a report an admin has since moved along (STEP 08).
        $reports = [
            [$resident, 'Overflowing bin near Road 27 market', 'WR-DEV-0001', [
                'waste_category_id' => $categories['general-waste'] ?? null, 'description' => 'The street bin has not been emptied for three days.',
                'report_type' => 'overflowing', 'priority' => 'medium', 'location_description' => 'Road 27 market entrance, Dhanmondi',
                'latitude' => 23.7470, 'longitude' => 90.3751, 'status' => WasteReportStatus::UnderReview, 'reported_at' => today()->subDays(2)->setTime(18, 40),
            ]],
            [$users['resident2@ecocycle.test'], 'Plastic dumped in canal', 'WR-DEV-0002', [
                'waste_category_id' => $categories['plastic'] ?? null, 'description' => 'Large amount of plastic bags blocking the canal flow.',
                'report_type' => 'illegal_dumping', 'priority' => 'high', 'location_description' => 'Canal bank behind the bus stand, Mirpur',
                'latitude' => 23.8110, 'longitude' => 90.3651, 'status' => WasteReportStatus::Submitted, 'reported_at' => today()->subDay()->setTime(8, 5),
            ]],
        ];

        foreach ($reports as [$reporter, $title, $reference, $values]) {
            $report = WasteReport::withTrashed()->firstOrCreate(['user_id' => $reporter->id, 'title' => $title], ['reference_number' => $reference] + $values);

            if ($report->wasRecentlyCreated) {
                $report->statusHistory()->create(['changed_by' => $reporter->id, 'event' => 'status', 'old_status' => null, 'new_status' => WasteReportStatus::Submitted]);
                if ($report->status !== WasteReportStatus::Submitted) {
                    $report->statusHistory()->create(['changed_by' => null, 'event' => 'status', 'old_status' => WasteReportStatus::Submitted, 'new_status' => $report->status]);
                }
                $report->priorityHistory()->create(['changed_by' => $reporter->id, 'old_priority' => null, 'new_priority' => $report->priority, 'reason' => 'Suggested by the reporter.']);
            }
        }

        Complaint::withTrashed()->updateOrCreate(['user_id' => $resident->id, 'subject' => 'Collector arrived later than the slot'], [
            'collection_request_id' => CollectionRequest::where('request_code', 'CR-DEV-0002')->value('id'),
            'description' => 'The pickup was booked for the morning but the collector came after 1 pm.',
            'priority' => ComplaintPriority::Low, 'status' => ComplaintStatus::Resolved,
            'resolution_notes' => 'Route was delayed by traffic; collector briefed on slot times.', 'resolved_at' => today()->subDays(3)->setTime(16, 0),
        ]);

        foreach ([
            [$resident, 'Pickup completed', 'Your pickup CR-DEV-0002 is complete. 82 points were added to your balance.', NotificationType::Reward],
            [$resident, 'Cleanup event this month', 'Buriganga Riverbank Cleanup is open for registration.', NotificationType::Info],
            [$users['resident2@ecocycle.test'], 'Collector assigned', 'A collector is assigned to your pickup CR-DEV-0004.', NotificationType::Pickup],
        ] as [$user, $title, $message, $type]) {
            Notification::updateOrCreate(['user_id' => $user->id, 'title' => $title], ['message' => $message, 'type' => $type]);
        }
    }
}
