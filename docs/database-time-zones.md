# Database Time Zones

The app puts each database session on the gym's time zone, so that dates and times in reports, visit history and billing are the gym's own.

## Zone names and offsets

- Where the MySQL server has its time zone tables, the session gets the zone's name (for example `Europe/London`). A visit stored at 18:00 in July then reads back as 18:00 all year.
- Where the tables are missing, the session gets today's offset (`+00:00` in a UK winter). A visit stored at 18:00 in July then reads back as 17:00 in winter. Reports for summer months run in winter are an hour out, and a payment made just after midnight can count on the previous day.
- For a few hours either side of the autumn clock change, the app uses the offset even when the tables are there. Between 01:00 and 02:00 the clock shows the same times twice, and MySQL cannot tell which one a zone name means.

The app asks the server once per zone in each PHP process and remembers the answer. After loading the tables, restart PHP-FPM and run `php artisan queue:restart`, or long-running workers keep using offsets.

## Check each database server

Run on the admin node and every client node:

```sql
SELECT COUNT(*) FROM mysql.time_zone_name;
```

`0` means the tables are missing. The app's own database user may not be allowed to read the `mysql` schema. This works for any user and returns `NULL` when the tables are missing:

```sql
SELECT CONVERT_TZ('2026-07-01 12:00:00', '+00:00', 'Europe/London');
```

`deploy.sh` does not run this check yet. Until it does, run it by hand on every node before deploying a change to how sessions get their zone, and on each new node.

## Load the tables (Ubuntu)

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | sudo mysql -u root mysql
```

Then restart PHP-FPM and the queue workers.

## Before switching a server over

- CI runs on the `mysql:8.4` image, which loads the zone tables when it starts, so CI already runs the zone-name path. Check that the full suite passes there before deploying a change to how sessions get their zone.
- Check the tables know every zone gyms use. Older tables can lack newer names such as `Europe/Kyiv`. A name the server does not know falls back to the offset for that zone only.

## Gym PCs (offline hub)

The hub's MariaDB on Windows usually has no zone tables. That is fine: the hub keeps using today's offset. When the hub sends a row to the cloud, it reads each time in the session's own zone and sends it as UTC, so the cloud gets the right moment either way.
