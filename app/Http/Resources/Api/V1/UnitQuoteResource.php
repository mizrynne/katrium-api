<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Price of one direct stay. `breakdown.lines` are exactly what a booking would store; money strings carry 2 decimals.
 *
 * @property array<string, mixed> $resource
 */
class UnitQuoteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
