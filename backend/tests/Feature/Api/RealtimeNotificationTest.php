<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Events\NotificationCreated;
use App\Events\NotificationsRead;
use App\Models\Notification as AppNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Real-time notifications over WebSockets (Laravel Reverb). */
class RealtimeNotificationTest extends TestCase
{
    use RefreshDatabase;

    /** Switch to the Reverb driver with test keys and register the channels on it. */
    private function useReverb(string $host = '127.0.0.1', int $port = 8085): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1001',
            'broadcasting.connections.reverb.options.host' => $host,
            'broadcasting.connections.reverb.options.port' => $port,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    public function test_a_new_notification_is_pushed_to_the_recipients_private_channel(): void
    {
        Event::fake([NotificationCreated::class]);
        $user = $this->userWithRole(RoleSlug::Resident);
        AppNotification::factory()->for($user)->read()->create();

        $n = $user->appNotifications()->create(['title' => 'Collector assigned CR-1', 'message' => 'On the way.', 'type' => 'pickup', 'data' => ['path' => '/dashboard/collections/1']]);

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $e) use ($user, $n) {
            $payload = $e->broadcastWith();

            return $e->broadcastOn()->name === 'private-users.'.$user->id
                && $e->broadcastAs() === 'notification.created'
                && $payload['notification']['id'] === $n->id
                && $payload['notification']['data']['path'] === '/dashboard/collections/1'
                && $payload['unread_count'] === 1;
        });
    }

    public function test_nothing_is_pushed_when_the_transaction_rolls_back(): void
    {
        Event::fake([NotificationCreated::class]);
        $user = $this->userWithRole(RoleSlug::Resident);

        try {
            DB::transaction(function () use ($user) {
                $user->appNotifications()->create(['title' => 'X', 'message' => 'Y', 'type' => 'system']);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        Event::assertNotDispatched(NotificationCreated::class);
    }

    public function test_marking_read_updates_the_users_other_tabs(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        [$a] = AppNotification::factory()->for($user)->count(3)->create();
        Event::fake([NotificationsRead::class]);
        Sanctum::actingAs($user);

        $this->patchJson("/api/v1/notifications/{$a->id}/read")->assertOk();
        Event::assertDispatched(NotificationsRead::class, fn (NotificationsRead $e) => $e->broadcastOn()->name === 'private-users.'.$user->id
            && $e->broadcastWith() === ['ids' => [$a->id], 'unread_count' => 2]);

        // Reading it again changes nothing, so nothing is sent.
        Event::fake([NotificationsRead::class]);
        $this->patchJson("/api/v1/notifications/{$a->id}/read")->assertOk();
        Event::assertNotDispatched(NotificationsRead::class);

        $this->patchJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('data.marked', 2);
        Event::assertDispatched(NotificationsRead::class, fn (NotificationsRead $e) => $e->broadcastWith() === ['ids' => null, 'unread_count' => 0]);
    }

    public function test_only_the_owner_can_join_their_channel(): void
    {
        $this->useReverb();
        $user = $this->userWithRole(RoleSlug::Resident);
        $other = $this->userWithRole(RoleSlug::Resident);
        $body = fn (User $u) => ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$u->id];

        $this->postJson('/api/v1/broadcasting/auth', $body($user))->assertUnauthorized();

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/broadcasting/auth', $body($user))->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/api/v1/broadcasting/auth', $body($other))->assertForbidden();
    }

    public function test_a_suspended_account_cannot_join(): void
    {
        $this->useReverb();
        $user = User::factory()->suspended()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$user->id])->assertForbidden();
    }

    public function test_a_down_websocket_server_never_breaks_the_request(): void
    {
        $this->useReverb(port: 1); // nothing listens there
        $user = $this->userWithRole(RoleSlug::Resident);
        $n = AppNotification::factory()->for($user)->create();
        Sanctum::actingAs($user);

        $this->assertDatabaseHas('user_notifications', ['id' => $n->id]);
        $this->patchJson("/api/v1/notifications/{$n->id}/read")->assertOk();
    }
}
