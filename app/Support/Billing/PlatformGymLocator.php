<?php

namespace App\Support\Billing;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Services\ClusterContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds the gym a platform Stripe object (a gym's own subscription, or a
 * checkout it paid for) belongs to.
 *
 * Stripe sends platform webhooks to the admin node, but gyms can be hosted
 * on other nodes. Gym ids differ between nodes, and a gym that moved leaves
 * a copy behind, so metadata.gym_id alone can name a different gym here.
 * The gym's uuid is the same on every node, so it decides when it is there.
 */
final class PlatformGymLocator
{
    /**
     * The gym this node hosts that a platform subscription belongs to, or
     * null when it is not for a gym hosted here.
     */
    public static function hostedGymForSubscription(object $subscription): ?Gym
    {
        $gymUuid = trim((string) data_get($subscription, 'metadata.gym_uuid', ''));
        if ($gymUuid !== '') {
            return self::hostedGymByUuid($gymUuid);
        }

        // Subscriptions made before the uuid was added. Stripe's own
        // subscription id is unique, so a hosted gym that already stores it
        // is the right one.
        $gym = self::hostedGymForSubscriptionId((string) data_get($subscription, 'id', ''));
        if ($gym instanceof Gym) {
            return $gym;
        }

        $gymId = (int) data_get($subscription, 'metadata.gym_id', 0);
        $gym = $gymId > 0 ? self::hostedGyms()->whereKey($gymId)->first() : null;
        if (! $gym instanceof Gym) {
            return null;
        }

        // The id alone could be another node's gym. Trust it when the
        // subscription's Stripe customer is this gym's, or when there is no
        // other node whose gym ids could clash with ours.
        $customer = data_get($subscription, 'customer');
        $customerId = trim((string) (is_object($customer) ? data_get($customer, 'id', '') : $customer));
        if ($customerId !== '' && $customerId === trim((string) $gym->stripe_customer_id)) {
            return $gym;
        }

        return self::isOnlyNode() ? $gym : null;
    }

    public static function hostedGymForSubscriptionId(string $subscriptionId): ?Gym
    {
        $subscriptionId = trim($subscriptionId);
        if ($subscriptionId === '') {
            return null;
        }

        return self::hostedGyms()->where('stripe_subscription_id', $subscriptionId)->first();
    }

    public static function hostedGymByUuid(string $gymUuid): ?Gym
    {
        $gymUuid = trim($gymUuid);
        if ($gymUuid === '') {
            return null;
        }

        return self::hostedGyms()->where('uuid', $gymUuid)->first();
    }

    /**
     * A gym whose own row places it on this node, by uuid. Only for events
     * the admin node forwarded here: the admin sent the event because it
     * says this node hosts the gym, and that is the fresher answer. The
     * hosted-gyms list here only arrives with the next heartbeat, so a node
     * that had not caught up acknowledged the event and dropped it, and the
     * admin never tried again.
     */
    public static function gymPlacedHereByUuid(string $gymUuid): ?Gym
    {
        $gym = self::hostedGymByUuid($gymUuid);
        if ($gym instanceof Gym) {
            return $gym;
        }

        $gymUuid = trim($gymUuid);
        $nodeUuid = trim((string) app(ClusterContext::class)->nodeId());
        if ($gymUuid === '' || $nodeUuid === '') {
            return null;
        }

        $node = ServerNode::query()->where('uuid', $nodeUuid)->first();
        if (! $node instanceof ServerNode) {
            return null;
        }

        return Gym::query()
            ->where('uuid', $gymUuid)
            ->where('server_node_id', (int) $node->id)
            ->first();
    }

    /**
     * This node's copy of a gym that another node hosts, found by uuid or
     * else by its Stripe subscription id. The admin node keeps such a copy
     * of every gym, with the node that hosts it. Null when the gym is hosted
     * here or is not known at all.
     */
    public static function gymHostedElsewhere(?string $gymUuid, ?string $subscriptionId = null): ?Gym
    {
        $gymUuid = trim((string) $gymUuid);
        $subscriptionId = trim((string) $subscriptionId);

        if ($gymUuid !== '') {
            $gym = Gym::query()->where('uuid', $gymUuid)->first();
        } elseif ($subscriptionId !== '') {
            $gym = Gym::query()->where('stripe_subscription_id', $subscriptionId)->first();
        } else {
            return null;
        }

        if (! $gym instanceof Gym || empty($gym->server_node_id)) {
            return null;
        }

        return self::hostedGyms()->whereKey($gym->id)->exists() ? null : $gym;
    }

    /**
     * The node that hosts a gym, when it is a different node from this one.
     */
    public static function hostingNode(Gym $gym): ?ServerNode
    {
        $node = empty($gym->server_node_id) ? null : ServerNode::query()->find((int) $gym->server_node_id);
        if (! $node instanceof ServerNode || $node->is_admin_node) {
            return null;
        }

        return (string) $node->uuid === trim((string) app(ClusterContext::class)->nodeId()) ? null : $node;
    }

    public static function isOnlyNode(): bool
    {
        try {
            return app(ClusterContext::class)->role() !== 'client'
                && ! ServerNode::query()->where('is_admin_node', false)->exists();
        } catch (\Throwable) {
            // Unsure means do not guess which gym the money was for.
            return false;
        }
    }

    /**
     * Gyms this node hosts. On the admin node that includes gyms placed on
     * an admin node row, even when this node's own uuid does not match that
     * row: those gyms are hosted here, and no other node would take their
     * renewals, failed payments or cancellations.
     *
     * @return Builder<Gym>
     */
    private static function hostedGyms(): Builder
    {
        $adminNodeIds = [];
        try {
            if (app(ClusterContext::class)->role() === 'admin') {
                $adminNodeIds = ServerNode::query()
                    ->where('is_admin_node', true)
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
            }
        } catch (\Throwable) {
            $adminNodeIds = [];
        }

        if ($adminNodeIds === []) {
            return Gym::query()->hostedOnThisNode();
        }

        return Gym::query()->where(function (Builder $query) use ($adminNodeIds): void {
            $query->hostedOnThisNode()->orWhereIn('server_node_id', $adminNodeIds);
        });
    }
}
