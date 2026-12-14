<?php

namespace Tests\Unit;

use App\Manufacturing\Services\ManufacturingCostCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ManufacturingCostCalculatorTest extends TestCase
{
    #[Test]
    public function it_calculates_machine_cost_from_actual_minutes_and_saved_hourly_rate(): void
    {
        $this->assertSame(180.0, ManufacturingCostCalculator::machineCost(90, 120));
    }

    #[Test]
    public function it_rounds_machine_cost_to_six_decimal_places(): void
    {
        $this->assertSame(0.416667, ManufacturingCostCalculator::machineCost(1, 25));
    }

    #[Test]
    public function it_rejects_non_positive_minutes_or_unconfigured_rates(): void
    {
        try {
            ManufacturingCostCalculator::machineCost(0, 25);
            $this->fail('Zero-minute logs must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('minutes', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        ManufacturingCostCalculator::machineCost(30, 0);
    }
}
