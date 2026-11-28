# Platform Stripe webhooks on a cluster

Platform webhooks are the ones about a gym paying us: its plan subscription, the
plan's invoices, and SMS credit top-ups. Stripe sends them to the admin node
only. Member payments on a gym's own connected account are not covered here.

## Who writes what

A gym hosted on the admin node is handled there, as before.

For a gym hosted on a client node, the admin node sends the event id to that
node (`POST /api/internal/billing/stripe-events/forwarded`). The client node
reads the event back from Stripe with its own key and writes it to its own copy
of the gym. Then it sends the gym's plan status back to the admin node.

The admin node still writes two things to its own copy of such a gym:

- A failed invoice payment goes into `stripe_payment_failures`. The admin
  failure list, its 30-day count and the "retry failed invoices" action read
  that table. The admin does not set the gym past due and does not email its
  staff. The client node does both.
- A billing skip on the gym ends when Stripe bills it (`invoice.paid` or
  `customer.subscription.created`), as it does on the client node.

## Deploy order

Deploy the client nodes first, then the admin node. The client nodes need the
new forwarded route. If the admin node goes first, each forward gets a 404 and
waits in the retry queue until the client node has the route.

## When a forward fails

A forward that fails goes into the cluster sync queue with the event type
`stripe_platform_event`. `cluster:process-sync-jobs` runs every minute and
tries it again, with the gap between tries growing to 30 minutes. After 25
tries, about 10 hours, the job is marked failed.

To try a failed one again: Admin, then Infrastructure, then Sync Queue. Find the
`stripe_platform_event` row and press Retry. A retry is safe. The client node
reads the event from Stripe again, and writing the same event twice changes
nothing. Stripe keeps events for 30 days, so retry within that time.

The forward runs while Stripe waits for the admin node's reply. The call uses
the client node's own timeout and retry settings (on the server node record).
If the node is slow, Stripe may time out and send the event again. That is also
safe.

## £0.99 trials that renewed for months

Before this change a trial could renew at £0.99 every month. The webhook now
sets each trial to end after its first month.

A trial that started before the change and has already renewed is left running.
Each event about it logs a warning that starts "A £0.99 trial has renewed past
its first month". To end these trials:

1. On each node, run `php artisan billing:repair-platform-trials --dry-run`.
   It lists each gym and the date its plan would end.
2. Tell those owners.
3. Run the command again without `--dry-run`.

Each node records when it got this change, in the setting
`billing.platform_trial_stop_started_at`. A migration writes it on deploy. A
trial that started after that time is always set to end after its first month,
even if it has renewed because an earlier stop was missed.
