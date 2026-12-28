<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BulkStoreLedgerRequest;
use App\Http\Requests\Api\V1\IndexLedgerRequest;
use App\Http\Requests\Api\V1\StoreLedgerRequest;
use App\Http\Requests\Api\V1\UpdateLedgerRequest;
use App\Http\Resources\Api\V1\LedgerTransactionResource;
use App\Models\LedgerTransaction;
use App\Services\LedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Support\PartnerScope;

class LedgerController extends Controller
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * List ledger rows
     *
     * Staff see everything (voided rows with `include_voided=true`). Partners only see rows of their own units
     * in months whose statement is approved or sent. `audit_month` accepts `YYYY-MM` or `YYYY-MM-DD`.
     */
    public function index(IndexLedgerRequest $request): AnonymousResourceCollection
    {
        return LedgerTransactionResource::collection($this->ledger->paginate($request->user(), $request->validated()));
    }

    /**
     * Get a ledger row
     */
    public function show(Request $request, int $entry): LedgerTransactionResource
    {
        return new LedgerTransactionResource($this->ledger->find($request->user(), $entry));
    }

    /**
     * Create a ledger row
     *
     * `type` comes from the category; `treatment` defaults to the category's treatment and may be overridden on manual/adjustment rows.
     * `audit_month` defaults to the month of `transaction_date` (or the earliest open month after `adjusts_audit_month` for adjustments).
     * Writing into a month whose statement is approved returns `422` `period_locked`; send `adjusts_audit_month`
     * to post an adjustment (may be negative) in an open month instead.
     */
    public function store(StoreLedgerRequest $request): JsonResponse
    {
        $rows = $this->ledger->createMany($request->user(), [$request->validated()]);

        return (new LedgerTransactionResource($rows->first()))->response()->setStatusCode(201);
    }

    /**
     * Create up to 100 ledger rows at once
     *
     * Atomic. Values in `defaults` fill any field a row omits (typical: `unit_id`, `category_id`, `audit_month`).
     */
    public function bulk(BulkStoreLedgerRequest $request): JsonResponse
    {
        $rows = $this->ledger->createMany($request->user(), $request->validated('rows'));

        return LedgerTransactionResource::collection($rows)->response()->setStatusCode(201);
    }

    /**
     * Update a ledger row
     *
     * Only `description`, `unit_amount`, `quantity`, `transaction_date`, `audit_month`, `channel` and (for manual/adjustment rows) `treatment` can change.
     * Voided rows (`row_voided`) and rows in locked months (`period_locked`) return `422`.
     */
    public function update(UpdateLedgerRequest $request, LedgerTransaction $entry): LedgerTransactionResource
    {
        return new LedgerTransactionResource($this->ledger->update($request->user(), $entry, $request->validated()));
    }

    /**
     * Void a ledger row
     *
     * Rows are never deleted. Voiding is idempotent. Optional body: `reason`.
     */
    public function destroy(Request $request, LedgerTransaction $entry): LedgerTransactionResource
    {
        abort_unless($request->user()->can('manage:financials') && ! PartnerScope::applies($request->user()), 403);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return new LedgerTransactionResource($this->ledger->void($request->user(), $entry, $data['reason'] ?? null));
    }
}