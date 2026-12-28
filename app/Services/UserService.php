<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class UserService
{
    private const ACCESS_RELATIONS = ['roles.permissions', 'permissions'];

    public function paginate(?string $search, int $perPage, ?string $role = null, mixed $isActive = null): LengthAwarePaginator
    {
        $hasActiveFilter = $isActive !== null && $isActive !== '';
        $activeBool = $hasActiveFilter
            ? filter_var($isActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;

        return User::query()
            ->with(self::ACCESS_RELATIONS)
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes((string) $search, '%_\\').'%';
                $query->where(function (Builder $q) use ($like) {
                    $q->where('name', 'ilike', $like)
                        ->orWhere('email', 'ilike', $like);
                });
            })
            ->when(filled($role), fn (Builder $query) => $query->role($role))
            ->when($activeBool !== null, fn (Builder $query) => $query->where('is_active', $activeBool))
            ->orderBy('name')
            ->paginate($perPage);
    }

    public function create(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name'       => $data['name'],
                'email'      => $data['email'],
                'is_active'  => false,
            ]);

            $user->assignRole($data['role']);

            if (! empty($data['permissions'])) {
                $user->givePermissionTo($data['permissions']);
            }

            return $user->load(self::ACCESS_RELATIONS);
        });
    }

    public function update(User $user, array $data, User $actor): User
    {
        if ($actor->is($user)) {
            if (isset($data['role']) && ! $user->hasRole($data['role'])) {
                throw ValidationException::withMessages([
                    'role' => 'You cannot change your own role.',
                ]);
            }

            if (array_key_exists('permissions', $data) && $this->permissionsDiffer($user, $data['permissions'])) {
                throw ValidationException::withMessages([
                    'permissions' => 'You cannot change your own permission overrides.',
                ]);
            }
        }

        return DB::transaction(function () use ($user, $data) {
            $role           = $data['role'] ?? null;
            $syncPermission = array_key_exists('permissions', $data);
            $permissions    = $data['permissions'] ?? [];
            unset($data['role'], $data['permissions'], $data['is_active']);

            if ($data !== []) {
                $user->update($data);
            }

            if ($role !== null) {
                $user->syncRoles([$role]);
            }

            if ($syncPermission) {
                $user->syncPermissions($permissions);
            }

            return $user->fresh(self::ACCESS_RELATIONS);
        });
    }

    /**
     * Deactivate an active user account and revoke all active tokens.
     *
     * @throws ValidationException   when deactivating yourself (422)
     * @throws ConflictHttpException when the user is already inactive (409)
     */
    public function deactivate(User $user, User $actor): void
    {
        if ($actor->is($user)) {
            throw ValidationException::withMessages([
                'user' => 'You cannot deactivate your own user account.',
            ]);
        }

        if (! $user->is_active) {
            throw new ConflictHttpException('This user account is already inactive.');
        }

        DB::transaction(function () use ($user) {
            $user->forceFill(['is_active' => false])->save();
            $user->tokens()->delete();
        });
    }

    /**
     * Re-enable an inactive user account.
     *
     * @throws ValidationException   when reactivating yourself (422)
     * @throws ConflictHttpException when the user is already active (409)
     */
    public function reactivate(User $user, User $actor): void
    {
        if ($actor->is($user)) {
            throw ValidationException::withMessages([
                'user' => 'You cannot reactivate your own user account.',
            ]);
        }

        if ($user->is_active) {
            throw new ConflictHttpException('This user account is already active.');
        }

        $user->forceFill(['is_active' => true])->save();
    }

    /**
     * Permanently delete an unused user account.
     *
     * @throws ValidationException  when deleting yourself (422)
     * @throws ConflictHttpException when the user account has been used or is referenced by other records (409)
     */
    public function delete(User $user, User $actor): void
    {
        if ($actor->is($user)) {
            throw ValidationException::withMessages([
                'user' => 'You cannot delete your own active user account.',
            ]);
        }

        if ($user->is_active || $user->google_id !== null) {
            throw new ConflictHttpException(
                'Only inactive accounts that have never been linked to Google can be deleted.'
            );
        }

        try {
            DB::transaction(function () use ($user) {
                $user->tokens()->delete();
                $user->delete();
            });
        } catch (QueryException $e) {
            // 23503 = foreign_key_violation: a reference we did not pre-check.
            if (($e->errorInfo[0] ?? null) === '23503') {
                throw new ConflictHttpException('This user is still referenced by other records and cannot be deleted.');
            }

            throw $e;
        }
    }

    private function permissionsDiffer(User $user, array $requested): bool
    {
        $current = $user->permissions->pluck('name')->sort()->values()->all();
        sort($requested);

        return $current !== array_values($requested);
    }
}