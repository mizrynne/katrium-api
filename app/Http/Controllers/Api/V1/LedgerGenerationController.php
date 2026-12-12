<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\LedgerRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\GenerateMonthlyLedgerRequest;
use App\Http\Resources\Api\V1\LedgerGenerationResource;
use App\Services\LedgerPostingService;
use App\Support\AuditMonth;

class LedgerGenerationController extends Controller
{
    public function __construct(private readonly LedgerPostingService $posting) {}

    /**
     * Generate the monthly ledger rows
     *
     * Posts the `flat_monthly` rules (internet, subscriptions, fixed association dues) for every active unit and refreshes
     * monthly caps. Only months that have ended can be generated (`422` `month_not_ended`). Safe to repeat: existing rows are never
     * rewritten, and units whose statement is already approved are skipped. Owner-settlement rules are skipped for KM-owned units.
     */
    public function __invoke(GenerateMonthlyLedgerRequest $request): LedgerGenerationResource
    {
        $month = AuditMonth::normalize($request->validated('audit_month'));

        if ($month >= AuditMonth::current()) {
            $message = 'Only months that have ended can be generated.';

            throw new LedgerRuleException($message, 'month_not_ended', ['audit_month' => [$message]]);
        }

        return new LedgerGenerationResource(
            ['audit_month' => $month] + $this->posting->generateMonthly($month, $request->validated('unit_id'))
        );
    }
}