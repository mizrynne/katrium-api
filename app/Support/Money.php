<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/** Integer-centavo money math. Rounding is half away from zero, like Excel's ROUND. */
final class Money
{
    public static function cents(string|int|float|null $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value)) {
            return $value * 100;
        }

        if (is_float($value)) {
            return (int) round($value * 100);
        }

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $value, $m)) {
            throw new InvalidArgumentException("Invalid decimal: {$value}");
        }

        $cents = ((int) $m[2]) * 100 + (int) str_pad(substr($m[3] ?? '', 0, 2), 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }

    public static function format(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }

    public static function toFloat(int $cents): float
    {
        return $cents / 100;
    }

    /** $cents × quantity (quantity has up to 2 decimals). */
    public static function mulQty(int $cents, string|int|float $quantity): int
    {
        return self::divRound($cents * self::cents($quantity), 100);
    }

    /** $cents × percent / 100 (percent has up to 2 decimals). */
    public static function percent(int $cents, string|int|float $percent): int
    {
        return self::divRound($cents * self::cents($percent), 10000);
    }

    /** @return array{0: int, 1: int} [partner, km]; km = net − partner so the parts always add up. */
    public static function split(int $netCents, string|int|float $partnerPercent): array
    {
        $partner = self::percent($netCents, $partnerPercent);

        return [$partner, $netCents - $partner];
    }

    private static function divRound(int $num, int $den): int
    {
        return ($num < 0 ? -1 : 1) * intdiv(2 * abs($num) + $den, 2 * $den);
    }
}