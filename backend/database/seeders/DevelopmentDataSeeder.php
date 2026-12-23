<?php

namespace Database\Seeders;

use App\Enums\AddressType;
use App\Enums\CleanupEventStatus;
use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\CollectorAvailability;
use App\Enums\ComplaintPriority;
use App\Enums\ComplaintStatus;
use App\Enums\NotificationType;
use App\Enums\OrganizationMemberRole;
use App\Enums\OrganizationType;
use App\Enums\ParticipantStatus;
use App\Enums\ProcessingStatus;
use App\Enums\RecordStatus;
use App\Enums\RewardType;
use App\Enums\SmartBinStatus;
use App\Enums\TimeSlot;
use App\Enums\TrackingStatus;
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
use App\Models\Collector;
use App\Models\Complaint;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\PickupTimeSlot;
use App\Models\RecyclingCenter;
use App\Models\RecyclingTransaction;
use App\Models\Reward;
use App\Models\SmartBin;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WasteBankTransaction;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Models\WasteTransaction;
use App\Services\CollectionAgentService;
use App\Services\RewardService;
use App\Services\WasteBankService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

        Model::unguarded(fn () => DB::transaction(function () use ($users, $categories) {
            $addresses = $this->addresses($users);
            $collectors = $this->collectorsAndVehicles($users);
            $centers = $this->recyclingCenters($users['manager@ecocycle.test']);
            $this->smartBins($categories);
            $this->collections($users, $addresses, $collectors, $centers, $categories);
            $this->community($users);
            $this->reportsAndComplaints($users, $categories);
        }));

        $this->command?->info('Development data ready.');
    }

    /** @return array<string, Address> keyed by email */
    private function addresses($users): array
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
    private function collectorsAndVehicles($users): array
    {
        $vehicles = [];
        foreach ([
            ['VEH-0001', 'DHAKA METRO-TA 11-0001', VehicleType::Truck, 5000],
            ['VEH-0002', 'DHAKA METRO-NA 12-0002', VehicleType::Van, 1500],
            ['VEH-0003', 'DHAKA METRO-MA 13-0003', VehicleType::RickshawVan, 300],
            ['VEH-0004', 'CHATTA METRO-TA 14-0004', VehicleType::Pickup, 1500],
        ] as [$code, $plate, $type, $capacity]) {
            $vehicles[] = Vehicle::updateOrCreate(['vehicle_code' => $code], [
                'registration_number' => $plate, 'vehicle_type' => $type, 'capacity' => $capacity,
                'current_status' => VehicleStatus::Available,
            ]);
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

    /** @return array<int, RecyclingCenter> */
    private function recyclingCenters(User $manager): array
    {
        $centers = [];
        foreach ([
            ['RC-DEV-0001', 'Tejgaon Green Recycling Centre', 'Dhaka', 'Dhaka', null, 'Tejgaon I/A', 'Plot 18, Tejgaon I/A', 23.7639, 90.3925, 10000],
            ['RC-DEV-0002', 'Gazipur Circular Materials', 'Dhaka', 'Gazipur', 'Gazipur Sadar', 'Tongi', 'Kalmeshwar Road 4', 23.8915, 90.4023, 5000],
            ['RC-DEV-0003', 'Chattogram Port Recyclers', 'Chattogram', 'Chattogram', null, 'Agrabad', 'Agrabad C/A, Lane 6', 22.3263, 91.8123, 8000],
        ] as $i => [$reg, $name, $division, $district, $upazila, $area, $street, $lat, $lng, $capacity]) {
            $address = Address::updateOrCreate(
                ['user_id' => $manager->id, 'street_address' => $street],
                ['address_type' => AddressType::Business, 'division' => $division, 'district' => $district, 'upazila' => $upazila, 'area' => $area, 'latitude' => $lat, 'longitude' => $lng, 'is_default' => false],
            );

            $centers[] = RecyclingCenter::updateOrCreate(['registration_number' => $reg], [
                'name' => $name, 'address_id' => $address->id, 'manager_id' => $i === 0 ? $manager->id : null,
                'contact_person' => 'Centre Desk', 'phone' => '+880170000'.(1000 + $i), 'email' => 'centre'.($i + 1).'@ecocycle.test',
                'latitude' => $lat, 'longitude' => $lng, 'processing_capacity' => $capacity, 'status' => RecordStatus::Active,
            ]);
        }

        return $centers;
    }

    private function smartBins($categories): void
    {
        $bins = [
            ['BIN-0001', 'plastic', 23.7465, 90.3760, 240], ['BIN-0002', 'paper', 23.7512, 90.3801, 240],
            ['BIN-0003', 'organic', 23.8080, 90.3690, 660], ['BIN-0004', 'general-waste', 23.8101, 90.3712, 1100],
            ['BIN-0005', 'glass', 23.7801, 90.4152, 120], ['BIN-0006', 'metal', 23.7934, 90.4043, 120],
            ['BIN-0007', 'plastic', 22.3640, 91.8201, 240], ['BIN-0008', 'organic', 22.3593, 91.8150, 660],
        ];

        foreach ($bins as $n => [$code, $slug, $lat, $lng, $capacity]) {
            $bin = SmartBin::updateOrCreate(['bin_code' => $code], [
                'waste_category_id' => $categories[$slug] ?? null, 'latitude' => $lat, 'longitude' => $lng,
                'capacity' => $capacity, 'status' => SmartBinStatus::Active,
            ]);

            if (! $bin->readings()->exists()) {
                // Six readings over the last day, filling up; bin 4 ends full.
                $target = $n === 3 ? 100 : 20 + $n * 9;
                foreach (range(5, 0) as $step) {
                    $bin->recordReading((int) round($target * (6 - $step) / 6), 90 - $step, 28.5, now()->subHours($step * 4));
                }
            }
        }
    }

    private function collections($users, array $addresses, array $collectors, array $centers, $categories): void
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
            RecyclingTransaction::updateOrCreate(['collection_id' => $collection->id], [
                'recycling_center_id' => $centers[0]->id, 'waste_category_id' => $categoryId,
                'received_weight' => $weight, 'recycled_weight' => round($weight * 0.92, 2), 'rejected_weight' => round($weight * 0.08, 2),
                'processing_status' => ProcessingStatus::Completed, 'transaction_date' => $date->copy()->setTime(15, 0),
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

    private function community($users): void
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

    private function reportsAndComplaints($users, $categories): void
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
