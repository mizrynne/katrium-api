<?php

namespace App\Services\Pricing;

use App\Exceptions\BookingRuleException;
use App\Models\Unit;

/**
 * Guest and pet limits of one unit, for direct bookings only (OTA stays are already vetted by the channel).
 * Pure: reads the unit's attributes, touches no database.
 */
final class OccupancyValidator
{
    /** @throws BookingRuleException */
    public function validate(Unit $unit, int $adults, int $children, int $infants, int $pets): void
    {
        $missing = $unit->missingDirectBookingConfig();

        if ($missing !== []) {
            $message = 'This unit is not set up for direct bookings yet. Missing: '.implode(', ', $missing).'.';

            throw new BookingRuleException($message, 'unit_not_configured', ['unit_id' => [$message]]);
        }

        $capacity = (int) $unit->capacity;
        $maxAdults = (int) ($unit->max_adults ?? $capacity);
        $maxChildren = (int) ($unit->max_children ?? $capacity);

        $errors = [];
        $codes = [];
        $fail = function (string $code, string $field, string $message) use (&$errors, &$codes): void {
            $codes[] = $code;
            $errors[$field][] = $message;
        };

        if ($adults > $maxAdults) {
            $fail('adults_exceeded', 'num_adults', "This unit accepts at most {$maxAdults} adults.");
        }

        if ($children > $maxChildren) {
            $fail('children_exceeded', 'num_children', "This unit accepts at most {$maxChildren} children.");
        }

        if ($adults + $children > $capacity) {
            $fail('capacity_exceeded', 'num_adults', "This unit sleeps at most {$capacity} guests (infants not counted).");
        }

        if ($infants > (int) $unit->infant_capacity) {
            $fail('infants_exceeded', 'num_infants', "This unit accepts at most {$unit->infant_capacity} infants.");
        }

        if ($pets > 0 && ! $unit->allows_pets) {
            $fail('pets_not_allowed', 'num_pets', 'This unit does not allow pets.');
        } elseif ($pets > (int) $unit->pet_capacity) {
            $fail('pets_exceeded', 'num_pets', "This unit accepts at most {$unit->pet_capacity} pets.");
        }

        if ($codes !== []) {
            throw new BookingRuleException($errors[array_key_first($errors)][0], $codes[0], $errors);
        }
    }
}
