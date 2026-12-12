<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Property;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Str;

final class CodeGenerator
{
    private const STOPWORDS = ['OF', 'THE', 'AT', 'AND', 'DE', 'DEL', 'LA', 'SA', 'NG'];

    public static function propertyBase(string $name): string
    {
        $words = self::words($name);

        if ($words === []) {
            return 'PRP';
        }

        $code = count($words) === 1
            ? substr($words[0], 0, 4)
            : substr(substr($words[0], 0, 2).implode('', array_map(fn (string $w) => $w[0], array_slice($words, 1))), 0, 4);

        return str_pad($code, 3, 'X');
    }

    public static function uniquePropertyCode(string $name): string
    {
        $base = self::propertyBase($name);
        $code = $base;

        for ($n = 2; Property::query()->where('code', $code)->exists(); $n++) {
            $code = substr($base, 0, 6 - strlen((string) $n)).$n;
        }

        return $code;
    }

    public static function unitNumberFromName(string $name): string
    {
        $ascii = strtoupper(Str::ascii($name));

        if (preg_match_all('/[A-Z0-9]*\d[A-Z0-9]*/', $ascii, $m) && $m[0] !== []) {
            return substr(end($m[0]), 0, 20);
        }

        return substr(self::propertyBase($name), 0, 20);
    }

    public static function uniqueUnitNumber(int $propertyId, string $name): string
    {
        $base = self::unitNumberFromName($name);
        $candidate = $base;

        for ($n = 2; Unit::query()->where('property_id', $propertyId)->where('unit_number', $candidate)->exists(); $n++) {
            $candidate = substr($base, 0, 17)."-{$n}";
        }

        return $candidate;
    }

    public static function ownerCode(?User $partner): string
    {
        if ($partner === null) {
            return 'KM';
        }

        $initials = collect(preg_split('/[^A-Z0-9]+/', strtoupper(Str::ascii($partner->name)), -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn (string $w) => $w[0])
            ->take(3)
            ->implode('');

        return strlen($initials) >= 2 ? $initials : 'PRT';
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $all = preg_split('/[^A-Z0-9]+/', strtoupper(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $significant = array_values(array_diff($all, self::STOPWORDS));

        return $significant !== [] ? $significant : $all;
    }
}