<?php

namespace App\Mail;

use App\Models\ServerNode;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class ClusterNodeHeartbeatAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly ServerNode $node,
        public readonly string $alertType,
        public readonly Carbon $startedAt,
        public readonly ?Carbon $detectedAt = null,
    ) {
    }

    public function build(): self
    {
        $subject = match ($this->alertType) {
            'recovery' => '[Cluster] Node recovered: ' . $this->node->name,
            'reminder' => '[Cluster] Node still unreachable: ' . $this->node->name,
            default => '[Cluster] Node heartbeat failed: ' . $this->node->name,
        };

        return $this
            ->subject($subject)
            ->view('emails.cluster.node-heartbeat-alert');
    }
}
