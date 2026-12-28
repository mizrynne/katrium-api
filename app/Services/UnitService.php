<?php

namespace App\Services;

use App\Exceptions\UnitConflictException;
use App\Models\Booking;
use App\Models\Unit;
use App\Models\User;
use App\Support\CodeGenerator;
use App\Support\PartnerScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
        $parentId = $data['parent_id'] ?? null;

        if (array_key_exists('is_active', $data) && $data['is_active'] !== null) {
            $data['is_active'] = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        if ($parentId !== null) {
            $unit = DB::transaction(function () use ($data, $parentId): Unit {
                /** @var Unit $parent */
                $parent = Unit::query()->lockForUpdate()->findOrFail((int) $parentId);

                if ((int) $parent->property_id !== (int) $data['property_id']) {
                    throw new UnitConflictException(
                        'Child unit must belong to the same property as its parent unit.',
                        'parent_property_mismatch',
                        "Parent unit {$parent->display_code} ({$parent->name}) belongs to a different property.",
                        ['parent_id' => $parent->id, 'property_id' => $data['property_id']],
                    );
                }

                if ($parent->parent_id !== null) {
                    throw new UnitConflictException(
                        'Cannot attach a child unit to another child unit.',
                        'nested_parent_not_allowed',
                        "Unit {$parent->display_code} ({$parent->name}) is already a child unit.",
                        ['parent_id' => $parent->id],
                    );
                }

                $creatingInactive = ($data['is_active'] ?? true) === false;

                if ($creatingInactive && $parent->is_active) {
                    throw new UnitConflictException(
                        'Deactivate the parent unit first before creating an inactive child unit.',
                        'parent_unit_active',
                        "Deactivate parent unit {$parent->display_code} ({$parent->name}) first.",
                        ['parent_unit' => ['id' => $parent->id, 'code' => $parent->code, 'name' => $parent->name]],
                    );
                }

                return Unit::create($data);
            });
        } else {
            $unit = Unit::create($data);
        }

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

        $newParentId = array_key_exists('parent_id', $data) && $data['parent_id'] !== null
            ? (int) $data['parent_id']
            : null;

        return DB::transaction(function () use ($unit, $data, $newParentId) {
            $family = $this->lockUnitFamily($unit, $newParentId);
            /** @var Unit $lockedUnit */
            $lockedUnit = $family->get($unit->getKey()) ?? $unit;

            $hasActiveFlag = array_key_exists('is_active', $data) && $data['is_active'] !== null;
            $nextActive = $hasActiveFlag
                ? filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN)
                : (bool) $lockedUnit->is_active;
            
            if ($hasActiveFlag) {
                $data['is_active'] = $nextActive;
            }
            
            $deactivating = $hasActiveFlag && (bool) $lockedUnit->is_active && ! $nextActive;
            $reactivating = $hasActiveFlag && ! (bool) $lockedUnit->is_active && $nextActive;
            
            if ($deactivating) {
                $this->assertNoUpcomingBookings($lockedUnit);
                $this->assertParentNotActive($lockedUnit, $family);
            }
            
            $parentChanged = array_key_exists('parent_id', $data)
                && (int) $data['parent_id'] !== (int) $lockedUnit->parent_id;
            
            if ($parentChanged) {
                if ($lockedUnit->is_active && $lockedUnit->parent_id !== null) {
                    $this->assertParentNotActive($lockedUnit, $family);
                }
            
                if ($newParentId !== null) {
                    if ($newParentId === (int) $lockedUnit->getKey()) {
                        throw new UnitConflictException(
                            'A unit cannot be its own parent.',
                            'invalid_parent_unit',
                            'Select a different parent unit.',
                            ['unit_id' => $lockedUnit->getKey()],
                        );
                    }
            
                    $hasChildren = $family->contains(
                        fn (Unit $u) => (int) $u->parent_id === (int) $lockedUnit->getKey()
                    );
            
                    if ($hasChildren) {
                        throw new UnitConflictException(
                            'Cannot assign a parent unit to a unit that already has child units.',
                            'unit_has_children',
                            'Remove or reassign child units before attaching this unit to a parent.',
                            ['unit_id' => $lockedUnit->getKey(), 'parent_id' => $newParentId],
                        );
                    }
            
                    $targetParent = $family->get($newParentId);
            
                    if ($targetParent && $targetParent->parent_id !== null) {
                        throw new UnitConflictException(
                            'Cannot nest a unit more than one level deep.',
                            'nested_parent_not_allowed',
                            "{$targetParent->display_code} ({$targetParent->name}) is already a sub-unit. Attach to a top-level parent unit instead.",
                            ['parent_unit_id' => $targetParent->id],
                        );
                    }
            
                    if ($targetParent && isset($data['property_id']) && (int) $data['property_id'] !== (int) $targetParent->property_id
                        || ($targetParent && ! isset($data['property_id']) && (int) $lockedUnit->property_id !== (int) $targetParent->property_id)) {
                        throw new UnitConflictException(
                            'Parent and child units must belong to the same property.',
                            'parent_property_mismatch',
                            'Select a parent unit from the same property.',
                            ['parent_unit_id' => $targetParent->id],
                        );
                    }
            
                    if (! $nextActive && $targetParent && $targetParent->is_active) {
                        throw new UnitConflictException(
                            'Deactivate the parent unit first before attaching an inactive child unit.',
                            'parent_unit_active',
                            "Deactivate parent unit {$targetParent->display_code} ({$targetParent->name}) first.",
                            ['parent_unit' => ['id' => $targetParent->id, 'code' => $targetParent->code, 'name' => $targetParent->name]],
                        );
                    }
                }
            }

            $propertyChanged = array_key_exists('property_id', $data) && $data['property_id'] !== null && (int) $data['property_id'] !== (int) $lockedUnit->property_id;

            if ($propertyChanged) {
                $hasChildren = $family->contains(
                    fn (Unit $u) => (int) $u->parent_id === (int) $lockedUnit->getKey()
                );

                if ($hasChildren) {
                    throw new UnitConflictException(
                        'Cannot move a parent unit to another property while it has child units.',
                        'unit_has_children',
                        'Remove or reassign child units before changing this unit’s property.',
                        ['unit_id' => $lockedUnit->getKey(), 'property_id' => (int) $data['property_id']],
                    );
                }

                $effectiveParentId = array_key_exists('parent_id', $data)
                    ? $newParentId
                    : ($lockedUnit->parent_id !== null ? (int) $lockedUnit->parent_id : null);

                if ($effectiveParentId !== null) {
                    $effectiveParent = $family->get($effectiveParentId);
                    if ($effectiveParent && (int) $effectiveParent->property_id !== (int) $data['property_id']) {
                        throw new UnitConflictException(
                            'Parent and child units must belong to the same property.',
                            'parent_property_mismatch',
                            "Parent unit {$effectiveParent->display_code} ({$effectiveParent->name}) belongs to a different property.",
                            ['parent_unit_id' => $effectiveParent->id, 'property_id' => (int) $data['property_id']],
                        );
                    }
                }
            }

            if ($reactivating) {
                $inactiveChildren = $family->filter(
                    fn (Unit $u) => (int) $u->parent_id === (int) $lockedUnit->getKey() && ! $u->is_active
                );

                if ($inactiveChildren->isNotEmpty()) {
                    $labels = $inactiveChildren
                        ->map(fn (Unit $child) => "{$child->display_code} ({$child->name})")
                        ->implode(', ');

                    throw new UnitConflictException(
                        'Cannot activate a parent unit while one or more child units are inactive.',
                        'child_unit_inactive',
                        "Activate inactive child units first: {$labels}.",
                        [
                            'inactive_children' => $inactiveChildren
                                ->map(fn (Unit $child) => [
                                    'id' => $child->id,
                                    'code' => $child->code,
                                    'name' => $child->name,
                                ])
                                ->values()
                                ->all(),
                        ],
                    );
                }
            }

            $lockedUnit->update($data);

            return $lockedUnit->load(['property', 'partner']);
        });
    }

    public function archive(User $actor, Unit $unit): Unit
    {
        $unit = Unit::query()->visibleTo($actor)->findOrFail($unit->getKey());

        return DB::transaction(function () use ($unit): Unit {
            $family = $this->lockUnitFamily($unit);
            /** @var Unit $lockedUnit */
            $lockedUnit = $family->get($unit->getKey()) ?? $unit;

            if (! $lockedUnit->is_active) {
                return $lockedUnit->load(['property', 'partner']);
            }

            $this->assertNoUpcomingBookings($lockedUnit);
            $this->assertParentNotActive($lockedUnit, $family);

            $lockedUnit->update(['is_active' => false]);

            return $lockedUnit->load(['property', 'partner']);
        });
    }

    /**
     * Locks the unit, its current parent (if any), direct children, and any new parent_id
     * in ascending ID order to prevent deadlocks and concurrent parent/child state races.
     *
     * @return Collection<int, Unit>
     */
    private function lockUnitFamily(Unit $unit, ?int $extraParentId = null): Collection
    {
        $ids = collect([$unit->getKey()])
            ->when($unit->parent_id, fn (Collection $c) => $c->push($unit->parent_id))
            ->when($extraParentId !== null, fn (Collection $c) => $c->push($extraParentId))
            ->merge(Unit::query()->where('parent_id', $unit->getKey())->pluck('id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        return Unit::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function assertNoUpcomingBookings(Unit $unit): void
    {
        $cutoff = now('Asia/Manila')->format('Y-m-d H:i:s');

        $blocked = Booking::query()
            ->where('unit_id', $unit->getKey())
            ->whereNotIn('status', config('beds24.non_blocking_statuses'))
            ->where('check_out', '>', $cutoff)
            ->exists();

        if ($blocked) {
            throw new UnitConflictException(
                'Unit still has current or upcoming bookings. Cancel or move them first.',
                'unit_has_upcoming_bookings',
                "Unit {$unit->display_code} ({$unit->name}) still has active or upcoming bookings.",
                ['unit_id' => $unit->getKey()],
            );
        }
    }

    /** @param Collection<int, Unit> $family */
    private function assertParentNotActive(Unit $unit, Collection $family): void
    {
        if ($unit->parent_id === null) {
            return;
        }

        $parent = $family->get((int) $unit->parent_id);

        if ($parent && $parent->is_active) {
            throw new UnitConflictException(
                'Deactivate the parent unit first before deactivating or archiving this child unit.',
                'parent_unit_active',
                "Deactivate parent unit {$parent->display_code} ({$parent->name}) first.",
                ['parent_unit' => ['id' => $parent->id, 'code' => $parent->code, 'name' => $parent->name]],
            );
        }
    }
}