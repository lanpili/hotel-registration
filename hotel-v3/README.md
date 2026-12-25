# Hotel Registration V3

Current version: **3.1.8**. V3 is an independent, fresh installation. It does not import an existing application's database or records.

## Local use

The V3 application, database, and uploaded documents are stored under hotel-v3/private. First startup creates only the V3 schema and no hotel. Set the first administrator, then add the first hotel in Hotel management.

## Deployment

PHP **8.1.34 or later** is required, with SQLite3, Fileinfo, Mbstring, and ZIP extensions. PHP cURL is additionally required for online update checks; manual ZIP updates do not require cURL. Use HTTPS and allow PHP to write to private.

The deployment ZIP has a top-level hotel-v3/ directory. Put that directory at the desired URL location. For example, if the public URL should be /arashi/admin.php, the PHP files must end up directly in the server's /arashi/ directory, not /arashi/hotel-v3/.

## V3 database upgrades

The application version and V3 database schema version are separate. The current schema is version **2**. Release 3.1.0 added opt-in external integration tables through a forward-only, transactional migration. It does not backfill or transmit historical registration events.

For a future V3 schema change, increase APP_SCHEMA_VERSION and add every sequential, forward-only step to schema_migrations.php. Each step runs in a transaction. Before applying a step, V3 saves a private SQLite snapshot. Restoring an older V3-format backup applies the same registered V3 migration steps to a temporary copy before restore. Do not use this mechanism to import another application's data.

Sign in and open **External system integration → Webhook setup guide** for setup and troubleshooting. The source repository contains the API reference in INTEGRATION.md. Integration remains disabled until configured by an administrator.

## Backups and Sakura CRON

Full backup ZIPs include the database, hotel settings, administrator hashes, and uploaded passport files. They are **not encrypted**. Keep downloads in a private, protected location and do not place them in a public web directory. Perform restore drills only in a separate test copy, never over the live site.

The backup schedule in the admin page runs when an administrator visits the site. To ensure backups run when nobody visits, configure Sakura CRON to call maintenance.php. Example for this installation:

    /usr/local/bin/php /home/ACCOUNT/www/arashi/maintenance.php 1> /dev/null 2>&1

Verify the physical path in Sakura's file manager and adjust it if needed. A daily run at **03:00 Japan time** works for daily, weekly, or monthly backup settings; V3 creates an archive only when the selected period is due. In Sakura's schedule fields use minute 0, hour 3, day *, month *, and all weekdays. Do not set both hour and minute to *, which runs too frequently. maintenance.php only runs from the command line.

Automatic backups are retained by count, not by total disk usage. Monitor server capacity when many hotels or documents are stored.

## Guest privacy and search

Unfinished registration data, including selected passport files, is stored in the same browser's IndexedDB for up to 24 hours so refresh can restore the form. Do not use this feature on shared computers; clear the saved draft before leaving. Successful submission clears the draft.

Record search uses substring matching for names, passport numbers, contacts, and references. It is suitable for ordinary small-to-medium SQLite installations; very large datasets may need a full-text search index.

The public form includes a low-friction honeypot against simple automated spam. It does not impose a strict per-IP quota because many guests may share a hotel network; persistent abuse may require hosting-level rate limiting.

## V3 updates

Use only an authorized distribution channel. A private repository does not permit anonymous downloads. The admin page also accepts a trusted backend update ZIP.
See INTEGRATION.md in the source repository for the first upgrade and release instructions.
