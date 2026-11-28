<?php

declare(strict_types=1);

namespace App\Services\Offline;

/**
 * The shape of what travels between a gym's cloud node and the PC in the gym.
 *
 * Both ends have to agree on one thing exactly: what a foreign key is called
 * once it has been turned into a uuid. The sender writes it, the receiver
 * reads it, and if the two spell it differently the column silently arrives
 * empty — which on a NOT NULL foreign key is a row that never lands and on a
 * nullable one is a membership pointing at nobody.
 *
 * So the rule lives here once rather than as the same string expression in two
 * files that can drift.
 */
class OfflineWire
{
    /**
     * What a foreign key column is called on the wire.
     *
     *   user_id            → user_uuid
     *   membership_plan_id → membership_plan_uuid
     *   approved_by        → approved_by_uuid
     *
     * The trailing _id goes because `membership_plan_id_uuid` reads as though
     * it were the uuid of an id.
     */
    public static function uuidField(string $column): string
    {
        $base = str_ends_with($column, '_id')
            ? substr($column, 0, -3)
            : $column;

        return $base.'_uuid';
    }
}
