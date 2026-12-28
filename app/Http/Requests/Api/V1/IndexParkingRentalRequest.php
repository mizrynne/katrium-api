<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ParkingRental;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexParkingRentalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['view:bookings', 'manage:bookings', 'view:financials', 'manage:financials']) ?? false;
    }

    public function rules(): array
    {
        return [
            'parking_slot_id' => ['sometimes', 'integer', 'min:1'],
            'property_id' => ['sometimes', 'integer', 'min:1'],
            'unit_id' => ['sometimes', 'integer', 'min:1'],
            'booking_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(ParkingRental::STATUSES)],
            'rental_type' => ['sometimes', Rule::in(ParkingRental::RENTAL_TYPES)],
            'payment_status' => ['sometimes', Rule::in(ParkingRental::PAYMENT_STATUSES)],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'search' => ['sometimes', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(['starts_at', '-starts_at', 'ends_at', '-ends_at', 'created_at', '-created_at'])],
            'per_page' => ['sometimes', 'integer', 'between:1,200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}