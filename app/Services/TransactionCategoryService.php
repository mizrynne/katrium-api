<?php

namespace App\Services;

use App\Models\TransactionCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TransactionCategoryService
{
    public function all(array $filters): Collection
    {
        return TransactionCategory::query()
            ->when(isset($filters['type']), fn ($q) => $q->where('type', $filters['type']))
            ->when(isset($filters['treatment']), fn ($q) => $q->where('treatment', $filters['treatment']))
            ->when(isset($filters['is_active']), fn ($q) => $q->where('is_active', $filters['is_active']))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function create(array $data): TransactionCategory
    {
        $data['slug'] = $data['slug'] ?? $this->uniqueSlug($data['name']);

        return TransactionCategory::query()->create($data)->refresh();
    }

    public function update(TransactionCategory $category, array $data): TransactionCategory
    {
        $immutable = match (true) {
            $category->is_system_locked => ['type', 'treatment', 'owner_addback', 'is_active'],
            $this->isInUse($category) => ['type', 'treatment'],
            default => [],
        };

        foreach ($immutable as $field) {
            if (array_key_exists($field, $data) && $data[$field] != $category->{$field}) {
                throw ValidationException::withMessages([
                    $field => [$category->is_system_locked
                        ? 'This is a system category; this field cannot be changed.'
                        : 'This category is already used by rules or ledger rows; this field cannot be changed.'],
                ]);
            }
        }

        $category->update($data);

        return $category;
    }

    public function delete(TransactionCategory $category): void
    {
        if ($category->is_system_locked) {
            throw new ConflictHttpException('System categories cannot be deleted.');
        }

        if ($this->isInUse($category)) {
            throw new ConflictHttpException('This category is in use. Deactivate it instead.');
        }

        $category->delete();
    }

    private function isInUse(TransactionCategory $category): bool
    {
        return $category->rules()->exists() || $category->ledgerTransactions()->exists();
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;

        for ($n = 2; TransactionCategory::query()->where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}