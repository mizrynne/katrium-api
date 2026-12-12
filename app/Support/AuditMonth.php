<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;
use Closure;

final class AuditMonth
{
    public static function valid(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(0[1-9]|1[0-2])(?:-(\d{2}))?$/', $value, $m)) {
            return false;
        }

        return ! isset($m[3]) || checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** "2026-04" or any "2026-04-xx" becomes "2026-04-01". Call only on valid input. */
    public static function normalize(string|CarbonInterface $value): string
    {
        return $value instanceof CarbonInterface
            ? $value->copy()->startOfMonth()->toDateString()
            : substr($value, 0, 7).'-01';
    }

    /** First day of the current month in the business timezone. */
    public static function current(): string
    {
        return now(config('katrium.timezone'))->startOfMonth()->toDateString();
    }

    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! self::valid($value)) {
                $fail('The :attribute must be a month (YYYY-MM) or a date (YYYY-MM-DD).');
            }
        };
    }
}