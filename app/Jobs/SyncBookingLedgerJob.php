<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Services\LedgerPostingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class SyncBookingLedgerJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public readonly int $bookingId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("ledger-sync:{$this->bookingId}"))->releaseAfter(10)->expireAfter(120)];
    }

    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(LedgerPostingService $ledger): void
    {
        if ($booking = Booking::query()->find($this->bookingId)) {
            $ledger->syncBooking($booking);
        }
    }
}