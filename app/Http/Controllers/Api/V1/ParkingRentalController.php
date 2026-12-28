<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexParkingRentalRequest;
use App\Http\Requests\Api\V1\StoreParkingRentalRequest;
use App\Http\Requests\Api\V1\UpdateParkingRentalRequest;
use App\Http\Resources\Api\V1\ParkingRentalResource;
use App\Models\ParkingRental;
use App\Services\ParkingRentalService;
use App\Support\PartnerScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ParkingRentalController extends Controller
{
    public function __construct(private readonly ParkingRentalService $rentals) {}

    /**
     * List parking rentals
     *
     * Staff see all rentals; Business Partners only see rentals on slots tied to units they own,
     * with contact/payment/reference fields redacted.
     */
    public function index(IndexParkingRentalRequest $request): AnonymousResourceCollection
    {
        return ParkingRentalResource::collection(
            $this->rentals->paginate($request->user(), $request->validated())
        )->additional(['success' => true]);
    }

    /**
     * Create a parking rental
     *
     * Half-open date range [starts_at, ends_at). Revenue prorates across months via Option A
     * integer-centavo bucketing and posts to the slot's owner unit (or standalone Overall P&L).
     */
    public function store(StoreParkingRentalRequest $request): JsonResponse
    {
        $rental = $this->rentals->create($request->user(), $request->validated());

        return (new ParkingRentalResource($rental))
            ->additional(['success' => true, 'message' => 'Parking rental created.'])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Get a parking rental
     *
     * Returns 404 when the caller cannot view the rental's parking slot.
     */
    public function show(Request $request, int $parkingRental): ParkingRentalResource
    {
        return (new ParkingRentalResource($this->rentals->show($request->user(), $parkingRental)))
            ->additional(['success' => true]);
    }

    /**
     * Update a parking rental
     *
     * Re-syncs open pk: ledger rows; locked months stay untouched and receive adj: deltas instead.
     */
    public function update(UpdateParkingRentalRequest $request, ParkingRental $parkingRental): ParkingRentalResource
    {
        return (new ParkingRentalResource($this->rentals->update($request->user(), $parkingRental, $request->validated())))
            ->additional(['success' => true, 'message' => 'Parking rental updated.']);
    }

    /**
     * Cancel a parking rental
     *
     * Sets status to cancelled (idempotent). Unlocked pk: ledger rows are auto-voided;
     * locked months post an offsetting adj: reversal in the earliest open month.
     */
    public function destroy(Request $request, ParkingRental $parkingRental): ParkingRentalResource
    {
        abort_unless($request->user()->can('manage:bookings') && ! PartnerScope::applies($request->user()), 403);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return (new ParkingRentalResource($this->rentals->cancel($request->user(), $parkingRental, $data['reason'] ?? null)))
            ->additional(['success' => true, 'message' => 'Parking rental cancelled.']);
    }
}