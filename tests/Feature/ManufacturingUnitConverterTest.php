<?php

namespace Tests\Feature;

use App\Manufacturing\Services\ManufacturingUnitConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ManufacturingUnitConverterTest extends TestCase
{
    #[DataProvider('compatibleConversions')]
    public function test_it_converts_compatible_units(
        float $quantity,
        string $from,
        string $to,
        float $expected,
    ): void {
        $this->assertEqualsWithDelta(
            $expected,
            ManufacturingUnitConverter::convert($quantity, $from, $to),
            0.000001,
        );
    }

    public static function compatibleConversions(): array
    {
        return [
            'liters to milliliters' => [1.5, 'L', 'ML', 1500],
            'kilograms to grams' => [2, 'kg', 'g', 2000],
            'meters to centimeters' => [1.25, 'm', 'cm', 125],
            'millimeters to meters' => [1250, 'mm', 'm', 1.25],
            'square centimeters to square meters' => [10000, 'cm2', 'm2', 1],
            'cubic meters to cubic centimeters' => [0.002, 'm3', 'cm3', 2000],
            'cubic centimeters to liters' => [1500, 'cm3', 'L', 1.5],
            'grams to kilograms' => [1750, 'g', 'kg', 1.75],
            'same custom unit' => [3, 'roll', 'ROLL', 3],
        ];
    }

    public function test_it_uses_the_configured_pack_ratio_for_custom_units(): void
    {
        $this->assertEqualsWithDelta(
            2,
            ManufacturingUnitConverter::convert(24, 'piece', 'box', 'piece', 'box', 12),
            0.000001,
        );
    }

    public function test_it_rejects_incompatible_units(): void
    {
        $this->expectException(RuntimeException::class);
        ManufacturingUnitConverter::convert(1, 'kg', 'L');
    }

    public function test_it_does_not_assume_a_conversion_factor_for_packaging_units(): void
    {
        $this->expectException(RuntimeException::class);
        ManufacturingUnitConverter::convert(12, 'piece', 'box');
    }
}
