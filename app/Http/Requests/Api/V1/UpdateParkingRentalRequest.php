<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ParkingRental;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateParkingRentalRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('manage:bookings') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return [
            'parking_slot_id' => ['prohibited'],
            'booking_id' => ['sometimes', 'nullable', 'integer', 'exists:bookings,id'],
            'renter_name' => ['sometimes', 'required', 'string', 'max:150'],
            'renter_contact' => ['sometimes', 'nullable', 'string', 'max:100'],
            'vehicle_details' => ['sometimes', 'nullable', 'array'],
            'vehicle_details.model' => ['nullable', 'string', 'max:80'],
            'vehicle_details.color' => ['nullable', 'string', 'max:40'],
            'vehicle_details.plate_number' => ['nullable', 'string', 'max:30'],
            'rental_type' => ['sometimes', Rule::in(ParkingRental::RENTAL_TYPES)],
            'starts_at' => ['sometimes', 'date_format:Y-m-d'],
            'ends_at' => ['sometimes', 'date_format:Y-m-d'],
            'total_amount' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'payment_status' => ['sometimes', Rule::in(ParkingRental::PAYMENT_STATUSES)],
            'payment_method' => ['sometimes', 'nullable', 'string', 'max:40'],
            'reference_no' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', Rule::in(ParkingRental::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->hasAny(['starts_at', 'ends_at']) || $validator->errors()->hasAny(['starts_at', 'ends_at'])) {
                return;
            }

            /** @var ParkingRental $rental */
            $rental = $this->route('parkingRental');
            $startsAt = (string) $this->input('starts_at', $rental->starts_at->toDateString());
            $endsAt = (string) $this->input('ends_at', $rental->ends_at->toDateString());

            if ($endsAt <= $startsAt) {
                $validator->errors()->add('ends_at', 'ends_at must be after starts_at.');
            }
        }];
    }
}