# Kiosk offline mode

A gym whose internet drops keeps signing members in, selling, booking classes and
registering new members. It does that against a MySQL database on a PC in the
building. While the line is up the kiosks use the gym's cloud node as they always
have; the PC only stands in while the cloud cannot be reached. When the line comes
back, the kiosks go straight back to the cloud and everything that happened on the
PC is sent up within seconds.

## Shape

```
        Cloud node (Laravel + MySQL, one per gym)
                  ▲
                  │  pull mirror down  /  push events up
                  │  (HTTPS, hub token, idempotent)
                  ▼
   Offline hub: the gym's Windows PC
     • MySQL                the local copy of the gym
     • the same Laravel app running against it
     • kiosk-service        fingerprint + turnstile relay + database sync
                            (database sync is what runs the pull and push)
                  ▲
                  │  LAN HTTP, only while the cloud cannot be reached
                  ▼
        Kiosk tablets  ×N   (check-in, check-out, classes, registration, POS)
                  │
                  └──── HTTPS to the cloud node whenever it answers
```

The hub runs **the same Laravel codebase** as the cloud node, against a local
MySQL with the same migrations. That is the whole reason this is affordable:
membership validity, class capacity, POS pricing and check-in rules are the
exact code the cloud runs. There is no second implementation to drift.

## The three rules

**1. The hub is the only thing that syncs.**
Tablets never sync. While the cloud answers they talk to it directly; while it
does not they talk to the hub over the LAN, and the hub owns the one
conversation with the cloud about what happened in between. One syncing party
means no tablet-versus-tablet conflict, whatever the tablet count.

**2. A tablet uses the cloud whenever it can reach it, and the hub only when it cannot.**
Offline mode kicks in only when the online service is gone. Each tablet asks the
cloud's `/up` every five seconds (`offline.probe.cloud_interval_ms`), and the
browser's own `offline` event marks it down at once, so the tablet knows the line
has dropped before a member taps rather than by making them wait out a request.
While the cloud is down every request goes to the hub; the moment `/up` answers
again the tablet is back on the cloud. A tablet that can reach neither is down.

The cloud hands tablets the hub's address from the `offline_hubs` row the hub
registered at activation (`KioskController::registeredHubLanUrl()`), since the
kiosk page is served by the cloud, which has no `OFFLINE_HUB_LAN_URL` of its own.

The price of cloud-first is the moment of switching. A change sent to the cloud
whose answer never came back may have landed there, so the kiosk does not quietly
send it to the hub as well — that could sign somebody in twice or ring a sale up
twice. It tells the member the connection dropped and to try again, and that
retry goes to the hub. Reads are repeated on the hub straight away. And the hub's
copy is only as fresh as its last fetch when the line drops, which is why the
installer fetches every 20 seconds rather than every 60.

Two tablets can briefly disagree about whether the cloud is up (one checked a
second before the other). What each writes still ends up in the cloud — the
hub's share arrives with its next push — so the cost is a few seconds in which a
class place could be sold on both sides, not lost data.

**3. Anything sent twice must be free.**
Every queued item carries an `event_id` the hub generated. The cloud claims that
id before doing any work, so the retry after a lost reply is answered
`duplicate` instead of ringing the sale up again. This is the contract
`PosSyncService` already uses, and it is reused verbatim:

| Ack | The hub does |
|---|---|
| `applied` | Done. Drop it from the outbox. |
| `duplicate` | Already done. Drop it. |
| `conflict` | This will never work. Drop it and show the gym why. |
| `error` | Our fault. Keep it, send it again later. |

Anything the cloud cannot parse — including event types from a hub on an older
build — is accepted and dropped, never refused. One unknown item must not be
able to wedge every sale queued behind it.

## First connection

A hub is useless until it has been online once. Activation is:

1. Platform staff make a code on the gym's cloud node:
   `php artisan offline:hub-code <gym id>`. There is no owner page for this
   yet. The code lives in that node's cache, works once and lasts 30 minutes.
