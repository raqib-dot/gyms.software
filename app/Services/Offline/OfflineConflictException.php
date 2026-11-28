<?php

declare(strict_types=1);

namespace App\Services\Offline;

use RuntimeException;

/**
 * This event will never work, however many times the hub sends it.
 *
 * The distinction this carries is the whole reason it exists. An ordinary
 * failure is ours — the database was busy, a deadlock, a bug — and the hub
 * should keep the item and try later. A conflict is a disagreement about the
 * world: a sale adjusting stock for a product that was deleted here months
 * ago, a row with no uuid to match on. Retrying that is just a slower way of
 * never succeeding, and it holds up everything queued behind it.
 *
 * So this is answered 'conflict': the hub drops the item and shows the gym
 * what was dropped. The message reaches a gym owner, not a developer.
 */
class OfflineConflictException extends RuntimeException
{
}
