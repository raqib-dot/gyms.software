<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use Illuminate\Support\Carbon;

/**
 * Gyms a client node holds but does not bill, as its heartbeat reports them.
 *
 * A client node only bills the gyms the admin records on it
 * (Gym::hostedOnThisNode), so the copy a move leaves behind does not charge
 * members a second time. The admin also no longer lets a node re-point a
 * gym's record. Together that means a record that is already wrong stays
 * wrong, and the node that really runs the gym stops billing it with no
 * error anywhere. This takes the node's report, sets aside the copies a move
 * explains, and keeps the rest on the node's stats so the Server Nodes page
 * and a daily email can warn about them. It never changes a host record and
 * never starts billing anything.
 */
class ClusterGymHostingReport
{
    /** Where the admin keeps the report on server_nodes.stats. */
    public const STATS_KEY = 'gym_hosting';

    /**
     * A gym created on a node reaches the admin shortly after, and a move
     * takes a heartbeat or two to settle. Only warn about a gym that has
     * stayed unbilled longer than this.
     */
    public const GRACE_MINUTES = 10;

    /** A report older than this is ignored: the node stopped sending it. */
    public const FRESH_MINUTES = 15;

    /** A node sends at most this many; more is not a real report. */
    private const MAX_GYMS = 500;

    /** @var array<int, string> server node id => how a host is named */
    private array $hostLabels = [];

    /**
     * What to keep on the node's stats for this heartbeat.
     *
     * @param  mixed  $reported  the node's list of active gyms it holds and does not bill
     * @param  mixed  $previous  what was kept from the node's last heartbeat
     * @return array{checked_at: string, not_billed: list<array<string, string>>, left_copies: list<array<string, string>>}
     */
    public function build(ServerNode $node, mixed $reported, mixed $previous): array
    {
        $now = now();
        $sinceByUuid = $this->sinceByUuid($previous);
        $notBilled = [];
        $leftCopies = [];
        $seen = [];

        $entries = array_values(array_filter(
            array_slice(is_array($reported) ? $reported : [], 0, self::MAX_GYMS),
            fn ($entry): bool => is_array($entry) && trim((string) ($entry['uuid'] ?? '')) !== ''
        ));

        // Every minute, per node: one query for all of them.
        $gyms = Gym::withTrashed()
            ->whereIn('uuid', array_map(fn (array $entry): string => trim((string) $entry['uuid']), $entries))
            ->get(['id', 'uuid', 'name', 'server_node_id', 'deleted_at'])
            ->keyBy('uuid');

        foreach ($entries as $entry) {
            $uuid = trim((string) $entry['uuid']);
            if (isset($seen[$uuid])) {
                continue;
            }
            $seen[$uuid] = true;

            $gym = $gyms->get($uuid);
            $recordedHere = $gym !== null
                && $gym->server_node_id !== null
                && (int) $gym->server_node_id === (int) $node->id;

            $sentName = mb_substr(trim((string) ($entry['name'] ?? '')), 0, 120);
            $row = [
                'uuid' => $uuid,
                'name' => $gym !== null && trim((string) $gym->name) !== '' ? (string) $gym->name : ($sentName !== '' ? $sentName : $uuid),
                'since' => $sinceByUuid[$uuid] ?? $now->toIso8601String(),
            ];

            if (($entry['reason'] ?? null) === 'not_marked_here' && $recordedHere) {
                $row['problem'] = 'the admin records it on this node, but the node\'s own copy is not marked as hosted here';
                $notBilled[] = $row;

                continue;
            }

            if ($recordedHere) {
                // The node checked against last minute's list; this heartbeat's
                // answer lists the gym, so it bills it from now on.
                continue;
            }

            if ($gym === null) {
                // Usually a gym deleted outright on the admin that left a copy
                // here. Only removing the copy by hand clears it, so it is shown
                // on the Server Nodes page but not emailed every day.
                $row['problem'] = 'the admin has no record of this gym';
                $row['unknown_to_admin'] = true;
                $notBilled[] = $row;

                continue;
            }

            if ($gym->trashed()) {
                $row['note'] = 'the gym is deleted on the admin';
                $leftCopies[] = $row;

                continue;
            }

            $moveNote = $this->copyExplainedByMove($gym, $node);
            if ($moveNote !== null) {
                $row['note'] = $moveNote;
                $leftCopies[] = $row;

                continue;
            }

            $row['problem'] = 'the admin records it on ' . $this->recordedHostLabel($gym);
            $notBilled[] = $row;
        }

        return [
            'checked_at' => $now->toIso8601String(),
            'not_billed' => $notBilled,
            'left_copies' => $leftCopies,
        ];
    }