2. The installer on the PC posts it to `/api/offline/hubs/activate`.
3. The cloud returns a hub uuid and token, and records the hub against the gym.
4. The hub pulls a full mirror — every table in `offline.mirror`, from zero.
5. From then on it pulls deltas and pushes its outbox on a timer.

The token is stored hashed on the cloud. The hub keeps the plaintext in its
local `.env`. It does not expire. A PC that is stolen, sold or replaced is
stopped with `php artisan offline:hub-revoke <hub uuid>` (the uuid is in
`offline:status`): its token is refused from the next request and kiosks are
no longer given its address. What it already sent stays.

**PINs.** The PC gets its own `APP_KEY` from the installer and never the
cloud's, so a PIN stored on one side cannot be read on the other. PINs cross
sealed with a key made from the hub's token (`OfflinePinWire`), which both
ends hold, and are stored again under the local key. A PIN pushed up for a
member who joined on the PC is dropped if the cloud gave the same PIN to
another member of the gym meanwhile; staff give that member a new one.

**QR codes do not work on the PC.** A code names the member by row id, and
ids differ between the cloud and the PC, so honouring a cloud code there
could sign in somebody else. The PC signs with a key derived from its own
(`MemberQrPayload`), so cloud codes are refused even if the keys are copied
across, and the kiosk asks the member for their PIN instead.

## Pulling the mirror down

Cursor-based, per table. Each table has a watermark in `offline_cursors`
(`updated_at` plus a tie-breaking id), and the cloud returns rows newer than it,
oldest first, in pages.

Deletions ride along for free on the tables that matter: `User`, `Membership`,
`GymClass`, `Product` and `Transaction` all use `SoftDeletes`, so a delete bumps
`updated_at` and sets `deleted_at`. The row arrives as an ordinary change.

Mirrored down: users, gyms, settings, membership_plans, memberships,
gym_classes, class_schedules, class_bookings, products, product_categories,
passes, terminals, kiosk_links.

**kiosk_links.** Every `/api/kiosk/{token}` request is checked against this
table first, so a hub without it turns every tablet away. It has no uuid, so
it is matched on `token_hash`. Only the hashes travel: `token_encrypted` and
`secret_encrypted` stay in the cloud, and the hub fills `token_encrypted` with
a random value its key cannot read.

**The gym's own row lands at the cloud's id.** `gym_id` is never remapped, so
every member, membership and class arrives pointing at the cloud's gym id, and
the hub's `gyms` row has to sit at that id for them to get past their foreign
keys. It is the one table mirrored with scope `id`, and the only place the hub
keeps the sender's id. Its foreign keys into tables the hub never has
(`server_node_id`, `gym_package_id`, `gym_network_id`) are stored as null.

A hub that pulled before this worked has no gym row at all, and every table's
cursor has already moved past the rows it refused. Two things recover it
without waiting for somebody to edit the gym in the cloud:

- at the start of each pull, if the gym row is missing, the `gyms` cursor goes
  back to the start (`OfflineHubClient::fetchGymAgainIfMissing()`);
- when the gym row is inserted on a pull, every other table's cursor goes back
  to the start (`OfflineMirrorApplier::startOtherTablesAgain()`), so the
  members, memberships and classes refused for want of it come down. On a
  fresh hub the gym is pulled first and the other tables have not started, so
  this costs nothing there. A gym row found at the wrong id is moved to the
  cloud's id and restarts the other tables the same way.

If the gym row still cannot land, only that one row is asked for again on the
next pull, not the whole gym.

**What the gym pays for travels with the gym row.** Packages, networks and
add-ons are not mirrored, and the hub cannot ask the admin node, yet every
kiosk screen is gated on a feature (`classes`, `kiosk_qr_code`, `fingerprint`,
`kiosk_rfid`, `kiosk_pin`, POS). So every pull of the `gyms` table also carries
`entitlements`: the package the server resolves for the gym (network and
package-assignment rules already applied; only codes, flags, features and
limits, no prices or Stripe ids) and the gym's active add-ons, each with the
feature it unlocks (`OfflineEntitlements::snapshot()`). It rides on every pull
rather than the cursor, because an add-on or a package can change without the
gym row changing.

