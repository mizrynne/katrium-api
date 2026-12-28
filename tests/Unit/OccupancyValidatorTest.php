<?php

namespace Tests\Unit;

use App\Exceptions\BookingRuleException;
use App\Models\Unit;
use App\Services\Pricing\OccupancyValidator;
use PHPUnit\Framework\TestCase;

class OccupancyValidatorTest extends TestCase
{
    private function unit(array $attrs = []): Unit
    {
        return (new Unit)->forceFill($attrs + [
            'base_rate' => '2000.00', 'base_pax' => 4, 'extra_pax_rate' => '200.00',
            'capacity' => 7, 'max_adults' => 7, 'max_children' => 3, 'infant_capacity' => 2,
            'allows_pets' => true, 'pet_capacity' => 2, 'pet_rate' => '500.00', 'pet_fee_type' => 'flat_per_booking',
        ]);
    }

    private function code(Unit $unit, int $a, int $c = 0, int $i = 0, int $p = 0): ?string
    {
        try {
            (new OccupancyValidator)->validate($unit, $a, $c, $i, $p);
        } catch (BookingRuleException $e) {
            return $e->errorCode;
        }

        return null;
    }

    public function test_a_valid_party_passes(): void
    {
        $this->assertNull($this->code($this->unit(), 6, 1, 2, 2));
    }

    public function test_eight_adults_are_rejected_when_the_limit_is_seven(): void
    {
        $this->assertSame('adults_exceeded', $this->code($this->unit(), 8));
    }

    public function test_children_limit(): void
    {
        $this->assertSame('children_exceeded', $this->code($this->unit(), 2, 4));
    }

    public function test_total_capacity_counts_adults_and_children_but_not_infants(): void
    {
        $unit = $this->unit(['capacity' => 6]);

        $this->assertSame('capacity_exceeded', $this->code($unit, 5, 2));
        $this->assertNull($this->code($unit, 5, 1, 2));
    }

    public function test_infant_capacity(): void
    {
        $this->assertSame('infants_exceeded', $this->code($this->unit(), 2, 0, 3));
    }

    public function test_pets(): void
    {
        $this->assertSame('pets_exceeded', $this->code($this->unit(), 2, 0, 0, 3));
        $this->assertSame('pets_not_allowed', $this->code($this->unit(['allows_pets' => false]), 2, 0, 0, 1));
    }

    public function test_null_max_adults_falls_back_to_capacity(): void
    {
        $unit = $this->unit(['max_adults' => null, 'capacity' => 5]);

        $this->assertSame('adults_exceeded', $this->code($unit, 6));
        $this->assertNull($this->code($unit, 5));
    }

    public function test_unconfigured_unit_is_rejected_and_names_the_missing_fields(): void
    {
        $unit = $this->unit(['base_pax' => null, 'extra_pax_rate' => null]);

        try {
            (new OccupancyValidator)->validate($unit, 2, 0, 0, 0);
            $this->fail('expected unit_not_configured');
        } catch (BookingRuleException $e) {
            $this->assertSame('unit_not_configured', $e->errorCode);
            $this->assertStringContainsString('base_pax, extra_pax_rate', $e->getMessage());
        }
    }

    public function test_pet_unit_without_a_rate_is_unconfigured(): void
    {
        $this->assertSame('unit_not_configured', $this->code($this->unit(['pet_rate' => null]), 2));
    }

    public function test_every_violation_is_reported_and_the_first_one_is_the_code(): void
    {
        try {
            (new OccupancyValidator)->validate($this->unit(), 9, 5, 3, 0);
            $this->fail('expected a rule exception');
        } catch (BookingRuleException $e) {
            $this->assertSame('adults_exceeded', $e->errorCode);
            $this->assertEqualsCanonicalizing(['num_adults', 'num_children', 'num_infants'], array_keys($e->errors));
        }
    }
}
