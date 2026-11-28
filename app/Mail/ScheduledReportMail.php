<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Queue\SerializesModels;

class ScheduledReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array<string, mixed>>  $kpis
     */
    public function __construct(
        public readonly string $scheduleName,
        public readonly string $cadence,
        public readonly string $filterSummary,
        public readonly string $periodFrom,
        public readonly string $periodTo,
        public readonly array $kpis,
        public readonly int $rowCount,
        public readonly string $reportUrl,
        public readonly string $csv,
        public readonly string $csvFilename,
    ) {
    }

    public function build(): self
    {
        return $this
            ->subject(__('emails.scheduled_report.subject', ['name' => $this->scheduleName]))
            ->view('emails.reports.scheduled-report');
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->csv, $this->csvFilename)
                ->withMime('text/csv'),
        ];
    }
}
