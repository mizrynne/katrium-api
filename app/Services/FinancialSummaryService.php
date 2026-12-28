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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The single aggregation behind dashboards and statements:
 * Gross Income − Total Expenses = Net Profit, then the partner split and the remittance.
 * Uses ledger_transactions.audit_month and frozen row treatment as the source of truth.
 */
class FinancialSummaryService
{
    /** @return array{units: list<array<string, mixed>>, totals: array<string, mixed>, km_direct: array<string, mixed>|null, cents: array<int, array<string, int|null>>} */
    public function forMonth(User $actor, string $auditMonth, array $filters = []): array
    {
        $scoped = PartnerScope::applies($actor);
        $categories = TransactionCategory::query()->get()->keyBy('id');

        $units = Unit::query()
            ->visibleTo($actor)
            ->with('property:id,code,name')
            ->when(isset($filters['unit_id']), fn (Builder $q) => $q->whereKey($filters['unit_id']))
            ->when(isset($filters['property_id']), fn (Builder $q) => $q->where('property_id', $filters['property_id']))
            ->when(! $scoped && isset($filters['partner_id']), fn (Builder $q) => $q->where('partner_id', $filters['partner_id']))
            ->where(fn (Builder $q) => $q->where('is_active', true)->orWhereIn('id',
                LedgerTransaction::query()->active()
                    ->where('audit_month', $auditMonth)
                    ->where('treatment', '!=', 'management_only')
                    ->whereNotNull('unit_id')
                    ->select('unit_id')))
            ->when($scoped, fn (Builder $q) => $q->whereIn('id',
                UnitStatement::query()->where('audit_month', $auditMonth)
                    ->whereIn('status', UnitStatement::LOCKED_STATUSES)->select('unit_id')))
            ->orderBy('property_id')
            ->orderBy('code')
            ->get();

        $kmDirect = (! $scoped && ! isset($filters['partner_id']))
            ? $this->kmDirect($auditMonth, $filters, $categories)
            : null;

        $result = $this->assemble($units, $auditMonth, $scoped, $categories, $kmDirect['cents'] ?? null);
        $result['km_direct'] = $kmDirect['payload'] ?? null;

        return $result;
    }

    /** System use (statements): staff-level detail for exactly these units. Also returns exact `cents` per unit id. */
    public function forUnits(Collection $units, string $auditMonth): array
    {
        return $this->assemble($units, $auditMonth, false);
    }

    private function assemble(
        Collection $units,
        string $auditMonth,
        bool $scoped,
        ?Collection $categories = null,
        ?array $kmDirectCents = null,
    ): array {
        if ($units->isEmpty()) {
            return ['units' => [], 'totals' => $this->totals([], $kmDirectCents), 'cents' => []];
        }

        $ids = $units->pluck('id');
        $categories ??= TransactionCategory::query()->get()->keyBy('id');

        $rows = LedgerTransaction::query()->active()
            ->where('audit_month', $auditMonth)
            ->where('treatment', '!=', 'management_only')
            ->whereIn('unit_id', $ids)
            ->selectRaw('unit_id, category_id, treatment, channel, COUNT(*) AS row_count, SUM(amount) AS total')
            ->groupBy('unit_id', 'category_id', 'treatment', 'channel')
            ->get()
            ->groupBy('unit_id');

        // Bookings columns are wall-clock Manila timestamps stored without tz; ::date avoids any UTC +8h shift.
        $monthStart = $auditMonth;
        $monthEndExcl = Carbon::parse($auditMonth)->addMonthNoOverflow()->startOfMonth()->toDateString();

        $bookingStats = Booking::query()
            ->whereIn('unit_id', $ids)
            ->whereIn('status', ['confirmed', 'altered'])
            ->whereRaw("COALESCE(ota_source, '') <> 'block'")
            ->whereRaw('((check_in::date < ?::date AND check_out::date > ?::date) OR (check_in::date >= ?::date AND check_in::date < ?::date))', [
                $monthEndExcl, $monthStart, $monthStart, $monthEndExcl,
            ])
            ->selectRaw(
                'unit_id, '.
                'SUM(CASE WHEN check_in::date >= ?::date AND check_in::date < ?::date THEN 1 ELSE 0 END) AS check_ins, '.
                'COALESCE(SUM(GREATEST(0, LEAST(check_out::date, ?::date) - GREATEST(check_in::date, ?::date))), 0) AS nights',
                [$monthStart, $monthEndExcl, $monthEndExcl, $monthStart],
            )
            ->groupBy('unit_id')
            ->get()
            ->keyBy('unit_id');

        $statements = UnitStatement::query()
            ->whereIn('unit_id', $ids)->where('audit_month', $auditMonth)->get()->keyBy('unit_id');

        $required = $scoped
            ? collect()
            : $categories->filter(fn (TransactionCategory $c) => $c->requires_monthly_entry && $c->is_active && $c->treatment !== 'management_only');

        $built = $units->map(fn (Unit $unit) => $this->build(
            $unit, $auditMonth, $rows->get($unit->id, collect()), $categories,
            $bookingStats->get($unit->id), $statements->get($unit->id), $required, $scoped,
        ))->values();

        return [
            'units' => $built->pluck('payload')->all(),
            'totals' => $this->totals($built->pluck('cents')->all(), $kmDirectCents),
            'cents' => $built->mapWithKeys(fn (array $b) => [$b['unit_id'] => $b['cents']])->all(),
        ];
    }

