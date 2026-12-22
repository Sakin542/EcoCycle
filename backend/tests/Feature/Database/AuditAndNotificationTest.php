<?php

namespace Tests\Feature\Database;

use App\Enums\RoleSlug;
use App\Models\AuditLog;
use App\Models\CollectionRequest;
use App\Models\Complaint;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditAndNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_update_and_delete_are_audited_with_old_and_new_values(): void
    {
        $actor = $this->userWithRole(RoleSlug::Admin);
        $this->actingAs($actor);

        $request = CollectionRequest::factory()->create(['notes' => 'Gate code 1234']);
        $request->update(['notes' => 'Ring the bell']);
        $request->delete();

        $logs = AuditLog::forEntity($request)->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'soft_deleted'], $logs->pluck('action')->all());

        $update = $logs[1];
        $this->assertSame(['notes' => 'Gate code 1234'], $update->old_values);
        $this->assertSame(['notes' => 'Ring the bell'], $update->new_values);
        $this->assertSame($actor->id, $update->user_id);
        $this->assertSame(CollectionRequest::class, $update->entity_type);
        $this->assertNotNull($update->ip_address);
        $this->assertArrayNotHasKey('updated_at', $update->new_values);
    }

    public function test_audit_logs_are_immutable_and_outlive_their_user(): void
    {
        $actor = $this->userWithRole(RoleSlug::Resident);
        $this->actingAs($actor);
        Complaint::factory()->for($actor)->create();

        $log = AuditLog::where('entity_type', Complaint::class)->firstOrFail();

        try {
            $log->update(['action' => 'tampered']);
            $this->fail('Audit log was updated.');
        } catch (LogicException) {
            // expected
        }

        AuditLog::record('exported', $log, actor: $actor);
        $actor->complaints()->each(fn ($c) => $c->forceDelete());
        $actor->forceDelete();

        $this->assertSame(0, AuditLog::whereNotNull('user_id')->where('user_id', $actor->id)->count());
        $this->assertTrue(AuditLog::where('action', 'exported')->whereNull('user_id')->exists());
    }

    public function test_notifications_belong_to_their_user_and_track_reads(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $other = $this->userWithRole(RoleSlug::Resident);
        $first = Notification::factory()->for($user)->create(['data' => ['request_code' => 'CR-1']]);
        Notification::factory()->for($user)->read()->create();
        Notification::factory()->for($other)->create();

        $this->assertSame(2, $user->appNotifications()->count());
        $this->assertSame(1, $user->appNotifications()->unread()->count());
        $this->assertSame(['request_code' => 'CR-1'], $first->data);

        $first->markAsRead();
        $this->assertTrue($first->fresh()->isRead());
        $this->assertSame(0, $user->appNotifications()->unread()->count());
        $this->assertSame(1, $other->appNotifications()->unread()->count());
    }
}
