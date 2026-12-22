<?php

namespace Tests\Unit;

use App\Enums\PermissionSlug;
use App\Enums\RoleSlug;
use PHPUnit\Framework\TestCase;

class RoleAndPermissionEnumTest extends TestCase
{
    public function test_public_registration_defaults_to_the_lowest_role(): void
    {
        $this->assertSame(RoleSlug::Resident, RoleSlug::default());
        $this->assertSame(min(array_map(fn ($r) => $r->level(), RoleSlug::cases())), RoleSlug::default()->level());
    }

    public function test_role_levels_are_unique_and_ordered(): void
    {
        $levels = array_map(fn (RoleSlug $r) => $r->level(), RoleSlug::cases());

        $this->assertSame(count($levels), count(array_unique($levels)));
        $this->assertGreaterThan(RoleSlug::Admin->level(), RoleSlug::SuperAdmin->level());
        $this->assertGreaterThan(RoleSlug::RecyclingCenterManager->level(), RoleSlug::Admin->level());
    }

    public function test_every_permission_has_a_label_and_group(): void
    {
        foreach (PermissionSlug::cases() as $permission) {
            $this->assertNotSame('', $permission->label());
            $this->assertMatchesRegularExpression('/^[a-z-]+$/', $permission->group());
        }
    }
}
