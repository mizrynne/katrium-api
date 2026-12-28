<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class ParkingOverlapException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, mixed>|null  $conflict
     */
    public function __construct(
        string $message,
        public readonly array $errors = [],
        public readonly ?array $conflict = null,
    ) {
        parent::__construct($message);
    }

    public static function causedBy(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());

        return $sqlState === '23P01'
            && str_contains($e->getMessage(), 'parking_rentals_no_overlap_excl');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'parking_overlap',
            'message' => $this->getMessage(),
            'errors' => $this->errors,
            'conflict' => $this->conflict,
        ], 422);
    }
}