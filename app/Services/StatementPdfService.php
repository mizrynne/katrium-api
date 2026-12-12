<?php

namespace App\Services;

use App\Models\UnitStatement;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class StatementPdfService
{
    public function __construct(private readonly StatementPdfRenderer $renderer) {}

    public function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(config('statements.disk'));
    }

    /** Renders the frozen breakdown and stores it. Returns the storage path. */
    public function store(UnitStatement $statement): string
    {
        if ($statement->breakdown === null) {
            throw new RuntimeException("Statement #{$statement->id} has no frozen breakdown to render.");
        }

        $bytes = $this->renderer->render($statement->breakdown);
        $path = $this->path($statement);

        $this->disk()->put($path, $bytes, ['visibility' => 'private', 'mimetype' => 'application/pdf']);

        // A statement reopened while we rendered must not get a PDF attached.
        UnitStatement::query()->whereKey($statement->getKey())->where('status', '!=', 'draft')->update(['pdf_path' => $path]);
        $statement->setAttribute('pdf_path', $path);

        return $path;
    }

    public function path(UnitStatement $statement): string
    {
        $month = substr($statement->audit_month->toDateString(), 0, 7);

        return sprintf('statements/%s/%s_%s_s%d.pdf', $month, $statement->breakdown['unit']['code'] ?? 'unit', $month, $statement->id);
    }

    public function filename(UnitStatement $statement): string
    {
        return ($statement->breakdown['unit']['display_code'] ?? "statement-{$statement->id}")
            .'_'.substr($statement->audit_month->toDateString(), 0, 7).'.pdf';
    }
}