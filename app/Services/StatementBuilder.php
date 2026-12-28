<?php

namespace App\Services;

use App\Models\LedgerTransaction;
use App\Models\TransactionCategory;
use App\Models\Unit;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One unit-month of ledger rows into the render-ready breakdown printed on the owner statement.
 * Every total comes from FinancialSummaryService; the rows only add labels, rates and itemised detail,
 * and the builder refuses to return lines that do not add up to those totals.
 */
class StatementBuilder
{
    public const VERSION = 1;

    public function __construct(private readonly FinancialSummaryService $summary) {}

    /**
     * @return array{payload: array<string, mixed>, cents: array<string, int|null>, missing: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function build(Unit $unit, string $month): array
    {
        $unit->loadMissing(['property:id,code,name', 'partner:id,name']);

        $result = $this->summary->forUnits(collect([$unit]), $month);
        $s = $result['units'][0];
        $c = $result['cents'][$unit->id];

        $rows = LedgerTransaction::query()->active()
            ->with('category')
            ->where('unit_id', $unit->id)
            ->where('audit_month', $month)
            ->whereIn('treatment', ['operating', 'owner_settlement'])
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $operating = $rows->where('treatment', 'operating');
        $settlement = $rows->where('treatment', 'owner_settlement');
        $hasPartner = $unit->partner_id !== null;
        $monthLabel = Carbon::parse($month)->format('F Y');

        $income = $operating->where('type', 'income');
        $rental = $this->rentalLines($income);
        $other = $this->otherIncomeLines($income);
        $expenses = $this->expenseLines($operating->where('type', 'expense'));

        $incomeCents = array_sum(array_column($rental, 'cents')) + array_sum(array_column($other, 'cents'));
        $expenseCents = array_sum(array_column($expenses, 'cents'));
        $this->tie('income', $c['income'], $incomeCents);
        $this->tie('expenses', $c['expenses'], $expenseCents);
        $this->tie('net profit', $c['net'], $incomeCents - $expenseCents);

        $settle = [];
        $remittance = null;

        if ($hasPartner) {
            $settle[] = ['kind' => 'net_share', 'label' => 'Net profit share', 'cents' => $c['partner_share']];

            foreach ($operating->where('type', 'expense')->filter(fn ($r) => $r->category->owner_addback)->groupBy('category_id') as $group) {
                $category = $group->first()->category;
                $settle[] = [
                    'kind' => 'addback',
                    'label' => config("statements.addback_labels.{$category->slug}", 'PLUS: '.$category->name),
                    'cents' => $this->sum($group),
                ];
            }

            foreach ($settlement as $row) {
                $name = $row->description ?: $row->category->name;
                $settle[] = $row->type === 'income'
                    ? ['kind' => 'credit', 'label' => 'PLUS: '.$name, 'cents' => Money::cents($row->amount)]
                    : ['kind' => 'debit', 'label' => 'Less: '.$name, 'cents' => -Money::cents($row->amount)];
            }

            $remittance = array_sum(array_column($settle, 'cents'));
            $this->tie('remittance', $c['remittance'], $remittance);
        }

        $f = fn (?int $cents) => $cents === null ? null : Money::toFloat($cents);
        $title = $hasPartner ? 'Condo Rental Income Statement' : 'Unit Profit & Loss Statement';

        $payload = [
            'version' => self::VERSION,
            'kind' => $hasPartner ? 'partner' : 'internal',
            'audit_month' => $month,
            'month_label' => $monthLabel,
            'heading' => "{$title} for the Month of {$monthLabel}",
            'subheading' => trim(($unit->property?->name ? $unit->property->name.' — ' : '').$unit->name.' ('.$unit->display_code.')'),
            'unit' => [
                'id' => $unit->id,
                'code' => $unit->code,
                'display_code' => $unit->display_code,
                'name' => $unit->name,
                'property' => $unit->property ? ['code' => $unit->property->code, 'name' => $unit->property->name] : null,
            ],
            'partner' => $hasPartner ? ['id' => $unit->partner_id, 'name' => $unit->partner?->name] : null,
            'rental_lines' => array_map(fn (array $l) => ['channel' => $l['channel'], 'label' => $l['label'], 'amount' => $f($l['cents'])], $rental),
            'other_income_lines' => array_map(fn (array $l) => ['label' => $l['label'], 'amount' => $f($l['cents'])], $other),
            'gross_income' => $f($c['income']),
            'check_ins' => $c['check_ins'],
            'nights' => $c['nights'],
            'expense_lines' => array_map(fn (array $l) => [
                'statement_line' => $l['statement_line'],
                'base_label' => $l['base_label'],
                'label' => $l['label'],
                'amount' => $f($l['cents']),
                'items' => $l['items'],
            ], $expenses),
            'total_expenses' => $f($c['expenses']),
            'net_profit' => $f($c['net']),
            'partner_share_percent' => $hasPartner ? (float) $unit->partner_share_percent : null,
            'partner_share' => $f($c['partner_share']),
            'km_share' => $f($c['km_share']),
            'settlement_lines' => array_map(fn (array $l) => ['kind' => $l['kind'], 'label' => $l['label'], 'amount' => $f($l['cents'])], $settle),
            'remittance' => $f($remittance),
            'remittance_label' => $remittance === null ? null : ($remittance < 0 ? 'Balance due from owner' : 'Total Amount for Remittance'),
            'adjustment_notes' => $operating->where('origin', 'adjustment')->map(fn ($r) => [
                'label' => $r->description ?: 'Adjustment for '.($r->adjusts_audit_month?->format('F Y') ?? 'a prior month'),
                'amount' => ($r->type === 'income' ? 1 : -1) * Money::toFloat(Money::cents($r->amount)),
            ])->values()->all(),
            'rollover_notes' => $operating
                ->filter(fn ($r) => (bool) data_get($r->meta, 'is_rollover') && filled($r->description))
                ->map(fn ($r) => [
                    'category_slug' => $r->category->slug,
                    'type' => $r->type,
                    'label' => $r->description,
                    'amount' => Money::toFloat(Money::cents($r->amount)),
            ])->values()->all(), 
        ];

        return [
            'payload' => $payload,
            'cents' => $c,
            'missing' => $s['missing_required_categories'] ?? [],
            'summary' => $s,
        ];
    }

    /** @return list<array{channel: string, label: string, cents: int}> */
    private function rentalLines(Collection $income): array
    {
        $labels = config('statements.channels');
        $always = config('statements.always_show_channels');

        $byChannel = $income->filter(fn ($r) => $r->category->slug === 'room-rate')
            ->groupBy(fn ($r) => $r->channel ?? 'unassigned')
            ->map(fn ($g) => $this->sum($g));

        foreach ($always as $channel) {
            $byChannel[$channel] = $byChannel[$channel] ?? 0;
        }

        return $byChannel
            ->map(fn (int $cents, string $channel) => [
                'channel' => $channel,
                'label' => 'Condo rental fees ('.($labels[$channel] ?? Str::headline($channel)).')',
                'cents' => $cents,
            ])
            ->sortBy(fn (array $l) => [array_search($l['channel'], $always, true) === false ? 99 : array_search($l['channel'], $always, true), $l['channel']])
            ->values()->all();
    }

