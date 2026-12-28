<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ParkingRental;
use App\Models\ParkingSlot;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreParkingRentalRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('manage:bookings') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return [
            'parking_slot_id' => ['required', 'integer', Rule::exists('parking_slots', 'id')->where('is_active', true)],
            'booking_id' => ['nullable', 'integer', 'exists:bookings,id'],
            'renter_name' => ['required', 'string', 'max:150'],
            'renter_contact' => ['nullable', 'string', 'max:100'],
            'vehicle_details' => ['nullable', 'array'],
            'vehicle_details.model' => ['nullable', 'string', 'max:80'],
            'vehicle_details.color' => ['nullable', 'string', 'max:40'],
            'vehicle_details.plate_number' => ['nullable', 'string', 'max:30'],
            'rental_type' => ['required', Rule::in(ParkingRental::RENTAL_TYPES)],
            'starts_at' => ['required', 'date_format:Y-m-d'],
            'ends_at' => ['required', 'date_format:Y-m-d', 'after:starts_at'],
            'total_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'payment_status' => ['sometimes', Rule::in(ParkingRental::PAYMENT_STATUSES)],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['parking_slot_id', 'rental_type', 'total_amount'])) {
                return;
            }

            if ($this->input('total_amount') !== null) {
                return;
            }

            $type = $this->input('rental_type');
            if ($type === 'custom') {
                $validator->errors()->add('total_amount', 'total_amount is required for custom parking rentals.');

                return;
            }

            if ($type === 'monthly') {
                $slot = ParkingSlot::query()->find($this->input('parking_slot_id'));
                if ($slot !== null && $slot->default_monthly_rate === null) {
                    $validator->errors()->add('total_amount', 'This slot has no default monthly rate. Provide total_amount.');
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'parking_slot_id.exists' => 'The parking slot does not exist or is inactive.',
            'ends_at.after' => 'ends_at must be after starts_at.',
        ];
    }
}