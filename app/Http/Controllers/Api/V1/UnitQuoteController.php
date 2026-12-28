<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\QuoteUnitRequest;
use App\Http\Resources\Api\V1\UnitQuoteResource;
use App\Models\Unit;
use App\Services\Pricing\BookingPricingService;
use App\Support\Money;
use App\Support\StayTime;

class UnitQuoteController extends Controller
{
    /**
     * Quote a direct stay
     *
     * Applies the unit's occupancy limits and rates (`base_rate`, `base_pax`, `extra_pax_rate`, pet fee) and returns the
     * itemised price a direct booking would be created with. Does not check availability. Business-rule failures return
     * `422` with `code` = `unit_not_configured`, `invalid_stay`, `adults_exceeded`, `children_exceeded`,
     * `capacity_exceeded`, `infants_exceeded`, `pets_not_allowed` or `pets_exceeded`.
     */
    public function __invoke(QuoteUnitRequest $request, BookingPricingService $pricing, int $unit): UnitQuoteResource
    {
        $unit = Unit::query()->visibleTo($request->user())->with('property')->findOrFail($unit);

        $checkIn = StayTime::parse($unit, $request->validated('check_in'), 'in');
        $checkOut = StayTime::parse($unit, $request->validated('check_out'), 'out');

        $quote = $pricing->quote(
            $unit, $checkIn, $checkOut,
            (int) $request->validated('adults', 1), (int) $request->validated('children', 0),
            (int) $request->validated('infants', 0), (int) $request->validated('pets', 0),
        );

        return new UnitQuoteResource([
            'unit_id' => $unit->id,
            'check_in' => $checkIn->format('Y-m-d\TH:i:s'),
            'check_out' => $checkOut->format('Y-m-d\TH:i:s'),
            'nights' => $quote['nights'],
            'total' => Money::toFloat($quote['total_cents']),
            'breakdown' => $quote['breakdown'],
        ]);
    }
}
