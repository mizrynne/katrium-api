<?php

namespace App\Mail;

use App\Models\UnitStatement;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class PartnerStatementsMail extends Mailable
{
    /** @param Collection<int, UnitStatement> $statements */
    public function __construct(
        public readonly User $partner,
        public readonly string $month,
        public readonly Collection $statements,
        public readonly int $part = 1,
        public readonly int $parts = 1,
    ) {}

    public function envelope(): Envelope
    {
        $label = Carbon::parse($this->month)->format('F Y');

        return new Envelope(
            subject: "KM Staycations: Income statements for {$label}".($this->parts > 1 ? " ({$this->part}/{$this->parts})" : ''),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.partner-statements', with: [
            'partner' => $this->partner,
            'monthLabel' => Carbon::parse($this->month)->format('F Y'),
            'statements' => $this->statements,
            'totalRemittance' => (float) $this->statements->sum(fn (UnitStatement $s) => (float) $s->remittance),
        ]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return $this->statements->map(fn (UnitStatement $s) => Attachment::fromStorageDisk(config('statements.disk'), $s->pdf_path)
            ->as(($s->breakdown['unit']['display_code'] ?? "statement-{$s->id}").'_'.substr($this->month, 0, 7).'.pdf')
            ->withMime('application/pdf'))->all();
    }
}