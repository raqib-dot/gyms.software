<?php

/*
|--------------------------------------------------------------------------
| Kiosk offline mode
|--------------------------------------------------------------------------
|
| The same codebase runs in two places. On a gym's cloud node it is the
| `cloud` role: it answers a hub's pulls and pushes. On the Windows PC in the
| gym it is the `hub` role: it serves the kiosks over the LAN and carries one
| conversation with the cloud.
|
| Nothing here switches on by itself. A node with no OFFLINE_ROLE set is a
| plain cloud node that has never heard of a hub, which is what every existing
| install is.
|
| This is deliberately not config/cluster.php. That file's node_role says
| whether a node is the admin or a client in the cluster, and about twenty
| places branch on `!== 'admin'`. A hub is not a third kind of cluster node —
| it is a LAN peer of exactly one gym — so it gets its own axis rather than a
| new value that would quietly change what those twenty checks mean.
|
| Full design: docs/KIOSK_OFFLINE_MODE.md
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Role
    |--------------------------------------------------------------------------
    |
    | 'cloud' — the gym's node. Answers hubs.
    | 'hub'   — the PC in the gym. Serves kiosks, syncs to the cloud.
    |
    */

    'role' => env('OFFLINE_ROLE', 'cloud'),

    /*
    |--------------------------------------------------------------------------
    | Hub identity (hub role only)
    |--------------------------------------------------------------------------
    |
    | Written by `php artisan offline:activate` on first connection. The token
    | is the plaintext half of what the cloud stores hashed.
    |
    */

    'hub' => [
        'uuid' => env('OFFLINE_HUB_UUID'),
        'token' => env('OFFLINE_HUB_TOKEN'),
        'gym_id' => env('OFFLINE_HUB_GYM_ID') ? (int) env('OFFLINE_HUB_GYM_ID') : null,

        // The gym's cloud node. Where pulls and pushes go.
        'cloud_url' => env('OFFLINE_CLOUD_URL'),

        // What the tablets should call this PC. Handed to the kiosk so it can
        // decide whether to talk to us or to the cloud. Must be reachable from
        // the tablets, so a LAN address or hostname, never 127.0.0.1.
        'lan_url' => env('OFFLINE_HUB_LAN_URL'),

        // A name for the owner's status page, when one PC is not obvious.
        'label' => env('OFFLINE_HUB_LABEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sync timings
    |--------------------------------------------------------------------------
    */

    'sync' => [
        // How often the scheduler pulls the mirror and flushes the outbox.
        'pull_seconds' => (int) env('OFFLINE_PULL_SECONDS', 60),
        'push_seconds' => (int) env('OFFLINE_PUSH_SECONDS', 30),

        // Rows per table per pull, and events per push. Kept modest so one
        // page fits comfortably in a request on a gym's upstream.
        'pull_chunk' => (int) env('OFFLINE_PULL_CHUNK', 500),
        'push_chunk' => (int) env('OFFLINE_PUSH_CHUNK', 100),

        // HTTP timeouts for the hub's calls to the cloud. A hub that waits
        // forever on a dead line is a hub that stops serving kiosks.
        'connect_timeout' => (int) env('OFFLINE_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('OFFLINE_TIMEOUT', 30),

        // An event that has failed this many times stops being retried and is
        // shown to the gym instead. It is never deleted. Only the server's
        // answer about the event itself counts: a request the server turned
        // away whole (an HTTP error) is retried for as long as it takes.
        'max_attempts' => (int) env('OFFLINE_MAX_ATTEMPTS', 25),

        // Seconds without the server answering a fetch before this PC counts
        // itself as cut off. Fetches go every minute, so the default is three
        // missed in a row. Being cut off is what switches the one-classes-kiosk
        // rule on; while the line is up, every classes kiosk books as normal.
        'cut_off_after' => (int) env('OFFLINE_CUT_OFF_AFTER', 180),

        // Seconds to wait before attempt N. The last value repeats once the
        // list runs out, so a hub that has been off for a weekend is trying
        // every fifteen minutes rather than every five seconds.
        'backoff' => [5, 15, 60, 300, 900],
    ],

    /*
    |--------------------------------------------------------------------------
    | The mirror: what the cloud sends down
    |--------------------------------------------------------------------------
    |
    | Read-mostly reference data the kiosks need to work with nobody watching.
    | Order matters: a table is pulled after anything it points at, so the hub
    | never holds a membership whose member has not arrived yet.
    |
    | 'scope'  how rows are narrowed to this hub's gym.
    |            'gym'  — a gym_id column
    |            'id'   — the gyms row itself, matched on id
    |            'none' — not gym-scoped, sent whole
    | 'key'    the column identifying a row on both sides, and the tie-break
    |          that stops a page boundary inside one timestamp skipping rows.
    | 'since'  the watermark column.
    |
    | Deletions need no special handling on most of these: User, Membership,
    | GymClass and Product all use SoftDeletes, so a delete bumps updated_at
    | and arrives as an ordinary change carrying deleted_at.
    |
    */

    'mirror' => [
        // Its page also carries the gym's package and add-ons on every pull,
        // since those tables are not mirrored. See OfflineEntitlements.
        'gyms' => ['scope' => 'id', 'key' => 'id', 'since' => 'updated_at'],
        // No uuid on this one. Its unique key column is what identifies a
        // setting on both sides.
        'settings' => ['scope' => 'none', 'key' => 'id', 'since' => 'updated_at', 'match' => 'key'],
        'users' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'membership_plans' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'memberships' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'product_categories' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'products' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'gym_classes' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'class_schedules' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'class_bookings' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'passes' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        'terminals' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at'],
        // Every /api/kiosk/{token} request is checked against this table
        // before anything else runs, so a hub without it turns every tablet
        // away. No uuid here: token_hash is unique and never changes on a
        // row (a new link is a new row, the old one is revoked), so it is
        // what identifies a link on both sides.
        'kiosk_links' => ['scope' => 'gym', 'key' => 'id', 'since' => 'updated_at', 'match' => 'token_hash'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Foreign keys, as uuids
    |--------------------------------------------------------------------------
    |
    | Neither side may use the other's row ids.
    |
    | Both sides are MySQL tables with AUTO_INCREMENT primary keys, and
    | inserting an explicit id raises that table's counter. So a hub that wrote
    | its rows at some high id, or a cloud that accepted one, would shove its
    | own sequence up to meet it and the two would start handing out the same
    | numbers. There is no id range that stays safely disjoint.
    |
    | Every one of these tables already carries a unique `uuid`, so that is the
    | identity that travels. Ids stay local to the side that issued them: the
    | mirror swaps each foreign key for the uuid of the row it points at, and
    | the receiver looks that uuid up in its own tables to get its own id.
    |
    | column => the table it points into. A column whose target is not mirrored
    | (class_bookings.transaction_id — sales go up, never down) resolves to
    | null on the hub, which is correct: the hub has no such transaction.
    |
    | gym_id is not here. It is not remapped, because a hub is a copy of
    | exactly one gym and carries that gym's row at the cloud's id: the
    | applier keeps the id for the one table mirrored with scope 'id'.
    |
    */

    'relations' => [
        'users' => [
            'trainer_id' => 'users',
            'approved_by' => 'users',
            'desk_hold_by' => 'users',
        ],
        'memberships' => [
            'user_id' => 'users',
            'membership_plan_id' => 'membership_plans',
            'previous_plan_id' => 'membership_plans',
            'pending_plan_id' => 'membership_plans',
        ],
        'gym_classes' => [
            'default_trainer_id' => 'users',
        ],
        'class_schedules' => [
            'gym_class_id' => 'gym_classes',
            'trainer_id' => 'users',
            'substitute_trainer_id' => 'users',
            'parent_schedule_id' => 'class_schedules',
        ],
        'class_bookings' => [
            'class_schedule_id' => 'class_schedules',
            'user_id' => 'users',
            'membership_id' => 'memberships',
            'transaction_id' => 'transactions',
        ],
        'products' => [
            'product_category_id' => 'product_categories',
        ],
        'passes' => [
            'user_id' => 'users',
        ],
        'kiosk_links' => [
            'created_by' => 'users',
        ],

        // Tables that only ever travel upwards: what the gym did while the
        // line was down. They are not in `mirror` — nothing sends them back —
        // but their foreign keys still have to cross as uuids, because a
        // user_id from a PC in a gym means nothing on the cloud node.
        //
        // The external references on these are deliberately absent:
        // gocardless_*, tide_* and provider_* are other companies' ids and
        // already mean the same thing on both sides, and transactions
        // .client_sale_id is a till's own handle on a sale, not a row here.
        'check_ins' => [
            'user_id' => 'users',
            // The member who brought a guest (the per-member guest limit).
            'host_member_id' => 'users',
            'membership_id' => 'memberships',
            'terminal_id' => 'terminals',
            'webcam_capture_id' => 'webcam_captures',
        ],
        'transactions' => [
            'user_id' => 'users',
            'staff_id' => 'users',
            'membership_id' => 'memberships',
            'original_transaction_id' => 'transactions',
            'terminal_id' => 'terminals',
        ],
        'transaction_items' => [
            'transaction_id' => 'transactions',
            'product_id' => 'products',
            'membership_plan_id' => 'membership_plans',
            'class_booking_id' => 'class_bookings',
        ],
        'payments' => [
            'user_id' => 'users',
            'transaction_id' => 'transactions',
            'membership_id' => 'memberships',
            'original_payment_id' => 'payments',
            'terminal_id' => 'terminals',
        ],
        'webcam_captures' => [
            'user_id' => 'users',
            'terminal_id' => 'terminals',
            'check_in_id' => 'check_ins',
        ],
        'pass_usages' => [
            'pass_id' => 'passes',
            'user_id' => 'users',
            'check_in_id' => 'check_ins',
            'class_booking_id' => 'class_bookings',
        ],
        'turnstile_events' => [
            'user_id' => 'users',
            'terminal_id' => 'terminals',
            'check_in_id' => 'check_ins',
        ],
        'incidents' => [
            'reported_by_user_id' => 'users',
            'related_member_id' => 'users',
        ],
        'feedback' => [
            'user_id' => 'users',
            'trainer_id' => 'users',
            'class_booking_id' => 'class_bookings',
            'class_schedule_id' => 'class_schedules',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | What never goes down the wire
    |--------------------------------------------------------------------------
    |
    | You chose to mirror the full member record, so this list is short on
    | purpose. What stays on the cloud is only what would let the PC in the gym
    | act as a member, a manager or the gym: password hashes, two-factor seeds,
    | staff till PINs, and the gym's provider credentials.
    |
    | pin_code and biometric_template are NOT here, though both are hidden on
    | the User model. They are how a kiosk recognises somebody with the line
    | down, so a hub without them could not sign anybody in — which is the
    | whole point of the exercise. pin_code does not travel as stored: each
    | side encrypts it with its own app key, so it is sealed for the trip
    | with a key made from the hub token (OfflinePinWire).
    |
    */

    'redact' => [
        'users' => [
            'password',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
            // The staff till PIN that approves refunds and discounts. It is only
            // 4 to 6 digits, so anyone who could read the PC's database could
            // crack an owner's or manager's in minutes and approve at the till
            // as them. The hub never checks till PINs, so it loses nothing.
            'till_pin_hash',
        ],
        'gyms' => [
            'mailcast_workspace_api_token_encrypted',
        ],
        // The hub checks a tablet's token and secret against the hashes,
        // which do travel. These are the token and secret themselves,
        // encrypted with the cloud's key, and the PC has no use for them.
        'kiosk_links' => [
            'token_encrypted',
            'secret_encrypted',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Standing in for what was withheld
    |--------------------------------------------------------------------------
    |
    | users.password is NOT NULL with no default, and the mirror strips it. So
    | a member row would fail to insert on the hub and the gym would have a PC
    | with no members in it — the redaction above would quietly break the whole
    | point of the exercise.
    |
    | '@random' writes 60 random characters. It is not a hash of anything, so
    | there is no password that matches it and nobody can sign in as that
    | member from the hub. Nothing is lost: kiosks recognise people by PIN, QR,
    | RFID or finger, and the member portal is not served from a hub.
    |
    | Only applied on insert, and only where the column arrived empty.
    |
    */

    'defaults' => [
        'users' => [
            'password' => '@random',
        ],
        // NOT NULL too. A random value is not something the hub's key can
        // decrypt, so KioskLink::token() reads it as "no token", which is the
        // truth on this PC.
        'kiosk_links' => [
            'token_encrypted' => '@random',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Settings rows held back
    |--------------------------------------------------------------------------
    |
    | Settings are key/value with a type column, and 'encrypted' is how this
    | app stores a credential in that table. A hub cannot use one offline —
    | they address cloud services — so the whole row stays behind rather than
    | being sent with an empty value, which would read on the hub as "the gym
    | has not configured this" and switch integrations off.
    |
    */

    'skip_setting_types' => ['encrypted'],

    /*
    |--------------------------------------------------------------------------
    | Leases
    |--------------------------------------------------------------------------
    |
    | One classes kiosk may book offline, so two tablets cannot sell the last
    | place in a class between them. The holder renews while it is on screen;
    | the lease lapses on its own so a tablet that dies does not lock the gym
    | out of offline booking until somebody notices.
    |
    */

    'leases' => [
        'classes_booking_ttl' => (int) env('OFFLINE_CLASSES_LEASE_TTL', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | How a kiosk picks between the hub and the cloud
    |--------------------------------------------------------------------------
    |
    | The tablet uses the cloud, and falls back to the hub only while the
    | cloud cannot be reached. timeout_ms is how long it gives the hub (and a
    | cloud it already thinks is down) before deciding it is not there,
    | interval_ms how often it looks again at a hub that did not answer.
    |
    */

    'probe' => [
        'timeout_ms' => (int) env('OFFLINE_PROBE_TIMEOUT_MS', 1500),
        'interval_ms' => (int) env('OFFLINE_PROBE_INTERVAL_MS', 15000),
        // While a tablet is on the PC because the gym's server stopped
        // answering, how often it asks the server again. It goes back the
        // moment the server answers.
        'cloud_interval_ms' => (int) env('OFFLINE_CLOUD_PROBE_INTERVAL_MS', 5000),
    ],

];
