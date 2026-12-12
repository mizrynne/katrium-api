<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One unit's month. Money values are floats with 2 decimals; do not re-sum them client-side, use the totals.
 *
 * @property array<string, mixed> $resource
 */
class UnitFinancialSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}