<?php

namespace Tests\Unit;

use App\Services\Discounts\DiscountService;
use PHPUnit\Framework\TestCase;

class AllocationTest extends TestCase
{
    public function test_allocation_always_sums_to_the_amount_and_never_exceeds_a_line(): void
    {
        $svc = new DiscountService();
        mt_srand(42);
        for ($i = 0; $i < 300; $i++) {
            $weights = [];
            for ($k = 0, $n = mt_rand(1, 6); $k < $n; $k++) {
                $weights[$k] = mt_rand(1, 500000);
            }
            $amount = mt_rand(1, array_sum($weights));
            $alloc = $svc->allocate($amount, $weights);
            $this->assertSame($amount, array_sum($alloc), 'rounding must not lose or invent money');
            foreach ($alloc as $idx => $share) {
                $this->assertLessThanOrEqual($weights[$idx], $share);
                $this->assertGreaterThanOrEqual(0, $share);
            }
        }
    }

    public function test_zero_and_empty_inputs(): void
    {
        $svc = new DiscountService();
        $this->assertSame([], $svc->allocate(0, [0 => 100]));
        $this->assertSame([], $svc->allocate(100, []));
        $this->assertSame([], $svc->allocate(100, [0 => 0]));
    }

    public function test_even_split(): void
    {
        $this->assertSame([0 => 50, 1 => 50], (new DiscountService())->allocate(100, [0 => 100, 1 => 100]));
    }
}
