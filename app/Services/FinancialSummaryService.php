<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\LedgerTransaction;
use App\Models\TransactionCategory;
use App\Models\Unit;
use App\Models\UnitStatement;
use App\Models\User;
use App\Support\Money;
use App\Support\PartnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The single aggregation behind dashboards and (Phase 4) statements:
 * Gross Income − Total Expenses = Net Profit, then the partner split and the remittance.
 */
class FinancialSummaryService
{
    /** @return array{units: list<array<string, mixed>>, totals: array<string, mixed>} */
    public function forMonth(User $actor, string $auditMonth, array $filters = []): array
    {
        $scoped = PartnerScope::applies($actor);

        $units = Unit::query()
            ->visibleTo($actor)
            ->with('property:id,code,name')
            ->when(isset($filters['unit_id']), fn (Builder $q) => $q->whereKey($filters['unit_id']))
            ->when(isset($filters['property_id']), fn (Builder $q) => $q->where('property_id', $filters['property_id']))
            ->when(! $scoped && isset($filters['partner_id']), fn (Builder $q) => $q->where('partner_id', $filters['partner_id']))
            ->where(fn (Builder $q) => $q->where('is_active', true)->orWhereIn('id',
                LedgerTransaction::query()->active()->where('audit_month', $auditMonth)->select('unit_id')))
            ->when($scoped, fn (Builder $q) => $q->whereIn('id',
                UnitStatement::query()->where('audit_month', $auditMonth)
                    ->whereIn('status', UnitStatement::LOCKED_STATUSES)->select('unit_id')))
            ->orderBy('property_id')
            ->orderBy('code')
            ->get();

        return $this->assemble($units, $auditMonth, $scoped);
    }

    /** System use (statements): staff-level detail for exactly these units. Also returns exact `cents` per unit id. */
    public function forUnits(Collection $units, string $auditMonth): array
    {
        return $this->assemble($units, $auditMonth, false);
    }

    private function assemble(Collection $units, string $auditMonth, bool $scoped): array
    {
        if ($units->isEmpty()) {
            return ['units' => [], 'totals' => $this->totals([]), 'cents' => []];
        }

        $ids = $units->pluck('id');
        $categories = TransactionCategory::query()->get()->keyBy('id');

        $rows = LedgerTransaction::query()->active()
            ->where('audit_month', $auditMonth)
            ->whereIn('unit_id', $ids)
            ->selectRaw('unit_id, category_id, channel, COUNT(*) AS row_count, SUM(amount) AS total')
            ->groupBy('unit_id', 'category_id', 'channel')
            ->get()
            ->groupBy('unit_id');

        $bookingStats = Booking::query()
            ->whereIn('unit_id', $ids)
            ->where('audit_month', $auditMonth)
            ->whereIn('status', ['confirmed', 'altered'])
            ->selectRaw('unit_id, COUNT(*) AS check_ins, COALESCE(SUM(check_out::date - check_in::date), 0) AS nights')
            ->groupBy('unit_id')
            ->get()
            ->keyBy('unit_id');

        $statements = UnitStatement::query()
            ->whereIn('unit_id', $ids)->where('audit_month', $auditMonth)->get()->keyBy('unit_id');

        $required = $scoped
            ? collect()
            : $categories->filter(fn (TransactionCategory $c) => $c->requires_monthly_entry && $c->is_active);

        $built = $units->map(fn (Unit $unit) => $this->build(
            $unit, $auditMonth, $rows->get($unit->id, collect()), $categories,
            $bookingStats->get($unit->id), $statements->get($unit->id), $required, $scoped,
        ))->values();

        return [
            'units' => $built->pluck('payload')->all(),
            'totals' => $this->totals($built->pluck('cents')->all()),
            'cents' => $built->mapWithKeys(fn (array $b) => [$b['unit_id'] => $b['cents']])->all(),
        ];
    }

