<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Unit;
use App\Models\User;
use App\Support\CodeGenerator;
use App\Support\PartnerScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class UnitService
{
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $scoped = PartnerScope::applies($actor);

        return Unit::query()
            ->visibleTo($actor)
            ->with(['property', 'partner'])
            ->when(isset($filters['property_id']), fn (Builder $q) => $q->where('property_id', $filters['property_id']))
            ->when(! $scoped && isset($filters['partner_id']), fn (Builder $q) => $q->where('partner_id', $filters['partner_id']))
            ->when(array_key_exists('is_active', $filters), fn (Builder $q) => $q->where('is_active', $filters['is_active']))
            ->when(filled($filters['search'] ?? null), function (Builder $q) use ($filters) {
                $like = '%'.addcslashes($filters['search'], '%_\\').'%';
                $q->where(fn (Builder $w) => $w
                    ->where('name', 'ilike', $like)
                    ->orWhere('code', 'ilike', $like)
                    ->orWhere('owner_code', 'ilike', $like)
                    ->orWhereRaw("(owner_code || '-' || code) ilike ?", [$like]));
            })
            ->orderBy('property_id')
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();
    }

    public function show(User $actor, int $id): Unit
    {
        return Unit::query()
            ->visibleTo($actor)
            ->with([
                'property',
                'partner',
                'parent'   => fn ($q) => $q->visibleTo($actor),
                'children' => fn ($q) => $q->visibleTo($actor)->orderBy('name'),
            ])
            ->findOrFail($id);
    }

    public function create(array $data): Unit
    {
        $unit = Unit::create($data);

        return $unit->refresh()->load(['property', 'partner']);
    }

    public function update(User $actor, Unit $unit, array $data): Unit
    {
        $unit = Unit::query()->visibleTo($actor)->findOrFail($unit->getKey());

        // Owner label follows the partner unless the caller sets it explicitly. `code` never changes.
        if (array_key_exists('partner_id', $data)
            && (int) $data['partner_id'] !== (int) $unit->partner_id
            && ! array_key_exists('owner_code', $data)) {
            $data['owner_code'] = CodeGenerator::ownerCode(
                $data['partner_id'] ? User::query()->find($data['partner_id']) : null
            );
        }

        if ($unit->is_active && ($data['is_active'] ?? true) === false) {
            $this->assertNoUpcomingBookings($unit);
        }

        $unit->update($data);

        return $unit->load(['property', 'partner']);
    }

    public function archive(User $actor, Unit $unit): Unit
    {
        $unit = Unit::query()->visibleTo($actor)->findOrFail($unit->getKey());

        $this->assertNoUpcomingBookings($unit);

        $unit->update(['is_active' => false]);

        return $unit->load(['property', 'partner']);
    }

    private function assertNoUpcomingBookings(Unit $unit): void
    {
        $blocked = Booking::query()
            ->where('unit_id', $unit->getKey())
            ->whereNotIn('status', config('beds24.non_blocking_statuses'))
            ->where('check_out', '>', now())
            ->exists();

        if ($blocked) {
            throw new ConflictHttpException('Unit still has current or upcoming bookings. Cancel or move them first.');
        }
    }
}