The hub keeps the last answer in the `offline.hub.entitlements` setting, a key
the server never has, so the settings mirror never writes over it. On a hub,
`Gym::effectiveGymPackage()`, `activePackageAddon()` and the add-on grant check
read that answer instead of looking anything up, so every rule built on them
runs the server's code. The plan's status and dates come from the mirrored gym
row, so a trial that ends during an outage still ends on time.

It fails closed. With no answer on record, or one for another gym, the hub has
no package and kiosk features stay off; a local package row is never used. A
server that says "no package" is believed. A server that could not work the
answer out leaves it off the page, and the hub keeps the last one.

**The settle window.** A row's `updated_at` is stamped when it is written, not
when its transaction commits, and some requests hold a transaction open for
seconds (selling a membership sends the staff email and SMS before it
commits). So the cloud sends every row up to a second ago, but the cursor only
moves over rows older than `OfflineMirrorService::SETTLE_SECONDS` (300). Rows
newer than that are sent again on each pull until they settle. Landing a row
twice is an update by uuid, so the cost is some repeated rows.

The price is that for five minutes after the cloud changes a row, every pull
overwrites the hub's copy of it, counters included (`booked_count`,
`check_ins_this_period`, `stock_quantity`). That is only safe because a count
travels up as a delta and the cloud stamps `updated_at` when it applies one
(`OfflineSyncService::adjust()`): the corrected row is newer than the hub's
cursor, so it comes back down on the next pull. Without that stamp a delta that
landed after the row had settled would stay behind the cursor, and the hub
would keep a lower count and could overbook in the next outage. Between the
line coming back and the hub's queued deltas landing, the hub can briefly show
the cloud's count without its own offline changes; it catches up once the push
has gone through.

## Pushing events up

The hub records every local write that the cloud has not seen into
`offline_outbox`, then flushes in `sequence_no` order.

Pushed up: check-ins, check-outs, class bookings and cancellations, member
registrations, fingerprints saved on the hub, memberships taken or renewed,
POS sales and their payments, turnstile events, pass usages.

A class's place counts (`booked_count`, `waitlist_count`, `attended_count`)
go up as deltas on `class_schedules`. That is the only thing a hub may change
on a session: `OfflineSyncService::ADJUST_ONLY` lets those three numbers
through, one place at a time (a step other than +1 or -1 is skipped and
logged), never below zero, and nothing else on the row.

A kiosk pay-at-reception sale carries a note in `transactions.staff_notes`
with the hub's own member, membership and plan ids. They are plain text, so
nothing maps them; the cloud strips them on push, and the desk reads the
sale's member, membership and order lines instead.

**Photos do not travel yet.** The hub mirrors `users.photo_path` but not the
picture, and nothing sends a picture up. So the hub never asks a member for a
photo at check-in (the cloud asks the ones who really have none), and the
cloud drops a pushed `photo_path` that points at a file it does not have: a
member who joined on the hub has no photo there and is asked for one at their
next visit. Check-in photos taken on the hub stay on the PC. Carrying the
pictures needs its own upload channel, sized by bytes rather than by events.

**Fingerprints.** The hub matches fingers against its own engine, the
`BIOMETRIC_URL` KS-Auto writes into its `.env`, even when the gym's settings
name a Cloudflare tunnel: that tunnel needs the internet the hub is covering
for.

Any finger saved on the hub, at a kiosk registration or when the kiosk offers
setup after a sign-in, goes up as its own `member.fingerprint_saved` event on
the member's stream. It carries only `uuid`, `biometric_template`,
`has_biometric_enrolled`, `fingerprint_id`, `fingerprint_enrolled_at` and
`updated_at`. The rest of the hub's copy of the member is only as fresh as its
last pull, and the cloud writes every column it is sent, so a whole row would
undo a suspension, desk hold, erasure, card change or opt-out made on the
cloud during the outage. The cloud also never moves a member's `updated_at`
backwards on a push.

**Users rows in general.** A users op from the hub overwrites every column it
carries. Only new members go up whole (kiosk registration); anything that
changes an existing member on the hub must send just the columns it changed.

