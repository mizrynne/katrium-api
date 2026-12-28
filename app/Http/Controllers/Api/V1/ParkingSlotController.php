<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\GenerateParkingDuesRequest;
use App\Http\Requests\Api\V1\IndexParkingSlotRequest;
use App\Http\Requests\Api\V1\StoreParkingSlotRequest;
use App\Http\Requests\Api\V1\UpdateParkingSlotRequest;
use App\Http\Resources\Api\V1\ParkingSlotResource;
use App\Models\ParkingSlot;
use App\Services\ParkingSlotService;
use App\Support\PartnerScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ParkingSlotController extends Controller
{
    public function __construct(private readonly ParkingSlotService $slots) {}

    /**
     * List parking slots
     *
     * Staff see every parking slot; Business Partners only see slots tied to units they own.
     */
    public function index(IndexParkingSlotRequest $request): AnonymousResourceCollection
    {
        return ParkingSlotResource::collection(
            $this->slots->paginate($request->user(), $request->validated())
        )->additional(['success' => true]);
    }

    /**
     * Create a parking slot
     */
    public function store(StoreParkingSlotRequest $request): JsonResponse
    {
        $slot = $this->slots->create($request->validated());

        return (new ParkingSlotResource($slot))
            ->additional(['success' => true, 'message' => 'Parking slot created.'])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Get a parking slot
     *
     * Returns 404 when a Business Partner does not own the tied unit (or for standalone KM slots).
     */
    public function show(Request $request, int $parkingSlot): ParkingSlotResource
    {
        return (new ParkingSlotResource($this->slots->show($request->user(), $parkingSlot)))
            ->additional(['success' => true]);
    }

    /**
     * Update a parking slot
     *
     * property_id cannot change. Reassigning unit_id is blocked (409) once rentals or ledger rows exist.
     */
    public function update(UpdateParkingSlotRequest $request, ParkingSlot $parkingSlot): ParkingSlotResource
    {
        return (new ParkingSlotResource($this->slots->update($parkingSlot, $request->validated())))
            ->additional(['success' => true, 'message' => 'Parking slot updated.']);
    }

    /**
     * Archive a parking slot
     *
     * Soft-deactivates the slot (is_active = false). Blocked (409) while confirmed upcoming rentals exist.
     */
    public function destroy(Request $request, ParkingSlot $parkingSlot): ParkingSlotResource
    {
        abort_unless($request->user()->can('manage:units') && ! PartnerScope::applies($request->user()), 403);

        return (new ParkingSlotResource($this->slots->archive($parkingSlot)))
            ->additional(['success' => true, 'message' => 'Parking slot archived.']);
    }

    /**
     * Generate monthly parking dues
     *
     * Posts flat monthly parking-dues-owner rows for active slots with monthly_dues configured.
     * Safe to repeat; locked unit-months are skipped.
     */
    public function generateDues(GenerateParkingDuesRequest $request): JsonResponse
    {
        $result = $this->slots->generateMonthlyDues(
            $request->user(),
            (string) $request->validated('audit_month'),
            $request->validated('parking_slot_id'),
        );

        return response()->json(['success' => true, 'data' => $result]);
    }
}