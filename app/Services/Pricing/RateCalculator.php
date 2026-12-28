<?php

namespace App\Services\Pricing;

use App\Models\Unit;
use App\Support\Money;
use InvalidArgumentException;

/**
 * Price of one direct stay, in integer centavos. Pure: no database, no clock.
 *
 *   room      = base_rate x nights
 *   extra_pax = max(0, adults + children - base_pax) x extra_pax_rate x nights   (infants are free)
 *   pet       = pet_rate by pet_fee_type: per booking | x nights | x pets | x pets x nights
 *
 * Callers validate occupancy first (OccupancyValidator); this class assumes a configured unit.
 */
final class RateCalculator
{
    public const VERSION = 1;

    /**
     * @return array{total_cents: int, room_cents: int, pet_cents: int, breakdown: array<string, mixed>}
     */
    public function quote(Unit $unit, int $nights, int $adults, int $children, int $infants, int $pets): array
    {
        if ($nights < 1) {
            throw new InvalidArgumentException('A priced stay needs at least one night.');
        }

        $rate = Money::cents($unit->base_rate);
        $lines = [];

        $lines[] = $this->line('nightly', 'Room rate', $rate, $nights, Money::mulQty($rate, $nights));

        $billable = $adults + $children;
        $extraPax = max(0, $billable - (int) $unit->base_pax);

        if ($extraPax > 0 && Money::cents($unit->extra_pax_rate) > 0) {
            $perNight = Money::cents($unit->extra_pax_rate) * $extraPax;
            $lines[] = $this->line('extra_pax', "Extra guests ({$extraPax})", $perNight, $nights, Money::mulQty($perNight, $nights));
        }

        if ($pets > 0 && $unit->allows_pets) {
            $lines[] = $this->petLine($unit, $nights, $pets);
        }

        $room = 0;
        $petCents = 0;

        foreach ($lines as $l) {
            $cents = Money::cents($l['amount']);
            $l['type'] === 'pet' ? $petCents += $cents : $room += $cents;
        }

        return [
            'total_cents' => $room + $petCents,
            'room_cents' => $room,
            'pet_cents' => $petCents,
            'breakdown' => [
                'version' => self::VERSION,
                'nights' => $nights,
                'guests' => [
                    'adults' => $adults,
                    'children' => $children,
                    'infants' => $infants,
                    'pets' => $pets,
                    'base_pax' => (int) $unit->base_pax,
                    'extra_pax' => $extraPax,
                ],
                'lines' => $lines,
                'room_total' => Money::format($room),
                'pet_total' => Money::format($petCents),
                'total' => Money::format($room + $petCents),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function petLine(Unit $unit, int $nights, int $pets): array
    {
        $rate = Money::cents($unit->pet_rate);
        $type = (string) $unit->pet_fee_type;

        $quantity = match ($type) {
            'flat_per_booking' => 1,
            'flat_per_night' => $nights,
            'flat_per_pet' => $pets,
            'per_pet_per_night' => $pets * $nights,
            default => throw new InvalidArgumentException("Unknown pet_fee_type {$type}."),
        };

        $label = match ($type) {
            'flat_per_booking' => 'Pet fee (per stay)',
            'flat_per_night' => 'Pet fee (per night)',
            'flat_per_pet' => "Pet fee ({$pets} ".($pets === 1 ? 'pet' : 'pets').')',
            'per_pet_per_night' => "Pet fee ({$pets} ".($pets === 1 ? 'pet' : 'pets')." x {$nights} nights)",
        };

        return $this->line('pet', $label, $rate, $quantity, Money::mulQty($rate, $quantity)) + ['pet_fee_type' => $type];
    }

    /** @return array<string, mixed> */
    private function line(string $type, string $label, int $unitCents, int $quantity, int $amountCents): array
    {
        return [
            'type' => $type,
            'label' => $label,
            'unit_amount' => Money::format($unitCents),
            'quantity' => $quantity,
            'amount' => Money::format($amountCents),
        ];
    }
}
