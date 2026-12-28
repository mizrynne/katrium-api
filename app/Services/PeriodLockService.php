<?php

namespace App\Services;

use App\Exceptions\LedgerRuleException;
use App\Models\UnitStatement;
use Illuminate\Support\Carbon;
use App\Support\AuditMonth;

class PeriodLockService
{
    public function isLocked(int $unitId, string $auditMonth): bool
    {
        if ($unitId === null) {
            return false;
        }

        // FOR SHARE: an approval (FOR UPDATE on this row) and any ledger write or posting serialise here.
        $status = UnitStatement::query()
            ->where('unit_id', $unitId)
            ->where('audit_month', $auditMonth)
            ->sharedLock()
            ->value('status');

        return in_array($status, UnitStatement::LOCKED_STATUSES, true);
    }

    public function assertOpen(int $unitId, string $auditMonth): void
    {
        if ($unitId === null) {
            return;
        }

        if ($this->isLocked($unitId, $auditMonth)) {
            $message = sprintf(
                'The %s statement for this unit is already approved. Post an adjustment (adjusts_audit_month) in an open month instead.',
                Carbon::parse($auditMonth)->format('F Y'),
            );

            throw new LedgerRuleException($message, 'period_locked', ['audit_month' => [$message]]);
        }
    }

    /** First unlocked month after $auditMonth, capped at the current month. */
    public function earliestOpenAfter(int $unitId, string $auditMonth): string
    {
        $current = AuditMonth::current();
        $month = Carbon::parse($auditMonth)->addMonthNoOverflow()->startOfMonth();

        if ($unitId === null) {
            return min($month->toDateString(), $current);
        }

        $current = AuditMonth::current();
        $month = Carbon::parse($auditMonth)->addMonthNoOverflow()->startOfMonth();

        while ($month->toDateString() < $current) {
            if (! $this->isLocked($unitId, $month->toDateString())) {
                return $month->toDateString();
            }

            $month->addMonthNoOverflow();
        }

        return $current;
    }
}