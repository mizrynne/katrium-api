<?php

namespace App\Jobs;

use App\Models\UnitStatement;
use App\Services\StatementPdfService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class RenderStatementPdfJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly int $statementId)
    {
        $this->onQueue('statements');
    }

    public function backoff(): array
    {
        return [15, 60, 300];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("statement-pdf:{$this->statementId}"))->releaseAfter(10)->expireAfter(180)];
    }

    public function handle(StatementPdfService $pdf): void
    {
        $statement = UnitStatement::query()->find($this->statementId);

        if ($statement === null || $statement->status === 'draft' || $statement->pdf_path !== null) {
            return;
        }

        $pdf->store($statement);
        gc_collect_cycles();
    }
}