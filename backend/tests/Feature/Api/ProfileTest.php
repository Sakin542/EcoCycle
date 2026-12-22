<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\Address;
use App\Models\User;
use App\Services\ProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ProfileService::DISK);
    }

    public function test_an_authenticated_user_can_view_their_profile_with_addresses(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['name' => 'Amina Rahman', 'phone' => '+8801711000000']);
        Address::factory()->for($user)->create();

        $this->withTokenFor($user)->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.name', 'Amina Rahman')
            ->assertJsonPath('data.phone', '+8801711000000')
            ->assertJsonPath('data.role', 'resident')
            ->assertJsonPath('data.role_name', 'Resident')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.email_verified', true)
            ->assertJsonPath('data.profile_image_url', null)
            ->assertJsonCount(1, 'data.addresses')
            ->assertJsonStructure(['data' => ['created_at', 'updated_at', 'addresses' => [['formatted_address']]]])
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.profile_image_path');
    }

    public function test_guests_cannot_view_or_update_a_profile(): void
    {
        $this->getJson('/api/v1/profile')->assertUnauthorized();
        $this->putJson('/api/v1/profile', ['name' => 'X'])->assertUnauthorized();
        $this->putJson('/api/v1/profile/password', [])->assertUnauthorized();
    }

    public function test_a_user_can_update_name_and_phone(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);

        $this->withTokenFor($user)->putJson('/api/v1/profile', ['name' => '  Amina R.  ', 'phone' => '+880 1811-222333'])
            ->assertOk()
            ->assertJsonPath('message', 'Profile updated successfully')
            ->assertJsonPath('data.name', 'Amina R.')
            ->assertJsonPath('data.phone', '+8801811222333');
    }

    public function test_role_status_permissions_and_email_cannot_be_changed_through_the_profile(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['email' => 'amina@example.com']);

        $this->withTokenFor($user)->putJson('/api/v1/profile', [
            'name' => 'Amina', 'email' => 'evil@example.com', 'role' => 'super_admin', 'roles' => ['admin'],
            'status' => 'suspended', 'permissions' => ['users.manage'], 'profile_image_path' => '../../.env',
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('amina@example.com', $fresh->email);
        $this->assertSame('active', $fresh->status->value);
        $this->assertNull($fresh->profile_image_path);
        $this->assertSame(['resident'], $fresh->roles->pluck('slug')->all());
        $this->assertFalse($fresh->hasPermission('users.manage'));
    }

    public function test_invalid_profile_data_is_rejected(): void
    {
        $other = User::factory()->create(['phone' => '+8801700000000']);
        $user = $this->userWithRole(RoleSlug::Resident);

        $this->withTokenFor($user)->putJson('/api/v1/profile', ['name' => 'A', 'phone' => '12ab'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'phone']);

        $this->putJson('/api/v1/profile', ['phone' => $other->phone])
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'An account with this phone number already exists.');
    }

    public function test_a_profile_image_can_be_uploaded_replaced_and_removed(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $this->withTokenFor($user);

        // Multipart needs POST + _method=PUT (method spoofing).
        $first = $this->post('/api/v1/profile', ['_method' => 'PUT', 'profile_image' => UploadedFile::fake()->image('me.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.profile_image_url');
        $firstPath = $user->fresh()->profile_image_path;

        $this->assertStringStartsWith('profile-images/', $firstPath);
        $this->assertStringEndsWith('.png', $firstPath);
        $this->assertStringNotContainsString('me.png', $firstPath, 'client file name must not be used');
        $this->assertStringEndsWith($firstPath, $first);  // URL points at the stored file
        $this->assertStringEndsWith('/media', config('filesystems.disks.public.url'));  // served at /media in the app
        Storage::disk('public')->assertExists($firstPath);

        $this->post('/api/v1/profile', ['_method' => 'PUT', 'profile_image' => UploadedFile::fake()->image('new.jpg', 200, 200)], ['Accept' => 'application/json'])->assertOk();
        $secondPath = $user->fresh()->profile_image_path;
        Storage::disk('public')->assertMissing($firstPath);   // old one deleted
        Storage::disk('public')->assertExists($secondPath);

        $this->putJson('/api/v1/profile', ['remove_profile_image' => true])
            ->assertOk()->assertJsonPath('data.profile_image_url', null);
        Storage::disk('public')->assertMissing($secondPath);
    }

    public function test_unsafe_or_oversized_images_are_rejected(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));
        $send = fn ($file) => $this->post('/api/v1/profile', ['_method' => 'PUT', 'profile_image' => $file], ['Accept' => 'application/json']);

        $send(UploadedFile::fake()->create('evil.svg', 5, 'image/svg+xml'))->assertUnprocessable()->assertJsonValidationErrors(['profile_image']);
        $send(UploadedFile::fake()->create('shell.php', 5, 'application/x-php'))->assertUnprocessable();
        $send(UploadedFile::fake()->image('huge.jpg', 400, 400)->size(3000))->assertUnprocessable()
            ->assertJsonPath('errors.profile_image.0', 'The image must be 2 MB or smaller.');
        $send(UploadedFile::fake()->image('tiny.png', 20, 20))->assertUnprocessable();

        $this->assertEmpty(Storage::disk('public')->allFiles());
    }

    public function test_a_user_can_change_their_password_and_other_devices_are_signed_out(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['password' => 'OldPassword1']);
        $phone = $user->createToken('phone')->plainTextToken;
        $laptop = $user->createToken('laptop')->plainTextToken;

        $response = $this->withToken($laptop)->putJson('/api/v1/profile/password', [
            'current_password' => 'OldPassword1', 'new_password' => 'NewPassword2', 'new_password_confirmation' => 'NewPassword2',
        ])->assertOk();

        $this->assertStringNotContainsString('NewPassword2', $response->getContent());
        $this->assertTrue(Hash::check('NewPassword2', $user->fresh()->password));
        $this->assertSame(['laptop'], $user->tokens()->pluck('name')->all());

        $this->forgetAuthenticatedUser();
        $this->withToken($phone)->getJson('/api/v1/profile')->assertUnauthorized();
        $this->forgetAuthenticatedUser();
        $this->withToken($laptop)->getJson('/api/v1/profile')->assertOk();
    }

    public function test_a_wrong_current_password_or_weak_new_password_is_rejected(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['password' => 'OldPassword1']);
        $this->withTokenFor($user);

        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'wrong', 'new_password' => 'NewPassword2', 'new_password_confirmation' => 'NewPassword2',
        ])->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'Your current password is incorrect.');

        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'OldPassword1', 'new_password' => 'weak', 'new_password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors(['new_password']);

        $this->assertTrue(Hash::check('OldPassword1', $user->fresh()->password));
    }
}
