<?php

namespace App\Services;

use App\Exceptions\LedgerRuleException;
use App\Jobs\RenderStatementPdfJob;
use App\Jobs\SendPartnerStatementsJob;
use App\Models\LedgerTransaction;
use App\Models\Unit;
use App\Models\UnitStatement;
use App\Models\User;
use App\Support\AuditMonth;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class UnitStatementService
{
    private const WITH = [
        'unit:id,code,owner_code,name,property_id,partner_id,partner_share_percent',
        'unit.partner:id,name',
        'partner:id,name',
    ];

    public function __construct(
        private readonly StatementBuilder $builder,
        private readonly FinancialSummaryService $summary,
        private readonly LedgerPostingService $posting,
    ) {}

    // ------------------------------------------------------------------ reads

    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $page = UnitStatement::query()
            ->visibleTo($actor)
            ->with(self::WITH)
            ->when(isset($filters['audit_month']), fn ($q) => $q->where('audit_month', AuditMonth::normalize($filters['audit_month'])))
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['unit_id']), fn ($q) => $q->where('unit_id', $filters['unit_id']))
            ->when(isset($filters['property_id']), fn ($q) => $q->whereHas('unit', fn ($u) => $u->where('property_id', $filters['property_id'])))
            ->when(isset($filters['partner_id']), fn ($q) => $q->where(fn ($w) => $w
                ->where('partner_id', $filters['partner_id'])
                ->orWhereHas('unit', fn ($u) => $u->where('partner_id', $filters['partner_id']))))
            ->orderByDesc('audit_month')
            ->orderBy('unit_id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->withQueryString();

        $this->attachLive($page->getCollection());

        return $page;
    }

    public function findVisible(User $actor, int $id): UnitStatement
    {
        return UnitStatement::query()->visibleTo($actor)->with(self::WITH)->findOrFail($id);
    }

    public function detail(User $actor, int $id): UnitStatement
    {
        $statement = $this->findVisible($actor, $id);

        if ($statement->status === 'draft') {
            $built = $this->builder->build($statement->unit, $statement->audit_month->toDateString());
            $statement->setAttribute('live', $built['summary']);
            $statement->setAttribute('live_breakdown', $built['payload']);
        }

        return $statement;
    }

    /** Drafts are live: attach fresh numbers, one batched summary per month. */
    private function attachLive(Collection $statements): void
    {
        $statements->where('status', 'draft')
            ->groupBy(fn (UnitStatement $s) => $s->audit_month->toDateString())
            ->each(function (Collection $group, string $month): void {
                $units = Unit::query()->with('property:id,code,name')->whereIn('id', $group->pluck('unit_id'))->get();
                $live = collect($this->summary->forUnits($units, $month)['units'])->keyBy(fn (array $p) => $p['unit']['id']);

                $group->each(fn (UnitStatement $s) => $s->setAttribute('live', $live->get($s->unit_id)));
            });
    }

    // ------------------------------------------------------------------ generate

    /** @return array<string, mixed> */
    public function generate(string $month, ?int $unitId, bool $includeMonthlyRows): array
    {
        $this->assertMonthEnded($month);

        $result = [
            'audit_month' => $month,
            'created' => 0,
            'existing' => 0,
            'locked' => 0,
            'skipped_empty' => 0,
            'monthly_rows' => $includeMonthlyRows ? $this->posting->generateMonthly($month, $unitId) : null,
        ];

        Unit::query()
            ->when($unitId, fn ($q) => $q->whereKey($unitId))
            ->orderBy('id')
            ->chunkById(100, function (Collection $units) use ($month, &$result): void {
                $ids = $units->pluck('id');
                $active = LedgerTransaction::query()->active()
                    ->where('audit_month', $month)
                    ->where('treatment', '!=', 'management_only')
                    ->whereNotNull('unit_id')
                    ->distinct()->pluck('unit_id')->flip();
                $existing = UnitStatement::query()->where('audit_month', $month)->whereIn('unit_id', $ids)->get()->keyBy('unit_id');

                foreach ($units as $unit) {
                    if ($row = $existing->get($unit->id)) {
                        in_array($row->status, UnitStatement::LOCKED_STATUSES, true) ? $result['locked']++ : $result['existing']++;

                        continue;
                    }

                    if (! $active->has($unit->id)) {
                        $unit->is_active && $result['skipped_empty']++;

                        continue;
                    }

                    $statement = UnitStatement::query()->createOrFirst(
                        ['unit_id' => $unit->id, 'audit_month' => $month],
                        [
                            'status' => 'draft',
                            'partner_id' => $unit->partner_id,
                            'partner_share_percent' => $unit->partner_id ? $unit->partner_share_percent : null,
                        ],
                    );

                    $statement->wasRecentlyCreated ? $result['created']++ : $result['existing']++;
                }

                gc_collect_cycles();
            });

        return $result;
    }

    // ------------------------------------------------------------------ approve / reopen

    public function approve(UnitStatement $statement, User $actor, string|int|float $expectedNet, string|int|float|null $expectedPartnerShare = null, string|int|float|null $expectedRemittance = null,): UnitStatement
    {
        $approved = DB::transaction(function () use ($statement, $actor, $expectedNet, $expectedPartnerShare, $expectedRemittance): UnitStatement {
            $row = UnitStatement::query()->lockForUpdate()->findOrFail($statement->getKey());

            if ($row->status !== 'draft') {
                throw new ConflictHttpException("This statement is already {$row->status}.");
            }

            $month = $row->audit_month->toDateString();
            $this->assertMonthEnded($month);

            $unit = Unit::query()->findOrFail($row->unit_id);
            $built = $this->builder->build($unit, $month);

            if ($built['missing'] !== []) {
                $names = collect($built['missing'])->pluck('name')->implode(', ');
                $message = "Required monthly entries are missing: {$names}. Enter them (a ₱0 row counts) before approving.";

                throw new LedgerRuleException($message, 'missing_required_entries', ['audit_month' => [$message]], 422, ['missing' => $built['missing']]);
            }

            $c = $built['cents'];

            $changed = $c['net'] !== Money::cents($expectedNet)
                || ($expectedPartnerShare !== null && $c['partner_share'] !== Money::cents($expectedPartnerShare))
                || ($expectedRemittance !== null && $c['remittance'] !== Money::cents($expectedRemittance));

            if ($changed) {
                throw new LedgerRuleException(
                    'The figures changed since you reviewed this statement. Review the current numbers and approve again.',
                    'statement_changed',
                    [],
                    409,
                    ['current' => [
                        'net_profit' => Money::toFloat($c['net']),
                        'partner_share' => $c['partner_share'] === null ? null : Money::toFloat($c['partner_share']),
                        'remittance' => $c['remittance'] === null ? null : Money::toFloat($c['remittance']),
                    ]],
                );
            }

            $fmt = fn (?int $v) => $v === null ? null : Money::format($v);

            $row->forceFill([
                'status' => 'approved',
                'partner_id' => $unit->partner_id,
                'partner_share_percent' => $unit->partner_id ? $unit->partner_share_percent : null,
                'check_ins' => $c['check_ins'],
                'nights' => $c['nights'],
                'gross_income' => $fmt($c['income']),
                'total_expenses' => $fmt($c['expenses']),
                'net_profit' => $fmt($c['net']),
                'partner_share' => $fmt($c['partner_share']),
                'km_share' => $fmt($c['km_share']),
                'remittance' => $fmt($c['remittance']),
                'breakdown' => $built['payload'],
                'pdf_path' => null,
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
                'sent_at' => null,
                'send_error' => null,
            ])->save();

            return $row;
        });

        RenderStatementPdfJob::dispatch($approved->id);

        return $approved;
    }

    /**
     * Each item is approved independently; one failure never blocks the rest.
     *
     * @param  list<array{statement_id: int, expected_net_profit: mixed, expected_partner_share?: mixed, expected_remittance?: mixed}>  $items
     * @return array{approved: int, failed: int, results: list<array<string, mixed>>}
     */
    public function approveBatch(User $actor, array $items): array
    {
        $statements = UnitStatement::query()
            ->visibleTo($actor)
            ->whereIn('id', array_column($items, 'statement_id'))
            ->get()
            ->keyBy('id');
        $results = [];

        foreach ($items as $item) {
            $id = (int) $item['statement_id'];
            $statement = $statements->get($id);

            if ($statement === null) {
                $results[] = [
                    'statement_id' => $id,
                    'status' => 'failed',
                    'code' => 'statement_not_found',
                    'message' => 'Statement not found or not accessible.',
                ];

                continue;
            }

            try {
                $this->approve(
                    $statement,
                    $actor,
                    $item['expected_net_profit'],
                    $item['expected_partner_share'] ?? null,
                    $item['expected_remittance'] ?? null,
                );
                $results[] = ['statement_id' => $id, 'status' => 'approved'];
            } catch (ModelNotFoundException) {
                $results[] = [
                    'statement_id' => $id,
                    'status' => 'failed',
                    'code' => 'statement_not_found',
                    'message' => 'Statement no longer exists.',
                ];
            } catch (LedgerRuleException $e) {
                $results[] = ['statement_id' => $id, 'status' => 'failed', 'code' => $e->errorCode, 'message' => $e->getMessage()]
                    + ($e->extra['missing'] ?? null ? ['missing' => $e->extra['missing']] : [])
                    + ($e->extra['current'] ?? null ? ['current' => $e->extra['current']] : []);
            } catch (ConflictHttpException $e) {
                $results[] = ['statement_id' => $id, 'status' => 'failed', 'code' => 'statement_not_draft', 'message' => $e->getMessage()];
            }

            gc_collect_cycles();
        }

        $approved = count(array_filter($results, fn (array $r) => $r['status'] === 'approved'));

        return ['approved' => $approved, 'failed' => count($results) - $approved, 'results' => $results];
    }

    public function reopen(UnitStatement $statement, User $actor, string $reason): UnitStatement
    {
        $oldPath = null;

        $row = DB::transaction(function () use ($statement, $actor, $reason, &$oldPath): UnitStatement {
            $row = UnitStatement::query()->lockForUpdate()->findOrFail($statement->getKey());

            if ($row->status === 'sent') {
                throw new LedgerRuleException(
                    'This statement was already sent and is final. Post an adjustment in an open month instead.',
                    'statement_sent', [], 409,
                );
            }

            if ($row->status !== 'approved') {
                throw new ConflictHttpException('Only approved statements can be reopened.');
            }

            $oldPath = $row->pdf_path;

            $row->forceFill([
                'status' => 'draft',
                'partner_share_percent' => null,
                'check_ins' => 0, 'nights' => 0,
                'gross_income' => 0, 'total_expenses' => 0, 'net_profit' => 0,
                'partner_share' => null, 'km_share' => null, 'remittance' => null,
                'breakdown' => null, 'pdf_path' => null,
                'approved_by' => null, 'approved_at' => null, 'sent_at' => null, 'send_error' => null,
                'reopened_by' => $actor->getKey(), 'reopened_at' => now(), 'reopen_reason' => $reason,
            ])->save();

            return $row;
        });

        if ($oldPath !== null) {
            try {
                Storage::disk(config('statements.disk'))->delete($oldPath);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $row;
    }

    // ------------------------------------------------------------------ send

    /** @return array<string, mixed> */
    public function queueSend(string $month, ?int $partnerId): array
    {
        $approved = UnitStatement::query()
            ->where('audit_month', $month)
            ->where('status', 'approved')
            ->when($partnerId, fn ($q) => $q->where('partner_id', $partnerId))
            ->get(['id', 'unit_id', 'partner_id']);

        $byPartner = $approved->whereNotNull('partner_id')->groupBy('partner_id');

        $drafts = $byPartner->isEmpty() ? collect() : UnitStatement::query()
            ->where('audit_month', $month)
            ->where('status', 'draft')
            ->whereHas('unit', fn ($u) => $u->whereIn('partner_id', $byPartner->keys()))
            ->with('unit:id,partner_id')
            ->get()
            ->groupBy(fn (UnitStatement $s) => $s->unit->partner_id);

        $names = User::query()->whereIn('id', $byPartner->keys())->pluck('name', 'id');

        foreach ($byPartner->keys() as $id) {
            SendPartnerStatementsJob::dispatch((int) $id, $month);
        }

        return [
            'audit_month' => $month,
            'partners_queued' => $byPartner->count(),
            'statements_queued' => $byPartner->flatten(1)->count(),
            'internal_units_skipped' => $approved->whereNull('partner_id')->count(),
            'partners_with_drafts' => $drafts->map(fn (Collection $g, int $pid) => [
                'partner_id' => $pid,
                'name' => $names[$pid] ?? null,
                'draft_units' => $g->count(),
            ])->values()->all(),
        ];
    }

    // ------------------------------------------------------------------ helpers

    private function assertMonthEnded(string $month): void
    {
        if ($month >= AuditMonth::current()) {
            $message = 'Only months that have ended can be generated or approved.';

            throw new LedgerRuleException($message, 'month_not_ended', ['audit_month' => [$message]]);
        }
    }
}