Order matters within a member: a registration must land before the membership
that references it. The outbox is drained in sequence and a `conflict` on an
item does not stop the ones behind it, but an `error` holds that member's later
items back.

**Member numbers.** While the line is down the hub and the cloud both hand out
the gym's next number, and `users.member_number` is unique across the whole
node. The cloud decides. A kiosk registration whose number is already held
there is given a free one (the gym's sequence is tried a few times, then the
random format), stamped so the new number comes back down; if none is free it
lands with no number and a warning is logged. On the hub, a local member who
holds the number of a member arriving from the cloud gives it up, in the same
transaction as that member's row, so a row that cannot land does not leave the
local member without a number.

### Deploying the stand-in repair (Sep 2026)

Migration `2026_09_27_214500_repair_class_places_and_fingerprints_sent_from_gym_pcs`
runs only on a node with rows in `offline_hubs`. It recounts upcoming class
places and stamps the changed sessions so the PC fetches them, and gives
members who joined on a PC the `fingerprint_id` finger sign-in looks for.
Past sessions are not recounted: booked and attended figures in reports for
earlier outages may still be low.

It does not change anyone's plan. After `migrate` on every node that has gym
PCs, search that node's log for `GYM PC PLAN CHECK`. Each entry lists
memberships where a desk payment for a PC sale may have moved the member onto
another plan (`paid_for_plan_id` against `now_on_plan_id`). Contact each gym
with its list; the gym decides which plan the member stays on and whether
anything is owed or refunded. No entry means nothing to do.

## What runs the sync

The kiosk service on the PC (`kiosk-service/src/sync`, switched on with
`DATABASE_SYNC_ENABLED=true`). It is the process that is already always running
there, so the sync needs nothing else scheduled on the machine.

It holds no sync rules of its own. Every 30 seconds it runs
`php artisan offline:sync --push --json` in the app folder, every 60 seconds
`--pull` (20 on a PC set up by the installer), one run at a time, and reads the
one line of JSON the command prints:
whether the server answered, how much is waiting to go up, how much the server
refused. That is served on `http://127.0.0.1:8788/status` for the tray and the
installer. While the cloud cannot be reached, a cheap check with no PHP in it
(`GET <cloud>/up`) runs every 5 seconds (`DATABASE_SYNC_RECONNECT_SECONDS`), and the
moment the cloud answers a full run goes both ways: the queue goes up and what
changed on the cloud meanwhile comes down, instead of waiting out the half-minute. After an outage it keeps sending, batch after batch, until
the queue is empty rather than waiting out the interval between each.

Two things follow from doing it this way:

- **Laravel's scheduler must not run on the PC.** `schedule:work` would run the
  server's billing, email and clean-up jobs against the local copy. The two
  `offline:sync` entries in `routes/console.php` are still there for a PC set
  up without the kiosk service, and `offline:sync` takes a file lock per
  direction, so a run started by one can never overlap a run started by the
  other.
- **The PC knows when it is cut off.** Every fetch that works stamps
  `offline_cursors.last_pulled_at`, changed rows or not. When the newest stamp
  is older than `offline.sync.cut_off_after` (180 seconds, three missed
  fetches) `OfflineCloudContact::isCutOff()` is true. That is what switches the
  one-classes-kiosk rule on.

A server that answers with a refusal (HTTP 401: the token is no longer
accepted) is reported separately from a server that does not answer. The first
will not fix itself; the second is what the PC is for.

## Classes: one kiosk

You asked for a single classes kiosk offline, so capacity cannot be double-sold.
Enforced as a lease in `offline_leases`, asked for on the booking itself
(`KioskController::refuseBookingHeldByAnotherKiosk()`, in front of all three
kiosk booking endpoints). The first classes kiosk to book while the PC is cut
off holds `classes.booking` for the gym, and each booking renews it. A second
classes kiosk is answered 409 with a message sending the member to the other
screen.