    /** @return array{payload: array<string, mixed>, cents: array<string, int|null>} */
    private function build(
        Unit $unit,
        string $auditMonth,
        Collection $unitRows,
        Collection $categories,
        ?Booking $stats,
        ?UnitStatement $statement,
        Collection $required,
        bool $scoped,
    ): array {
        $income = $expenses = $addbacks = $credits = $debits = 0;
        $incomeLines = $expenseLines = $settlementLines = [];

        foreach ($unitRows->groupBy('category_id') as $categoryId => $group) {
            /** @var TransactionCategory $category */
            $category = $categories[$categoryId];
            $cents = $group->sum(fn ($r) => Money::cents($r->total));

            $line = [
                'category_id' => $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'statement_line' => $category->statement_line,
                'rows' => (int) $group->sum('row_count'),
                'amount' => Money::toFloat($cents),
            ];

            if ($category->treatment === 'owner_settlement') {
                $category->type === 'income' ? $credits += $cents : $debits += $cents;
                $settlementLines[] = $line + ['direction' => $category->type === 'income' ? 'credit' : 'debit'];
            } elseif ($category->type === 'income') {
                $income += $cents;
                $incomeLines[] = $line + ['channels' => $group
                    ->groupBy(fn ($r) => $r->channel ?? 'unassigned')
                    ->map(fn ($g, $channel) => [
                        'channel' => $channel,
                        'amount' => Money::toFloat($g->sum(fn ($r) => Money::cents($r->total))),
                    ])->values()->all()];
            } else {
                $expenses += $cents;
                $category->owner_addback && $addbacks += $cents;
                $expenseLines[] = $line;
            }
        }

        $order = fn (array $l) => $categories[$l['category_id']]->sort_order;
        $incomeLines = collect($incomeLines)->sortBy($order)->values()->all();
        $expenseLines = collect($expenseLines)->sortBy($order)->values()->all();
        $settlementLines = collect($settlementLines)->sortBy($order)->values()->all();

        $net = $income - $expenses;
        $hasPartner = $unit->partner_id !== null;

        if ($hasPartner) {
            [$partnerShare, $kmShare] = Money::split($net, (string) $unit->partner_share_percent);
            $remittance = $partnerShare + $addbacks + $credits - $debits;
        } else {
            // KM-owned: P&L only, no partner payout.
            [$partnerShare, $kmShare, $remittance] = [null, $net, null];
        }

        $f = fn (?int $c) => $c === null ? null : Money::toFloat($c);

        $payload = [
            'unit' => [
                'id' => $unit->id,
                'code' => $unit->code,
                'display_code' => $unit->display_code,
                'name' => $unit->name,
                'property_id' => $unit->property_id,
                'property' => $unit->property ? ['code' => $unit->property->code, 'name' => $unit->property->name] : null,
                'partner_id' => $unit->partner_id,
            ],
            'audit_month' => $auditMonth,
            'statement_status' => $statement?->status,
            'is_locked' => $statement !== null && in_array($statement->status, UnitStatement::LOCKED_STATUSES, true),
            'check_ins' => (int) ($stats->check_ins ?? 0),
            'nights' => (int) ($stats->nights ?? 0),
            'income' => ['total' => $f($income), 'lines' => $incomeLines],
            'expenses' => ['total' => $f($expenses), 'lines' => $expenseLines],
            'net_profit' => $f($net),
            'partner_share_percent' => $hasPartner ? (float) $unit->partner_share_percent : null,
            'partner_share' => $f($partnerShare),
            'km_share' => $f($kmShare),
            'settlement' => [
                'addbacks' => $f($addbacks),
                'credits' => $f($credits),
                'debits' => $f($debits),
                'lines' => $settlementLines,
            ],
            'remittance' => $f($remittance),
        ];

        if (! $scoped) {
            $payload['missing_required_categories'] = $required
                ->reject(fn (TransactionCategory $c) => $unitRows->contains('category_id', $c->id))
                ->map(fn (TransactionCategory $c) => ['id' => $c->id, 'slug' => $c->slug, 'name' => $c->name])
                ->values()->all();
        }

        return [
            'unit_id' => $unit->id,
            'payload' => $payload,
            'cents' => [
                'income' => $income, 'expenses' => $expenses, 'net' => $net,
                'partner_share' => $partnerShare, 'km_share' => $kmShare, 'remittance' => $remittance,
                'check_ins' => (int) ($stats->check_ins ?? 0), 'nights' => (int) ($stats->nights ?? 0),
            ],
        ];
    }

    /** @param list<array<string, int|null>> $cents */
    private function totals(array $cents): array
    {
        $sum = fn (string $key) => array_sum(array_map(fn ($c) => $c[$key] ?? 0, $cents));

        return [
            'units_count' => count($cents),
            'check_ins' => $sum('check_ins'),
            'nights' => $sum('nights'),
            'income' => Money::toFloat($sum('income')),
            'expenses' => Money::toFloat($sum('expenses')),
            'net_profit' => Money::toFloat($sum('net')),
            'partner_share' => Money::toFloat($sum('partner_share')),
            'km_share' => Money::toFloat($sum('km_share')),
            'remittance' => Money::toFloat($sum('remittance')),
        ];
    }
}