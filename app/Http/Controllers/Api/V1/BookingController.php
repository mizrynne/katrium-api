<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexBookingRequest;
use App\Http\Requests\Api\V1\StoreBookingRequest;
use App\Http\Requests\Api\V1\UpdateBookingRequest;
use App\Http\Resources\Api\V1\BookingResource;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BookingController extends Controller
{
    public function __construct(private readonly BookingService $bookings) {}

    /**
     * List bookings
     *
     * Staff (Superadmin, Manager) see everything; Business Partners only bookings in units they own.
     * Guest `email`/`phone`, `channel_confirmation_code` and `sync.beds24_booking_id`/`sync.error` are `null`
     * unless the caller has `manage:bookings`; guest `tag`/`total_stays` are `null` unless the caller has
     * `manage:guests`. Use `from`/`to` for the calendar window (overlap semantics).
     */
    public function index(IndexBookingRequest $request): AnonymousResourceCollection
    {
        return BookingResource::collection($this->bookings->paginate($request->user(), $request->validated()))
            ->additional(['success' => true]);
    }

    /** @return list<array<string, mixed>> */
    private function bookingWarnings(Booking $booking, ?User $user): array
    {
        if (! $user?->can('manage:bookings')) {
            return [];
        }

        $guest = $booking->relationLoaded('guest') ? $booking->guest : $booking->guest()->first();

        if (! $guest?->is_blacklisted) {
            return [];
        }

        $warning = [
            'code' => 'guest_blacklisted',
            'message' => 'This guest is blacklisted. Review their violation history before check-in.',
            'guest_id' => $guest->id,
        ];

        if ($user->can('manage:guests') && filled($guest->blacklist_reason)) {
            $warning['reason'] = $guest->blacklist_reason;
        }

        return [$warning];
    }

    /**
     * Create a booking
     *
     * Link an existing guest (`guest_id`) or create/match one inline (`guest`, deduplicated by email then phone).
     * `check_in`/`check_out` accept a date (`YYYY-MM-DD`, property default times applied) or a wall-clock
     * datetime in the property's timezone. `direct` bookings are queued for push to Beds24 (`sync.status = pending`).
     *
     * Business-rule failures return `422` with `code` = `booking_overlap` (includes `conflict`) or `invalid_stay`.
     */
    public function store(StoreBookingRequest $request): JsonResponse
    {
        $booking = $this->bookings->create($request->validated());
        $booking->loadMissing('guest');
        
        return (new BookingResource($booking))
            ->additional([
                'success' => true,
                'message' => 'Booking created.',
                'warnings' => $this->bookingWarnings($booking, $request->user()),
            ])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Get a booking
     *
     * `404` when the caller cannot see the booking's unit.
     */
    public function show(Request $request, Booking $booking): BookingResource
    {
        $this->authorizeVisibility($request, $booking);

        return (new BookingResource($this->bookings->hydrate($booking)))
            ->additional(['success' => true]);
    }

    /**
     * Update a booking
     *
     * Bookings imported from an OTA are channel-managed: editing `unit_id`, `check_in`, `check_out`, `status`
     * or `total_price` returns `422` with `code = ota_booking_locked`. Changing a direct booking re-queues the Beds24 sync.
     * `404` when the caller cannot see the booking's unit.
     */
    public function update(UpdateBookingRequest $request, Booking $booking): BookingResource
    {
        $this->authorizeVisibility($request, $booking);
    
        $previousGuestId = $booking->guest_id;
        $updated = $this->bookings->update($booking, $request->validated());
        $guestChanged = $updated->guest_id !== null && (int) $updated->guest_id !== (int) $previousGuestId;
    
        return (new BookingResource($updated))
            ->additional([
                'success' => true,
                'message' => 'Booking updated.',
                'warnings' => $guestChanged ? $this->bookingWarnings($updated, $request->user()) : [],
            ]);
    }

    /**
     * Cancel a booking
     *
     * Sets status to `canceled` (idempotent). OTA bookings must be cancelled on the channel
     * (`422`, `code = ota_cancellation_not_allowed`). `404` when the caller cannot see the booking's unit.
     */
    public function destroy(Request $request, Booking $booking): BookingResource
    {
        $this->authorizeVisibility($request, $booking);

        return (new BookingResource($this->bookings->cancel($booking)))
            ->additional(['success' => true, 'message' => 'Booking canceled.']);
    }

    /** B2: writes are scoped exactly like reads; out-of-scope rows look like they do not exist. */
    private function authorizeVisibility(Request $request, Booking $booking): void
    {
        abort_unless($this->bookings->isVisibleTo($booking, $request->user()), 404, 'Booking not found.');
    }
}