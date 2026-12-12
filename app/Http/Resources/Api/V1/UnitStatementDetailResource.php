<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;

/** @mixin \App\Models\UnitStatement */
class UnitStatementDetailResource extends UnitStatementResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'breakdown' => $this->status === 'draft' ? $this->getAttribute('live_breakdown') : $this->breakdown,
        ];
    }
}