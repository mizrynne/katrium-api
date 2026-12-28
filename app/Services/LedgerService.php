<?php

namespace App\Services;

use App\Exceptions\LedgerRuleException;
use App\Models\Booking;
use App\Models\LedgerTransaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\ParkingSlot;
use App\Models\Unit;
use App\Support\AuditMonth;
use App\Support\Money;
use App\Support\PartnerScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class LedgerService
{
    private const WITH = [
        'unit:id,code,owner_code,name',
        'parkingSlot:id,code,label,property_id,unit_id',
        'property:id,code,name',
        'category:id,slug,name,statement_line,type,treatment',
    ];

    public function __construct(private readonly PeriodLockService $locks) {}

    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $internal = ! PartnerScope::applies($actor);
        $sort = $filters['sort'] ?? '-transaction_date';

        return LedgerTransaction::query()
            ->with(self::WITH)
            ->visibleTo($actor)
            ->when(! ($internal && ($filters['include_voided'] ?? false)), fn ($q) => $q->active())
            ->when(isset($filters['unit_id']), fn ($q) => $q->where('unit_id', $filters['unit_id']))
            ->when(isset($filters['parking_slot_id']), fn ($q) => $q->where('parking_slot_id', $filters['parking_slot_id']))
            ->when(isset($filters['property_id']), fn ($q) => $q->where(function ($w) use ($filters) {
                $w->where('property_id', $filters['property_id'])
                    ->orWhereHas('unit', fn ($u) => $u->where('property_id', $filters['property_id']));
            }))
            ->when(isset($filters['audit_month']), fn ($q) => $q->where('audit_month', AuditMonth::normalize($filters['audit_month'])))
            ->when(isset($filters['category_id']), fn ($q) => $q->where('category_id', $filters['category_id']))
            ->when(isset($filters['booking_id']), fn ($q) => $q->where('booking_id', $filters['booking_id']))
            ->when(isset($filters['type']), fn ($q) => $q->where('type', $filters['type']))
            ->when(isset($filters['treatment']), fn ($q) => $q->where('treatment', $filters['treatment']))
            ->when(isset($filters['origin']), fn ($q) => $q->where('origin', $filters['origin']))
            ->when(isset($filters['channel']), fn ($q) => $q->where('channel', $filters['channel']))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->withQueryString();
    }

    public function find(User $actor, int $id): LedgerTransaction
    {
        return LedgerTransaction::query()->with(self::WITH)->visibleTo($actor)->findOrFail($id);
    }

    /**
     * Atomic: either every row is created or none.
     *
     * @param  list<array<string, mixed>>  $rows  already validated
     * @return Collection<int, LedgerTransaction>
     */
    public function createMany(User $actor, array $rows): Collection
    {
        return DB::transaction(function () use ($actor, $rows): Collection {
            $categories = TransactionCategory::query()
                ->whereIn('id', collect($rows)->pluck('category_id')->unique())->get()->keyBy('id');
            $bookings = Booking::query()
                ->whereIn('id', collect($rows)->pluck('booking_id')->filter()->unique())->get()->keyBy('id');
            $slots = ParkingSlot::query()
                ->whereIn('id', collect($rows)->pluck('parking_slot_id')->filter()->unique())->get()->keyBy('id');

            $unitIds = collect($rows)->pluck('unit_id')
                ->merge($slots->pluck('unit_id'))
                ->filter()
                ->unique();
            $units = Unit::query()->whereIn('id', $unitIds)->get()->keyBy('id');

            $ids = [];
            $checked = [];

            foreach ($rows as $row) {
                $category = $categories[$row['category_id']];
                $booking = filled($row['booking_id'] ?? null) ? $bookings[$row['booking_id']] : null;
                $slot = filled($row['parking_slot_id'] ?? null) ? $slots[$row['parking_slot_id']] : null;

                // Always route parking-linked rows to the slot's owner unit (or null for standalone KM slots).
                $unitId = $slot !== null
                    ? ($slot->unit_id === null ? null : (int) $slot->unit_id)
                    : (filled($row['unit_id'] ?? null) ? (int) $row['unit_id'] : null);

                if ($unitId === null && $slot === null) {
                    throw new LedgerRuleException('Either unit_id or parking_slot_id is required.', 'missing_target');
                }

                $propertyId = $slot !== null
                    ? (int) $slot->property_id
                    : (int) $units[$unitId]->property_id;

                $treatment = filled($row['treatment'] ?? null) ? $row['treatment'] : $category->treatment;
                if ($unitId === null && $treatment === 'owner_settlement') {
                    throw new LedgerRuleException(
                        'Standalone rows without a unit cannot use owner_settlement treatment.',
                        'invalid_treatment',
                    );
                }

                $isAdjustment = filled($row['adjusts_audit_month'] ?? null);
                $transactionDate = (string) $row['transaction_date'];

                $auditMonth = AuditMonth::normalize(
                    $row['audit_month']
                        ?? ($isAdjustment
                            ? $this->locks->earliestOpenAfter($unitId, AuditMonth::normalize($row['adjusts_audit_month']))
                            : $transactionDate)
                );

                $key = ($unitId ?? 'standalone').'|'.$auditMonth;
                if (! isset($checked[$key])) {
                    $this->locks->assertOpen($unitId, $auditMonth);
                    $checked[$key] = true;
                }

                $unitCents = Money::cents($row['unit_amount']);
                $qtyCents = Money::cents($row['quantity'] ?? 1);

                $ids[] = LedgerTransaction::query()->create([
                    'unit_id' => $unitId,
                    'parking_slot_id' => $slot?->id,
                    'property_id' => $propertyId,
                    'booking_id' => $booking?->id,
                    'category_id' => $category->id,
                    'type' => $category->type,
                    'treatment' => $treatment,
                    'origin' => $isAdjustment ? 'adjustment' : 'manual',
                    'description' => filled($row['description'] ?? null) ? trim($row['description']) : null,
                    'unit_amount' => Money::format($unitCents),
                    'quantity' => Money::format($qtyCents),
                    'amount' => Money::format(Money::mulQty($unitCents, Money::format($qtyCents))),
                    'transaction_date' => $transactionDate,
                    'audit_month' => $auditMonth,
                    'adjusts_audit_month' => $isAdjustment ? AuditMonth::normalize($row['adjusts_audit_month']) : null,
                    'channel' => $booking?->ota_source ?? ($row['channel'] ?? null),
                    'created_by' => $actor->getKey(),
                ])->id;
            }

            return LedgerTransaction::query()->with(self::WITH)->whereIn('id', $ids)->orderBy('id')->get();
        });
    }

    public function update(User $actor, LedgerTransaction $entry, array $data): LedgerTransaction
    {
        return DB::transaction(function () use ($entry, $data): LedgerTransaction {
            $row = LedgerTransaction::query()->lockForUpdate()->findOrFail($entry->getKey());

            if ($row->voided_at !== null) {
                throw new LedgerRuleException('This row is voided and cannot be edited.', 'row_voided');
            }

            $currentMonth = $row->audit_month->toDateString();
            $this->locks->assertOpen($row->unit_id, $currentMonth);

            $newMonth = isset($data['audit_month']) ? AuditMonth::normalize($data['audit_month']) : $currentMonth;
            if ($newMonth !== $currentMonth) {
                $this->locks->assertOpen($row->unit_id, $newMonth);
            }

            $unitCents = Money::cents($data['unit_amount'] ?? $row->unit_amount);
            $qtyCents = Money::cents($data['quantity'] ?? $row->quantity);
            $amount = Money::format(Money::mulQty($unitCents, Money::format($qtyCents)));

            // System-generated rows keep a marker once staff change them, so regeneration never overwrites staff.
            if (in_array($row->origin, ['booking', 'rule'], true) && $amount !== (string) $row->amount) {
                $row->is_overridden = true;
            }

            $row->fill([
                'unit_amount' => Money::format($unitCents),
                'quantity' => Money::format($qtyCents),
                'amount' => $amount,
                'audit_month' => $newMonth,
            ]);

            foreach (['description', 'transaction_date', 'channel'] as $field) {
                if (array_key_exists($field, $data)) {
                    $row->{$field} = is_string($data[$field]) && trim($data[$field]) === '' ? null : $data[$field];
                }
            }

            if (filled($data['treatment'] ?? null)) {
                $row->treatment = $data['treatment'];
            }

            $row->save();

            return $row->load(self::WITH);
        });
    }

    public function void(User $actor, LedgerTransaction $entry, ?string $reason): LedgerTransaction
    {
        return DB::transaction(function () use ($actor, $entry, $reason): LedgerTransaction {
            $row = LedgerTransaction::query()->lockForUpdate()->findOrFail($entry->getKey());

            if ($row->voided_at === null) {
                $this->locks->assertOpen($row->unit_id, $row->audit_month->toDateString());

                $row->forceFill([
                    'voided_at' => now(),
                    'void_reason' => filled($reason) ? $reason : 'Voided by '.$actor->name,
                ])->save();
            }

            return $row->load(self::WITH);
        });
    }
}