    /** @return list<array{label: string, cents: int}> */
    private function otherIncomeLines(Collection $income): array
    {
        return $income->filter(fn ($r) => $r->category->slug !== 'room-rate')
            ->groupBy('category_id')
            ->map(fn ($g) => ['sort' => $g->first()->category->sort_order, 'label' => $g->first()->category->name, 'cents' => $this->sum($g)])
            ->sortBy('sort')->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function expenseLines(Collection $expenses): array
    {
        $itemizedLines = TransactionCategory::ITEMIZED_LINES;
        $lines = [];

        foreach ($expenses->groupBy('category.statement_line') as $line => $group) {
            $categories = $group->pluck('category')->unique('id');
            $base = $categories->count() === 1
                ? $categories->first()->name
                : (config("statements.lines.{$line}") ?? Str::headline($line));
            $suffix = $this->suffix($group);
            $itemized = in_array($line, $itemizedLines, true);

            $lines[] = [
                'sort' => $categories->min('sort_order'),
                'statement_line' => $line,
                'base_label' => $base,
                'label' => $base.($suffix ? " ({$suffix})" : '').($itemized ? '*' : ''),
                'cents' => $this->sum($group),
                'items' => $itemized
                    ? $group->map(fn ($r) => ['name' => $r->description ?: $r->category->name, 'amount' => Money::toFloat(Money::cents($r->amount))])->values()->all()
                    : [],
            ];
        }

        usort($lines, fn (array $a, array $b) => $a['sort'] <=> $b['sort']);

        return $lines;
    }

    /** "Globe", "₱600/booking", "₱107/night": derived only from the frozen rule metadata on the rows. */
    private function suffix(Collection $group): ?string
    {
        $parts = [];

        $labels = $group->map(fn ($r) => data_get($r->meta, 'label'))->filter()->unique()->values();
        if ($labels->isNotEmpty()) {
            $parts[] = $labels->implode(', ');
        }

        $shapes = $group
            ->filter(fn ($r) => $r->origin === 'rule'
                && in_array(data_get($r->meta, 'rule_type'), ['flat_per_booking', 'flat_per_night', 'percent_of_revenue'], true))
            ->map(fn ($r) => data_get($r->meta, 'rule_type').'|'.(data_get($r->meta, 'rule_type') === 'percent_of_revenue'
                ? data_get($r->meta, 'percent')
                : data_get($r->meta, 'rate')))
            ->unique();

        if ($shapes->count() === 1) {
            [$type, $value] = explode('|', $shapes->first());
            $parts[] = match ($type) {
                'flat_per_booking' => '₱'.$this->num($value).'/booking',
                'flat_per_night' => '₱'.$this->num($value).'/night',
                default => $this->num($value).'% of revenue',
            };
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    private function num(?string $value): string
    {
        $v = (float) $value;

        return $v == floor($v) ? number_format($v, 0) : number_format($v, 2);
    }

    private function sum(Collection $rows): int
    {
        return (int) $rows->sum(fn ($r) => Money::cents($r->amount));
    }

    private function tie(string $what, ?int $expected, int $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException("Statement {$what} does not tie to the ledger summary ({$expected} vs {$actual}).");
        }
    }
}