Two tablets opened on **one** kiosk link are told apart by `X-Terminal-Id`, and
that needs setting up: the app ships with every tablet calling itself
`front-kiosk-1`, and two tablets sharing both a link and that default look like
one screen to the lease, so both would book. Give each tablet its own terminal
id on its setup screen, or give the second one its own kiosk link. Two tablets
on two links are safe without any of this, because the link token already
differs.
The lease expires on its own two minutes after the holder's last booking, so a
tablet that dies does not lock the gym out: the second screen takes over by
itself.

The rule only applies while the PC is cut off. On the gym's server, and on a PC
whose line is up, every classes kiosk books as it always has.

### Which class the kiosk means

A classes kiosk renders its list from whichever side served the page, and books
against whichever side answers — and those stop being the same machine the
moment the line drops. So the list cannot be handed row ids: class #3 on the
gym's server is a different class on the PC, and a tablet that loaded its list
while the line was up would book somebody into whatever happened to be third.
Nobody would find out until two people turned up for one bike.

`kioskSchedulePayload()` therefore hands the kiosk each schedule's **uuid**, and
`KioskController::resolveKioskSchedule()` resolves it against whichever database
is local. Row ids are still accepted: kiosks sit on one page for days, and the
tablets that were on the classes screen when this shipped are still holding a
list of them. A handle this side has never seen is refused rather than guessed
at — `tests/Feature/KioskClassScheduleIdentityTest.php`.

This is the same rule the sync itself follows, arriving at the same answer for
the same reason: ids are local, uuids travel.

Check-in, check-out and POS have no such limit. They write to one shared MySQL
on the hub, which serialises them the same way the cloud would.

## Card payments offline

Stripe Terminal as wired today is **server-driven**: Laravel calls Stripe's API
to put an amount on the reader. That needs the internet, so it cannot work on a
hub that has lost it.

You chose Stripe's Terminal **offline mode**, which is store-and-forward in the
Terminal Android SDK. That is APK work, not server work: the SDK moves into the
kiosk app, the app takes the payment against a locally-cached connection token,
and Stripe forwards it when the tablet is back. Its limits are Stripe's, not
ours, and the gym carries them:

- card-present only, no manual entry;
- per-transaction and total offline amount caps set in the Stripe dashboard;
- no refunds while offline;
- a payment that declines on forward is the gym's loss to chase.

Until that APK ships, offline registration and POS take cash or
pay-at-reception, and the charge is queued for staff. See "Status" below.

## Status

Built and covered by tests (`tests/Feature/Offline*Test.php`, and
`kiosk-service/test/sync.test.mjs` for the database sync):

| Piece | Where |
|---|---|
| Hub registry, activation codes, tokens | `OfflineHubActivationService`, `offline:activate`, `offline:hub-code`, `offline:hub-revoke` |
| Mirror pull, cloud → hub | `OfflineMirrorService`, `OfflineMirrorApplier` |
| The gym's package and add-ons on the hub, so kiosk features work offline | `OfflineEntitlements`, read by `Gym::effectiveGymPackage()` and `Gym::activePackageAddon()` |
| Event push, hub → cloud, with the four acks | `OfflineSyncService`, `OfflineHubClient` |
| The queue itself | `OfflineOutboxRecorder`, `offline_outbox` |
| Kiosk routing: cloud first, hub while the cloud is down, back within seconds | `resources/js/kiosk/index.tsx` (`startCloudWatch`, `requestJson`), `KioskController::kioskOfflinePayload()` |
| Classes single-kiosk lease, enforced on the kiosk booking endpoints | `OfflineLeaseService`, `OfflineCloudContact`, `KioskController::refuseBookingHeldByAnotherKiosk()` |
| What runs the sync on the PC, and its status API | `kiosk-service/src/sync`, `offline:sync --json` |
| A status command for somebody at the PC | `offline:status` |
| Setting the PC up: MySQL, PHP, Caddy, the app, its `.env`, migrations, the web service, activation | KS-Auto `components.database` (`KS-Auto/KioskServiceDeployer/README.md`, "Offline database"), `scripts/Build-OfflineApp.ps1` |

Every way a kiosk changes the world is on the queue:

