<?php

namespace App\Services;

use App\Exceptions\LedgerRuleException;
use App\Models\LedgerTransaction;
use App\Models\ParkingRental;
use App\Models\ParkingSlot;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Support\AuditMonth;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ParkingSlotService
{
    private const WITH = [
        'property:id,code,name',
        'unit:id,code,owner_code,name,partner_id',
    ];

    public function __construct(private readonly PeriodLockService $locks) {}

    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        return ParkingSlot::query()
            ->visibleTo($actor)
            ->with(self::WITH)
            ->when(isset($filters['property_id']), fn (Builder $q) => $q->where('property_id', $filters['property_id']))
            ->when(isset($filters['unit_id']), fn (Builder $q) => $q->where('unit_id', $filters['unit_id']))
            ->when(array_key_exists('standalone', $filters) && $filters['standalone'] !== null, function (Builder $q) use ($filters): void {
                $filters['standalone'] ? $q->whereNull('unit_id') : $q->whereNotNull('unit_id');
            })
            ->when(array_key_exists('is_active', $filters) && $filters['is_active'] !== null, fn (Builder $q) => $q->where('is_active', $filters['is_active']))
            ->when(filled($filters['search'] ?? null), function (Builder $q) use ($filters): void {
                $like = '%'.addcslashes((string) $filters['search'], '%_\\').'%';
                $q->where(fn (Builder $w) => $w
                    ->where('code', 'ilike', $like)
                    ->orWhere('label', 'ilike', $like)
                    ->orWhere('slot_number', 'ilike', $like));
            })
            ->orderBy('property_id')
            ->orderBy('code')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->withQueryString();
    }

    public function show(User $actor, int $id): ParkingSlot
    {
        return ParkingSlot::query()
            ->visibleTo($actor)
            ->with(self::WITH)
            ->findOrFail($id);
    }

    public function create(array $data): ParkingSlot
    {
        $slot = ParkingSlot::query()->create($data);

        return $slot->refresh()->load(self::WITH);
    }

    public function update(ParkingSlot $slot, array $data): ParkingSlot
    {
        return DB::transaction(function () use ($slot, $data): ParkingSlot {
            $locked = ParkingSlot::query()->lockForUpdate()->findOrFail($slot->getKey());

            if (array_key_exists('unit_id', $data) && (int) ($data['unit_id'] ?? 0) !== (int) ($locked->unit_id ?? 0)) {
                if ($locked->rentals()->exists() || $locked->ledgerTransactions()->exists()) {
                    throw new ConflictHttpException(
                        'Cannot reassign unit_id on a parking slot that already has rentals or ledger entries.'
                    );
                }
            }

            if ($locked->is_active && array_key_exists('is_active', $data) && $data['is_active'] === false) {
                $this->assertNoActiveUpcomingRentals($locked);
            }

            $locked->update($data);

            return $locked->load(self::WITH);
        });
    }

    public function archive(ParkingSlot $slot): ParkingSlot
    {
        return DB::transaction(function () use ($slot): ParkingSlot {
            $locked = ParkingSlot::query()->lockForUpdate()->findOrFail($slot->getKey());

            if ($locked->is_active) {
                $this->assertNoActiveUpcomingRentals($locked);
                $locked->update(['is_active' => false]);
            }

            return $locked->load(self::WITH);
        });
    }

    /**
     * Posts flat monthly parking dues for active slots that define monthly_dues.
     * Tied co-owned slots post as owner_settlement (deducted after the 70/30 split, no add-back);
     * standalone KM slots (and slots tied to KM-owned units) post as operating (Overall P&L).
     *
     * @return array{audit_month: string, slots_processed: int, created: int, skipped_existing: int, skipped_locked: int}
     */
    public function generateMonthlyDues(User $actor, string $auditMonth, ?int $slotId = null): array
    {
        $month = AuditMonth::normalize($auditMonth);

        if ($month >= AuditMonth::current()) {
            $message = 'Only months that have ended can generate monthly parking dues.';

            throw new LedgerRuleException($message, 'month_not_ended', ['audit_month' => [$message]]);
        }

        $category = TransactionCategory::query()->where('slug', 'parking-dues-owner')->first()
            ?? throw new RuntimeException("Transaction category 'parking-dues-owner' is missing. Run TransactionCategoriesSeeder.");

        $tz = config('katrium.timezone');
        $monthEnd = Carbon::parse($month)->endOfMonth()->toDateString();
        $cutoff = Carbon::parse($month, $tz)->addMonthNoOverflow()->startOfMonth()->utc();

        $result = [
            'audit_month' => $month,
            'slots_processed' => 0,
            'created' => 0,
            'skipped_existing' => 0,
            'skipped_locked' => 0,
        ];

        ParkingSlot::query()
            ->with('unit:id,partner_id')
            ->where('is_active', true)
            ->whereNotNull('monthly_dues')
            ->where('monthly_dues', '>', 0)
            ->where('created_at', '<', $cutoff)
            ->when($slotId !== null, fn (Builder $q) => $q->whereKey($slotId))
            ->orderBy('id')
            ->chunkById(100, function ($slots) use ($actor, $category, $month, $monthEnd, &$result): void {
                foreach ($slots as $slot) {
                    $result['slots_processed']++;

                    DB::transaction(function () use ($slot, $actor, $category, $month, $monthEnd, &$result): void {
                        if ($slot->unit_id !== null && $this->locks->isLocked((int) $slot->unit_id, $month)) {
                            $result['skipped_locked']++;

                            return;
                        }

                        $key = sprintf('mo:ps:%d:%d:%s', $slot->id, $category->id, substr($month, 0, 7));

                        if (LedgerTransaction::query()->where('source_key', $key)->exists()) {
                            $result['skipped_existing']++;

                            return;
                        }

                        $hasPartnerUnit = $slot->unit_id !== null && $slot->unit?->partner_id !== null;
                        $cents = Money::cents($slot->monthly_dues);

                        LedgerTransaction::query()->create([
                            'unit_id' => $slot->unit_id,
                            'parking_slot_id' => $slot->id,
                            'property_id' => $slot->property_id,
                            'booking_id' => null,
                            'category_id' => $category->id,
                            'type' => $category->type,
                            'treatment' => $hasPartnerUnit ? 'owner_settlement' : 'operating',
                            'origin' => 'rule',
                            'source_key' => $key,
                            'description' => "Monthly parking dues · {$slot->code}",
                            'unit_amount' => Money::format($cents),
                            'quantity' => '1.00',
                            'amount' => Money::format($cents),
                            'transaction_date' => $monthEnd,
                            'audit_month' => $month,
                            'meta' => [
                                'rule_type' => 'flat_monthly_parking_dues',
                                'parking_slot_id' => $slot->id,
                                'rate' => Money::format($cents),
                            ],
                            'created_by' => $actor->getKey(),
                        ]);

                        $result['created']++;
                    });
                }
            });

        return $result;
    }

    private function assertNoActiveUpcomingRentals(ParkingSlot $slot): void
    {
        $today = now(config('katrium.timezone'))->toDateString();

        $blocked = ParkingRental::query()
            ->where('parking_slot_id', $slot->getKey())
            ->where('status', 'confirmed')
            ->where('ends_at', '>', $today)
            ->exists();

        if ($blocked) {
            throw new ConflictHttpException(
                'Parking slot still has active or upcoming rentals. Cancel them first.'
            );
        }
    }
}