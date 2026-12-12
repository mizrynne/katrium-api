<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexFinancialSummaryRequest;
use App\Http\Resources\Api\V1\UnitFinancialSummaryResource;
use App\Services\FinancialSummaryService;
use App\Support\AuditMonth;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FinancialSummaryController extends Controller
{
    public function __construct(private readonly FinancialSummaryService $summary) {}

    /**
     * Monthly financial summary per unit
     *
     * Gross Income − Total Expenses = Net Profit, then the partner/KM split and the owner remittance
     * (`remittance = partner_share + add-backs + settlement credits − settlement debits`). KM-owned units have
     * `partner_share` and `remittance` = `null`. Staff also get `missing_required_categories` (e.g. electric, water).
     * Partners only receive their own units for months whose statement is approved or sent.
     * `totals` is returned beside `data` and must be used instead of re-summing floats.
     */
    public function __invoke(IndexFinancialSummaryRequest $request): AnonymousResourceCollection
    {
        $month = AuditMonth::normalize($request->validated('audit_month'));
        $result = $this->summary->forMonth($request->user(), $month, $request->validated());

        return UnitFinancialSummaryResource::collection($result['units'])
            ->additional(['audit_month' => $month, 'totals' => $result['totals']]);
    }
}