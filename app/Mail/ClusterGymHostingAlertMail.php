<?php

namespace App\Mail;

use App\Models\ServerNode;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Daily warning to software admins: a client node holds gyms it does not
 * bill, and no move explains it (ClusterGymHostingReport).
 */
class ClusterGymHostingAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array<string, string>>  $gyms
     */
    public function __construct(
        public readonly ServerNode $node,
        public readonly array $gyms,
    ) {
    }

    public function build(): self
    {
        return $this
            ->subject('[Cluster] Gyms not billed on node ' . $this->node->name)
            ->view('emails.cluster.gym-hosting-alert');
    }
}
