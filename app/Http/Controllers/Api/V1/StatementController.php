<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\LedgerRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ApproveBatchStatementsRequest;
use App\Http\Requests\Api\V1\ApproveStatementRequest;
use App\Http\Requests\Api\V1\GenerateStatementsRequest;
use App\Http\Requests\Api\V1\IndexStatementRequest;
use App\Http\Requests\Api\V1\ReopenStatementRequest;
use App\Http\Requests\Api\V1\SendStatementsRequest;
use App\Http\Resources\Api\V1\StatementActionResource;
use App\Http\Resources\Api\V1\UnitStatementDetailResource;
use App\Http\Resources\Api\V1\UnitStatementResource;
use App\Models\UnitStatement;
use App\Services\StatementPdfService;
use App\Services\UnitStatementService;
use App\Support\AuditMonth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StatementController extends Controller
{
    public function __construct(
        private readonly UnitStatementService $statements,
        private readonly StatementPdfService $pdf,
    ) {}

    /**
     * List statements
     *
     * Staff see every statement; drafts carry live numbers (`is_live: true`). Partners only see their own approved or sent statements.
     * Money values are floats with 2 decimals: do not re-sum them client-side.
     */
    public function index(IndexStatementRequest $request): AnonymousResourceCollection
    {
        return UnitStatementResource::collection($this->statements->paginate($request->user(), $request->validated()));
    }

    /**
     * Get a statement
     *
     * `breakdown` is the exact content printed on the PDF (live for drafts, frozen once approved).
     */
    public function show(Request $request, int $statement): UnitStatementDetailResource
    {
        return new UnitStatementDetailResource($this->statements->detail($request->user(), $statement));
    }

    /**
     * Generate draft statements for a month
     *
     * Only months that have ended (`422` `month_not_ended`). Optionally posts the `flat_monthly` rule rows first (default `true`).
     * Creates a draft for every unit that has ledger activity that month. Existing and approved statements are never touched.
     * Response: `{ audit_month, created, existing, locked, skipped_empty, monthly_rows }`.
     */
    public function generate(GenerateStatementsRequest $request): StatementActionResource
    {
        return new StatementActionResource($this->statements->generate(
            AuditMonth::normalize($request->validated('audit_month')),
            $request->validated('unit_id'),
            $request->boolean('include_monthly_rows', true),
        ));
    }

    /**
     * Approve a statement
     *
     * Send the net profit the reviewer saw as `expected_net_profit`. `422` `missing_required_entries` while electric or water
     * has no row (a ₱0 row counts); `409` `statement_changed` (with `current`) when the live figure differs; `409` when not a draft.
     * Approval freezes the numbers, locks the unit-month and queues the PDF.
     */
    public function approve(ApproveStatementRequest $request, UnitStatement $statement): UnitStatementDetailResource
    {
        $this->statements->approve(
            $statement,
            $request->user(),
            $request->validated('expected_net_profit'),
            $request->validated('expected_partner_share'),
            $request->validated('expected_remittance'),
        );

        return new UnitStatementDetailResource($this->statements->detail($request->user(), $statement->getKey()));
    }

    /**
     * Approve many statements
     *
     * Each item is independent: failures are reported per item and never block the rest.
     * Response: `{ approved, failed, results: [{ statement_id, status, code?, message?, missing?, current? }] }`.
     */
    public function approveBatch(ApproveBatchStatementsRequest $request): StatementActionResource
    {
        return new StatementActionResource($this->statements->approveBatch($request->user(), $request->validated('items')));
    }

    /**
     * Reopen an approved statement
     *
     * Only approved, unsent statements. Sent statements are final (`409` `statement_sent`): post an adjustment instead.
     * The PDF is deleted and the statement returns to draft. `reason` is recorded.
     */
    public function reopen(ReopenStatementRequest $request, UnitStatement $statement): UnitStatementDetailResource
    {
        $this->statements->reopen($statement, $request->user(), $request->validated('reason'));

        return new UnitStatementDetailResource($this->statements->detail($request->user(), $statement->getKey()));
    }

    /**
     * Email approved statements to partners
     *
     * Queues one email per partner containing all of their approved, unsent statements for the month. KM-owned units are skipped.
     * Response: `{ audit_month, partners_queued, statements_queued, internal_units_skipped, partners_with_drafts }`.
     */
    public function send(SendStatementsRequest $request): StatementActionResource
    {
        return new StatementActionResource($this->statements->queueSend(
            AuditMonth::normalize($request->validated('audit_month')),
            $request->validated('partner_id'),
        ));
    }

    /**
     * Get a PDF download link
     *
     * A signed URL valid for a few minutes. `409` `pdf_pending` right after approval (the PDF renders in the background), `422` for drafts.
     * Response: `{ url, filename, expires_at }`.
     */
    public function pdfUrl(Request $request, int $statement): StatementActionResource
    {
        $row = $this->statements->findVisible($request->user(), $statement);

        if ($row->status === 'draft') {
            throw new LedgerRuleException('Only approved statements have a PDF.', 'statement_not_approved');
        }

        if ($row->pdf_path === null) {
            throw new LedgerRuleException('The PDF is still being generated. Try again in a few seconds.', 'pdf_pending', [], 409);
        }

        $filename = $this->pdf->filename($row);
        $expires = now()->addMinutes((int) config('statements.url_ttl_minutes'));

        $url = $this->pdf->disk()->temporaryUrl($row->pdf_path, $expires, [
            'ResponseContentDisposition' => 'attachment; filename="'.$filename.'"',
            'ResponseContentType' => 'application/pdf',
        ]);

        return new StatementActionResource(['url' => $url, 'filename' => $filename, 'expires_at' => $expires->toIso8601String()]);
    }
}