<?php

namespace App\Jobs;

use App\Mail\PartnerStatementsMail;
use App\Models\UnitStatement;
use App\Models\User;
use App\Services\StatementPdfService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class SendPartnerStatementsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public readonly int $partnerId, public readonly string $auditMonth)
    {
        $this->onQueue('statements');
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("partner-statements:{$this->partnerId}:{$this->auditMonth}"))->releaseAfter(30)->expireAfter(600)];
    }

    public function handle(StatementPdfService $pdf): void
    {
        $partner = User::query()->find($this->partnerId);

        $statements = UnitStatement::query()
            ->with('unit:id,code,owner_code,name')
            ->where('partner_id', $this->partnerId)
            ->where('audit_month', $this->auditMonth)
            ->where('status', 'approved')
            ->orderBy('unit_id')
            ->get();

        if ($partner === null || blank($partner->email) || $statements->isEmpty()) {
            return;
        }

        $disk = $pdf->disk();

        foreach ($statements as $statement) {
            if ($statement->pdf_path === null || ! $disk->exists($statement->pdf_path)) {
                $pdf->store($statement);
            }

            gc_collect_cycles();
        }

        // One email per partner. Only split when the attachments would exceed the provider limit.
        $limit = (int) config('statements.max_email_bytes');
        $chunks = [];
        $current = [];
        $bytes = 0;

        foreach ($statements as $statement) {
            $size = (int) $disk->size($statement->pdf_path);

            if ($current !== [] && $bytes + $size > $limit) {
                $chunks[] = $current;
                $current = [];
                $bytes = 0;
            }

            $current[] = $statement;
            $bytes += $size;
        }

        $chunks[] = $current;

        foreach ($chunks as $i => $chunk) {
            Mail::to($partner->email)->send(new PartnerStatementsMail($partner, $this->auditMonth, collect($chunk), $i + 1, count($chunks)));

            UnitStatement::query()
                ->whereIn('id', collect($chunk)->pluck('id'))
                ->where('status', 'approved')
                ->update(['status' => 'sent', 'sent_at' => now(), 'send_error' => null]);

            gc_collect_cycles();
        }
    }

    public function failed(Throwable $e): void
    {
        UnitStatement::query()
            ->where('partner_id', $this->partnerId)
            ->where('audit_month', $this->auditMonth)
            ->where('status', 'approved')
            ->update(['send_error' => Str::limit($e->getMessage(), 500, '...')]);
    }
}