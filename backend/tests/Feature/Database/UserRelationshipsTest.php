<?php

namespace Tests\Feature\Database;

use App\Enums\RoleSlug;
use App\Models\Address;
use App\Models\CleanupEvent;
use App\Models\CollectionRequest;
use App\Models\Complaint;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Reward;
use App\Models\Role;
use App\Models\WasteBank;
use App\Models\WasteReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRelationshipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_and_users_are_linked_both_ways(): void
    {
        $resident = $this->userWithRole(RoleSlug::Resident);
        $role = Role::where('slug', 'resident')->firstOrFail();

        $this->assertTrue($role->users->contains($resident));
        $this->assertSame(['resident'], $resident->roles->pluck('slug')->all());
        $this->assertSame('resident', $resident->primaryRole()->slug);
    }

    public function test_a_user_reaches_all_of_their_records(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);

        $address = Address::factory()->for($user)->create();
        CollectionRequest::factory()->create(['user_id' => $user->id, 'address_id' => $address->id]);
        WasteReport::factory()->for($user)->create();
        Reward::factory()->for($user)->create();
        Complaint::factory()->for($user)->create();
        Notification::factory()->for($user)->create();
        WasteBank::factory()->for($user)->create();
        Organization::factory()->create()->members()->attach($user, ['role' => 'member', 'joined_at' => now()]);
        CleanupEvent::factory()->create()->participants()->attach($user, ['status' => 'registered', 'registered_at' => now()]);

        $user->refresh();
        $this->assertCount(1, $user->addresses);
        $this->assertTrue($user->defaultAddress->is($address));
        $this->assertCount(1, $user->collectionRequests);
        $this->assertCount(1, $user->wasteReports);
        $this->assertCount(1, $user->rewards);
        $this->assertCount(1, $user->complaints);
        $this->assertCount(1, $user->appNotifications);
        $this->assertInstanceOf(WasteBank::class, $user->wasteBank);
        $this->assertCount(1, $user->organizations);
        $this->assertSame('member', $user->organizations->first()->pivot->role);
        $this->assertCount(1, $user->cleanupEvents);
    }

    public function test_in_app_notifications_do_not_replace_laravels_notification_channel(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        Notification::factory()->for($user)->create();

        // Laravel's own relation still points at its `notifications` table.
        $this->assertSame('notifications', $user->notifications()->getRelated()->getTable());
        $this->assertSame('user_notifications', $user->appNotifications()->getRelated()->getTable());
        $this->assertCount(1, $user->appNotifications);
    }
}
