<?php

namespace App\Manufacturing\Services;

use RuntimeException;

final class ManufacturingCostCalculator
{
    public static function machineCost(float $minutes, float $hourlyRate): float
    {
        if (!is_finite($minutes) || $minutes <= 0) {
            throw new RuntimeException('Actual operation minutes must be greater than zero.');
        }

        if (!is_finite($hourlyRate) || $hourlyRate <= 0) {
            throw new RuntimeException('Configure a positive hourly rate for the assigned equipment before recording machine time.');
        }

        return round(($minutes / 60) * $hourlyRate, 6, PHP_ROUND_HALF_UP);
    }
}
