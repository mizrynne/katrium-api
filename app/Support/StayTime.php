<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Unit;
use Illuminate\Support\Carbon;

/** Turns a date ("2026-12-24") or a wall-clock datetime into a stay time in the property's timezone. */
final class StayTime
{
    public static function parse(Unit $unit, string $value, string $kind): Carbon
    {
        $tz = $unit->property?->timezone ?: config('app.timezone');
        $value = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $time = $kind === 'in'
                ? ($unit->property?->check_in_time ?: config('beds24.default_check_in_time'))
                : ($unit->property?->check_out_time ?: config('beds24.default_check_out_time'));

            return Carbon::parse("{$value} {$time}", $tz);
        }

        return Carbon::parse($value, $tz)->setTimezone($tz);
    }
}