| What happened | Hooked at |
|---|---|
| Somebody signs in | `CheckInService::queueForCloud()` |
| Somebody leaves | `CheckInService::queueCheckOutForCloud()` — covers tapping out, guests, the desk resetting somebody, end of day and the stale-visit sweep |
| A class is booked, cancelled, promoted off the waitlist, attended or missed | `ClassBookingService::queueBookingForCloud()` |
| A sale is rung up, paid, split-tendered, voided or refunded | `TransactionService::queueSaleForCloud()` |
| A shelf moves | `ProductService::queueStockChangeForCloud()` — the choke point every sale, refund and manual count goes through |
| Somebody joins, renews, pauses, resumes, cancels or changes plan | `MembershipService::queueMembershipForCloud()` |
| Somebody registers at a kiosk | `KioskController::queueMemberRegistrationForCloud()` |

Two rules run through all of them. A row travels whole and is matched on its
uuid, so sending it again is an update rather than a second copy — which is
what makes a replayed queue free. A **count** travels as a delta, never as a
total: the front desk is moving the same numbers while the PC is offline, and a
total would throw away whichever side's work landed first.

A visit also moves the member's **last visit**. A sign-in on the server sets
`users.last_check_in_at` and the membership's `last_check_in_at` in
`CheckInService`, but a visit from the hub lands as a plain `check_ins` row, so
the cloud sets both when a successful one lands
(`OfflineSyncService::moveLastVisitForward()`). Reach's visit segments, the
dormant-members report and the churn score read them. The date only ever moves
forward: the same visit comes again at check-out, visits from a long outage
arrive after newer ones from the desk, and a member or membership the hub sends
whole keeps the later of the two dates. Migration
`2026_09_26_210000_backfill_last_visit_from_offline_hub_check_ins` puts right
visits that landed before, for gyms with a hub registered.

Still to do. Each is a real piece of work, not a loose end:

| Piece | What it needs |
|---|---|
| Owner-facing page | Today the answer to "is it syncing" is `php artisan offline:status` on the box, or `http://127.0.0.1:8788/status` from the kiosk service. A gym needs it on a settings page: hub state, what is queued, what was refused. |
| **How a tablet is allowed to reach the hub** | Unsettled, and it blocks the whole feature on real tablets. The kiosk page is served over HTTPS from the cloud, and the Android wrapper never calls `setMixedContentMode`, so on targetSdk 34 the WebView's default `MIXED_CONTENT_NEVER_ALLOW` blocks a `fetch` from that page to an `http://` LAN address. `usesCleartextTraffic` does not help: it covers insecure origins, not insecure subresources of a secure page. So an `OFFLINE_HUB_LAN_URL` of `http://192.168.x.x` would be blocked on a tablet, the kiosk would mark the hub down and fall back to the cloud, and with the line actually down the kiosk is simply down. The KS-Auto installer serves the hub over plain HTTP on the LAN for now, so this is still open. Either the hub gets TLS on the LAN (a certificate the tablet trusts), or the tablets load the kiosk from the hub over plain HTTP, or the wrapper opts into mixed content — the last is an APK change and weakens every page. Decide this before telling a gym offline mode works. Browsers apply the same rule, so it is not only the app. The fingerprint reader is not in the way if tablets load the kiosk from the hub: the hub signs the reader ticket for its own LAN address with the `BIOMETRIC_API_KEY` KS-Auto gives it, and the reader checks tickets, not a fixed web address. |
| **Every kiosk flow on a real hub with the line pulled** | The gym's package and add-ons now reach the hub with each pull (see "What the gym pays for travels with the gym row"), and `tests/Feature/OfflineHubEntitlementsTest.php` covers the feature checks. Nobody has yet walked every kiosk screen on a real PC with the line pulled. Do that before calling offline mode done. |
| Stripe Terminal offline mode in the APK | The Android SDK integration, replacing the server-driven reader flow. Ends in a rebuild and publish of all five APKs per the rule in `CLAUDE.md`. |

Until the APK lands, a hub that has lost its line cannot take a card at all:
registration and POS are cash or pay-at-reception, and the charge is queued for
staff.
