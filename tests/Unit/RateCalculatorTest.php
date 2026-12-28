<?php

namespace Tests\Unit;

use App\Models\Unit;
use App\Services\Pricing\RateCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RateCalculatorTest extends TestCase
{
    private function unit(array $attrs = []): Unit
    {
        return (new Unit)->forceFill($attrs + [
            'base_rate' => '2000.00', 'base_pax' => 4, 'extra_pax_rate' => '200.00',
            'capacity' => 7, 'max_adults' => 7, 'max_children' => 3, 'infant_capacity' => 2,
            'allows_pets' => false, 'pet_capacity' => 0, 'pet_rate' => null, 'pet_fee_type' => null,
        ]);
    }

    public function test_six_adults_for_two_nights_is_4800(): void
    {
        $q = (new RateCalculator)->quote($this->unit(), 2, 6, 0, 0, 0);

        $this->assertSame(480000, $q['total_cents']);
        $this->assertSame('4800.00', $q['breakdown']['total']);
        $this->assertSame(2, $q['breakdown']['guests']['extra_pax']);
        $this->assertSame(['nightly', 'extra_pax'], array_column($q['breakdown']['lines'], 'type'));
    }

    public function test_seven_adults_for_three_nights_is_7800(): void
    {
        $q = (new RateCalculator)->quote($this->unit(), 3, 7, 0, 0, 0);

        $this->assertSame(780000, $q['total_cents']);
    }

    public function test_guests_within_base_pax_pay_no_surcharge(): void
    {
        $q = (new RateCalculator)->quote($this->unit(), 2, 4, 0, 0, 0);

        $this->assertSame(400000, $q['total_cents']);
        $this->assertSame(['nightly'], array_column($q['breakdown']['lines'], 'type'));
    }

    public function test_children_count_toward_base_pax_but_infants_are_free(): void
    {
        $q = (new RateCalculator)->quote($this->unit(), 1, 3, 2, 2, 0);   // 5 billable, 2 infants free

        $this->assertSame(1, $q['breakdown']['guests']['extra_pax']);
        $this->assertSame(220000, $q['total_cents']);
    }

    public function test_a_zero_extra_pax_rate_adds_no_line(): void
    {
        $q = (new RateCalculator)->quote($this->unit(['extra_pax_rate' => '0.00']), 2, 7, 0, 0, 0);

        $this->assertSame(400000, $q['total_cents']);
        $this->assertSame(['nightly'], array_column($q['breakdown']['lines'], 'type'));
    }

    #[DataProvider('petModes')]
    public function test_pet_fee_modes(string $mode, int $expectedPetCents): void
    {
        $unit = $this->unit(['allows_pets' => true, 'pet_capacity' => 3, 'pet_rate' => '500.00', 'pet_fee_type' => $mode]);

        $q = (new RateCalculator)->quote($unit, 3, 2, 0, 0, 2);   // 2 pets, 3 nights

        $this->assertSame($expectedPetCents, $q['pet_cents']);
        $this->assertSame(600000, $q['room_cents']);              // pet fee never mixes into the room figure
        $this->assertSame(600000 + $expectedPetCents, $q['total_cents']);
        $this->assertSame($mode, $q['breakdown']['lines'][1]['pet_fee_type']);
    }

    public static function petModes(): array
    {
        return [
            'flat per booking' => ['flat_per_booking', 50000],
            'flat per night' => ['flat_per_night', 150000],
            'flat per pet' => ['flat_per_pet', 100000],
            'per pet per night' => ['per_pet_per_night', 300000],
        ];
    }

    public function test_no_pet_line_without_pets(): void
    {
        $unit = $this->unit(['allows_pets' => true, 'pet_capacity' => 2, 'pet_rate' => '500.00', 'pet_fee_type' => 'flat_per_booking']);

        $q = (new RateCalculator)->quote($unit, 2, 2, 0, 0, 0);

        $this->assertSame(0, $q['pet_cents']);
        $this->assertSame('0.00', $q['breakdown']['pet_total']);
    }

    public function test_centavo_amounts_stay_exact(): void
    {
        $q = (new RateCalculator)->quote($this->unit(['base_rate' => '1234.56', 'extra_pax_rate' => '0.07']), 3, 5, 0, 0, 0);

        // 3 x 1234.56 = 3703.68 ; 1 extra guest x 0.07 x 3 = 0.21
        $this->assertSame(370389, $q['total_cents']);
    }

    public function test_zero_nights_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new RateCalculator)->quote($this->unit(), 0, 2, 0, 0, 0);
    }
}
