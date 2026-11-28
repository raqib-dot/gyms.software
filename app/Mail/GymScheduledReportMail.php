<?php

namespace App\Mail;

use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Queue\SerializesModels;

/**
 * A gym's own scheduled report, sent from the reports overview page.
 */
class GymScheduledReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $scheduleName,
        public readonly string $gymName,
        public readonly string $reportTitle,
        public readonly string $cadence,
        public readonly string $periodFrom,
        public readonly string $periodTo,
        public readonly string $reportUrl,
        public readonly string $csv,
        public readonly string $csvFilename,
        public readonly ?Gym $gym = null,
    ) {
    }

    public function build(): self
    {
        return $this
            ->subject($this->scheduleName.' — '.$this->gymName)
            ->view('emails.reports.gym-scheduled-report');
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