    /** @return array{unit_id: int, payload: array<string, mixed>, cents: array<string, int|null>} */
    private function build(
        Unit $unit,
        string $auditMonth,
        Collection $unitRows,
        Collection $categories,
        ?object $stats,
        ?UnitStatement $statement,
        Collection $required,
        bool $scoped,
    ): array {
        $income = $expenses = $addbacks = $credits = $debits = 0;
        $incomeLines = $expenseLines = $settlementLines = [];

        foreach ($unitRows->groupBy(fn ($r) => $r->category_id.'|'.$r->treatment) as $group) {
            $first = $group->first();
            /** @var TransactionCategory $category */
            $category = $categories[$first->category_id];
            $treatment = (string) $first->treatment;
            $cents = (int) $group->sum(fn ($r) => Money::cents($r->total));

            $line = [
                'category_id' => $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'statement_line' => $category->statement_line,
                'rows' => (int) $group->sum('row_count'),
                'amount' => Money::toFloat($cents),
            ];

            if ($treatment === 'owner_settlement') {
                $category->type === 'income' ? $credits += $cents : $debits += $cents;
                $settlementLines[] = $line + ['direction' => $category->type === 'income' ? 'credit' : 'debit'];
            } elseif ($category->type === 'income') {
                $income += $cents;
                $incomeLines[] = $line + ['channels' => $group
                    ->groupBy(fn ($r) => $r->channel ?? 'unassigned')
                    ->map(fn ($g, $channel) => [
                        'channel' => $channel,
                        'amount' => Money::toFloat((int) $g->sum(fn ($r) => Money::cents($r->total))),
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

    /**
         * KM-only add-ons (pet fees, extra towels, etc.) and standalone parking rows (unit_id IS NULL).
         * Completely disjoint from unit-level operating/settlement math.
         *
         * @return array{cents: array{income: int, expenses: int, net: int}, payload: array<string, mixed>}
         */
    private function kmDirect(string $auditMonth, array $filters, Collection $categories): array
    {
        $rows = LedgerTransaction::query()->active()
            ->where('audit_month', $auditMonth)
            ->when(
                isset($filters['unit_id']),
                fn (Builder $q) => $q
                    ->where('unit_id', $filters['unit_id'])
                    ->where('treatment', 'management_only'),
                fn (Builder $q) => $q->where(function (Builder $w): void {
                    $w->where('treatment', 'management_only')
                        ->orWhere(fn (Builder $s) => $s->whereNull('unit_id')->where('treatment', 'operating'));
                }),
            )
            ->when(isset($filters['property_id']), fn (Builder $q) => $q->where(function (Builder $w) use ($filters): void {
                $w->where('property_id', $filters['property_id'])
                    ->orWhereHas('unit', fn (Builder $u) => $u->where('property_id', $filters['property_id']));
            }))
            ->selectRaw('category_id, type, COUNT(*) AS row_count, SUM(amount) AS total')
            ->groupBy('category_id', 'type')
            ->get();

        $incomeCents = 0;
        $expenseCents = 0;
        $incomeLines = [];
        $expenseLines = [];

        foreach ($rows as $row) {
            /** @var TransactionCategory $category */
            $category = $categories[$row->category_id];
            $cents = Money::cents($row->total);

            $line = [
                'category_id' => $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'statement_line' => $category->statement_line,
                'rows' => (int) $row->row_count,
                'amount' => Money::toFloat($cents),
            ];

            if ($row->type === 'income') {
                $incomeCents += $cents;
                $incomeLines[] = $line;
            } else {
                $expenseCents += $cents;
                $expenseLines[] = $line;
            }
        }

        $order = fn (array $l) => $categories[$l['category_id']]->sort_order;
        $netCents = $incomeCents - $expenseCents;

        return [
            'cents' => [
                'income' => $incomeCents,
                'expenses' => $expenseCents,
                'net' => $netCents,
            ],
            'payload' => [
                'income' => Money::toFloat($incomeCents),
                'expenses' => Money::toFloat($expenseCents),
                'net' => Money::toFloat($netCents),
                'income_lines' => collect($incomeLines)->sortBy($order)->values()->all(),
                'expense_lines' => collect($expenseLines)->sortBy($order)->values()->all(),
            ],
        ];
    }

    /**
     * @param  list<array<string, int|null>>  $cents
     * @param  array{income: int, expenses: int, net: int}|null  $kmDirectCents
     */
    private function totals(array $cents, ?array $kmDirectCents = null): array
    {
        $sum = fn (string $key) => array_sum(array_map(fn ($c) => $c[$key] ?? 0, $cents));
        $kmShare = $sum('km_share');

        $totals = [
            'units_count' => count($cents),
            'check_ins' => $sum('check_ins'),
            'nights' => $sum('nights'),
            'income' => Money::toFloat($sum('income')),
            'expenses' => Money::toFloat($sum('expenses')),
            'net_profit' => Money::toFloat($sum('net')),
            'partner_share' => Money::toFloat($sum('partner_share')),
            'km_share' => Money::toFloat($kmShare),
            'remittance' => Money::toFloat($sum('remittance')),
        ];

        if ($kmDirectCents !== null) {
            $totals['km_direct_net'] = Money::toFloat($kmDirectCents['net']);
            $totals['km_total_net'] = Money::toFloat($kmShare + $kmDirectCents['net']);
        }

        return $totals;
    }
}