    /**
     * Gyms on the node that nothing bills and no move explains, once they
     * have stayed that way past the grace period. Without
     * $includeUnknownToAdmin it leaves out the copies the admin has no
     * record of.
     *
     * @return list<array<string, mixed>>
     */
    public function gymsToWarnAbout(ServerNode $node, bool $includeUnknownToAdmin = true): array
    {
        $report = data_get(is_array($node->stats) ? $node->stats : [], self::STATS_KEY);
        if (! is_array($report) || ! is_array($report['not_billed'] ?? null)) {
            return [];
        }

        $checkedAt = $this->parseTime($report['checked_at'] ?? null);
        if ($checkedAt === null || $checkedAt->lt(now()->subMinutes(self::FRESH_MINUTES))) {
            return [];
        }

        $graceCutoff = now()->subMinutes(self::GRACE_MINUTES);

        return array_values(array_filter($report['not_billed'], function ($row) use ($graceCutoff, $includeUnknownToAdmin): bool {
            if (! is_array($row) || trim((string) ($row['uuid'] ?? '')) === '') {
                return false;
            }

            if (! $includeUnknownToAdmin && ! empty($row['unknown_to_admin'])) {
                return false;
            }

            $since = $this->parseTime($row['since'] ?? null);

            return $since !== null && $since->lte($graceCutoff);
        }));
    }

    /**
     * One line per gym, for the page and the email.
     *
     * @param  array<string, mixed>  $row
     */
    public function describe(array $row): string
    {
        return trim((string) ($row['name'] ?? $row['uuid'] ?? '')) . ': ' . trim((string) ($row['problem'] ?? 'not billed on this node'));
    }

    /**
     * Why the node holds a copy it should not bill, when the gym's moves
     * explain it. Only the latest move that involved this node counts: it
     * says whether the gym left this node or never finished arriving.
     */
    private function copyExplainedByMove(Gym $gym, ServerNode $node): ?string
    {
        try {
            $latest = TenantMigration::query()
                ->where('gym_id', $gym->id)
                ->where(function ($query) use ($node): void {
                    $query->where('from_node_id', $node->id)->orWhere('to_node_id', $node->id);
                })
                ->orderByDesc('id')
                ->first();
        } catch (\Throwable) {
            return null;
        }

        if (! $latest instanceof TenantMigration) {
            return null;
        }

        $switchedOver = $this->moveSwitchedOver($latest);

        if ((int) $latest->from_node_id === (int) $node->id && $switchedOver) {
            return 'left here when the gym moved to ' . $this->recordedHostLabel($gym);
        }

        if ((int) $latest->to_node_id === (int) $node->id && ! $switchedOver) {
            return 'copied here by a move that has not switched over, the gym is still on ' . $this->recordedHostLabel($gym);
        }

        // A move from this node that never switched over, or a move to this
        // node that did and was later undone by hand: nothing explains why
        // the admin records the gym somewhere else.
        return null;
    }

    /**
     * Whether a move switched the gym's record to its target. Older rows have
     * no flag; for them a completed move, or the log step the switch writes,
     * says it did (the same test tenant:purge-source-copy uses).
     */
    private function moveSwitchedOver(TenantMigration $migration): bool
    {
        $meta = is_array($migration->metadata) ? $migration->metadata : [];
        if (array_key_exists('cutover_applied', $meta)) {
            return (bool) $meta['cutover_applied'];
        }

        if (in_array((string) $migration->status, ['completed', 'cleanup_failed'], true)) {
            return true;
        }

        return collect(is_array($migration->migration_log) ? $migration->migration_log : [])
            ->contains(fn ($entry): bool => is_array($entry) && ($entry['step'] ?? null) === 'dns_updated');
    }

    private function recordedHostLabel(Gym $gym): string
    {
        if ($gym->server_node_id === null) {
            return 'the admin node';
        }

        $hostId = (int) $gym->server_node_id;
        if (isset($this->hostLabels[$hostId])) {
            return $this->hostLabels[$hostId];
        }

        $host = ServerNode::query()->find($hostId);

        return $this->hostLabels[$hostId] = match (true) {
            $host === null => 'node #' . $hostId . ', which is not registered any more',
            (bool) $host->is_admin_node => 'the admin node',
            default => 'node #' . $hostId . ' (' . $host->name . ')',
        };
    }

    /**
     * When each gym was first reported, so "since" survives while it lasts.
     *
     * @return array<string, string>
     */
    private function sinceByUuid(mixed $previous): array
    {
        $since = [];
        if (! is_array($previous)) {
            return $since;
        }

        foreach (['not_billed', 'left_copies'] as $list) {
            foreach (is_array($previous[$list] ?? null) ? $previous[$list] : [] as $row) {
                $uuid = is_array($row) ? trim((string) ($row['uuid'] ?? '')) : '';
                if ($uuid !== '' && $this->parseTime($row['since'] ?? null) !== null) {
                    $since[$uuid] = (string) $row['since'];
                }
            }
        }

        return $since;
    }

    private function parseTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
