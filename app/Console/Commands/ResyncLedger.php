<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\LedgerPostingService;
use App\Support\AuditMonth;
use Illuminate\Console\Command;

class ResyncLedger extends Command
{
    protected $signature = 'ledger:resync {month? : YYYY-MM audit month} {--booking= : A single booking id}';

    protected $description = 'Re-run ledger posting for bookings (idempotent; locked months produce adjustments)';

    public function handle(LedgerPostingService $ledger): int
    {
        $month = $this->argument('month');

        if ($month !== null && ! AuditMonth::valid($month)) {
            $this->error('month must look like 2026-04');

            return self::INVALID;
        }

        $count = 0;

        Booking::query()
            ->when($this->option('booking'), fn ($q, $id) => $q->whereKey($id))
            ->when($month, fn ($q, $m) => $q->where('audit_month', AuditMonth::normalize($m)))
            ->chunkById(200, function ($bookings) use ($ledger, &$count): void {
                foreach ($bookings as $booking) {
                    $ledger->syncBooking($booking);
                    $count++;

                    if ($count % 50 === 0) {
                        gc_collect_cycles();
                    }
                }
            });

        $this->info("Synced {$count} booking(s).");

        return self::SUCCESS;
    }
}