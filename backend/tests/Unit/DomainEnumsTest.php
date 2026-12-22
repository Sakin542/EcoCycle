<?php

namespace Tests\Unit;

use Database\Factories\Support\BangladeshLocations;
use PHPUnit\Framework\TestCase;

class DomainEnumsTest extends TestCase
{
    public function test_every_status_enum_is_string_backed_with_short_unique_values(): void
    {
        $files = glob(dirname(__DIR__, 2).'/app/Enums/*.php');
        $this->assertGreaterThanOrEqual(26, count($files));

        foreach ($files as $file) {
            // Role and permission slugs live in wider slug columns, not 20-character status columns.
            if (in_array(basename($file, '.php'), ['RoleSlug', 'PermissionSlug'], true)) {
                continue;
            }

            $enum = 'App\\Enums\\'.basename($file, '.php');
            $values = array_map(fn ($case) => $case->value, $enum::cases());

            $this->assertNotEmpty($values, $enum);
            $this->assertSame(count($values), count(array_unique($values)), "{$enum} has duplicate values");

            foreach ($values as $value) {
                $this->assertIsString($value, $enum);
                // Must fit the 20-character status columns.
                $this->assertLessThanOrEqual(20, strlen($value), "{$enum}::{$value} is too long for its column");
            }
        }
    }

    public function test_sample_locations_are_valid_bangladeshi_places(): void
    {
        $divisions = BangladeshLocations::divisions();
        $this->assertCount(8, $divisions);
        $this->assertSame(64, array_sum(array_map(fn ($d) => count($d['districts']), $divisions)));

        for ($i = 0; $i < 50; $i++) {
            $place = BangladeshLocations::random();
            $division = collect($divisions)->firstWhere('name', $place['division']);
            $district = collect($division['districts'])->firstWhere('name', $place['district']);

            $this->assertNotNull($district, 'district belongs to division');
            $this->assertContains($place['upazila'], array_column($district['upazilas'], 'name'));
            $this->assertGreaterThan(20.5, $place['latitude']);
            $this->assertLessThan(26.7, $place['latitude']);
            $this->assertGreaterThan(88.0, $place['longitude']);
            $this->assertLessThan(92.7, $place['longitude']);
        }
    }
}
