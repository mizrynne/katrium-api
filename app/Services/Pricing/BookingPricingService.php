<?php

namespace App\Services\Pricing;

use App\Exceptions\BookingRuleException;
use App\Models\Unit;
use Carbon\CarbonInterface;

/** Occupancy rules + rate calculation for one direct stay. */
class BookingPricingService
{
    public function __construct(
        private readonly OccupancyValidator $occupancy,
        private readonly RateCalculator $calculator,
    ) {}

    public function nights(CarbonInterface $checkIn, CarbonInterface $checkOut): int
    {
        $start = $checkIn->copy()->startOfDay();
        $end = $checkOut->copy()->startOfDay();

        if ($end->lte($start)) {
            return 0;
        }

        return (int) round($start->diffInDays($end));
    }

    /**
     * @return array{nights: int, total_cents: int, room_cents: int, pet_cents: int, breakdown: array<string, mixed>}
     *
     * @throws BookingRuleException
     */
    public function quote(
        Unit $unit,
        CarbonInterface $checkIn,
        CarbonInterface $checkOut,
        int $adults,
        int $children,
        int $infants,
        int $pets,
    ): array {
        $nights = $this->nights($checkIn, $checkOut);

        if ($nights < 1) {
            $message = 'A direct booking needs at least one night.';

            throw new BookingRuleException($message, 'invalid_stay', ['check_out' => [$message]]);
        }

        $this->occupancy->validate($unit, $adults, $children, $infants, $pets);

        return ['nights' => $nights] + $this->calculator->quote($unit, $nights, $adults, $children, $infants, $pets);
    }
}
