<?php

namespace Tests\Unit;

use App\Contracts\RouteDistanceCalculator;
use App\Services\Routing\RouteOptimizer;
use PHPUnit\Framework\TestCase;

/** STEP 13: nearest neighbour + 2-opt, with a flat-plane calculator so distances are exact. */
class RouteOptimizerTest extends TestCase
{
    private RouteOptimizer $optimizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->optimizer = new RouteOptimizer(new class implements RouteDistanceCalculator
        {
            public function distanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float
            {
                return sqrt(($toLat - $fromLat) ** 2 + ($toLng - $fromLng) ** 2);
            }

            public function travelMinutes(float $km): float
            {
                return $km * 3;
            }
        });
    }

    /** @return list<array{key: int, lat: float, lng: float}> */
    private function points(array $coords): array
    {
        return array_map(fn ($c, $i) => ['key' => $i + 1, 'lat' => (float) $c[0], 'lng' => (float) $c[1]], $coords, array_keys($coords));
    }

    public function test_no_stops(): void
    {
        $r = $this->optimizer->optimize([0, 0], [0, 4], []);
        $this->assertSame([], $r['order']);
        $this->assertFalse($r['improved']);
        // Only the trip from the start to the end point is left.
        $this->assertEqualsWithDelta(4.0, $r['after_km'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $this->optimizer->optimize(null, null, [])['after_km'], 1e-9);
    }

    public function test_one_stop(): void
    {
        $r = $this->optimizer->optimize([0, 0], [0, 2], $this->points([[0, 1]]));
        $this->assertSame([1], $r['order']);
        $this->assertEqualsWithDelta(2.0, $r['before_km'], 1e-9);
        $this->assertSame($r['before_km'], $r['after_km']);
    }

    public function test_two_stops_are_swapped_when_that_is_shorter(): void
    {
        // Current order: far one first.
        $r = $this->optimizer->optimize([0, 0], null, $this->points([[0, 2], [0, 1]]));
        $this->assertSame([2, 1], $r['order']);
        $this->assertEqualsWithDelta(3.0, $r['before_km'], 1e-9);
        $this->assertEqualsWithDelta(2.0, $r['after_km'], 1e-9);
        $this->assertTrue($r['improved']);
    }

    public function test_many_stops_untangle_and_end_at_the_end_point(): void
    {
        // Ten points on a line, shuffled; start at 0, end at 11.
        $coords = [[0, 7], [0, 2], [0, 9], [0, 1], [0, 5], [0, 10], [0, 3], [0, 8], [0, 4], [0, 6]];
        $r = $this->optimizer->optimize([0, 0], [0, 11], $this->points($coords));

        $this->assertSame([4, 2, 7, 9, 5, 10, 1, 8, 3, 6], $r['order']); // 1,2,3 … 10 along the line
        $this->assertEqualsWithDelta(11.0, $r['after_km'], 1e-9);
        $this->assertLessThan($r['before_km'], $r['after_km']);
    }

    public function test_same_input_gives_the_same_result(): void
    {
        $points = $this->points([[3, 1], [1, 4], [5, 9], [2, 6], [5, 3], [5, 8], [9, 7], [9, 3], [2, 3], [8, 4], [6, 2], [6, 4]]);
        $first = $this->optimizer->optimize([0, 0], [10, 10], $points);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($first, $this->optimizer->optimize([0, 0], [10, 10], $points));
        }
    }

    public function test_ties_keep_the_current_order(): void
    {
        // Two stops at the same distance from the start: the first one listed goes first.
        $r = $this->optimizer->optimize([0, 0], null, $this->points([[0, 1], [1, 0]]));
        $this->assertSame([1, 2], $r['order']);
    }

    public function test_never_longer_than_the_current_order(): void
    {
        // Already optimal: the current order is returned unchanged.
        $points = $this->points([[0, 1], [0, 2], [0, 3]]);
        $r = $this->optimizer->optimize([0, 0], [0, 4], $points);
        $this->assertSame([1, 2, 3], $r['order']);
        $this->assertFalse($r['improved']);
        $this->assertSame($r['before_km'], $r['after_km']);

        // Random layouts: the result is never longer than what was given.
        mt_srand(13);
        for ($n = 0; $n < 20; $n++) {
            $coords = array_map(fn () => [mt_rand(0, 100) / 10, mt_rand(0, 100) / 10], range(1, 15));
            $r = $this->optimizer->optimize([0, 0], [5, 5], $this->points($coords));
            $this->assertLessThanOrEqual($r['before_km'] + 1e-9, $r['after_km']);
            $this->assertEqualsCanonicalizing(range(1, 15), $r['order']);
        }
    }

    public function test_without_a_start_point_the_first_stop_stays_first(): void
    {
        $r = $this->optimizer->optimize(null, null, $this->points([[0, 5], [0, 1], [0, 4], [0, 2]]));
        $this->assertSame(1, $r['order'][0]);
    }
}
