# Client Clone 0.1 • Private staging beta

Use only with permission on small single-site WordPress installations. Test with dummy data first. This is a staging transfer tool, not a disaster recovery backup. It cannot read .wpress files.

## Prepare

1. Take independent hosting snapshots of both sites. Plan a quiet export window. Pause changes and jobs that write files or database rows.
2. Create a fresh, disposable WordPress installation with its own database, separate files and salts, matching WordPress version and table prefix, and compatible PHP and database versions. Use standard paths and matching WordPress Address and Site Address on each install. Use HTTPS. Keep the server temporary folder outside the web root on the same filesystem as wp-content. Allow space for multiple copies of files and tables.
3. Password-protect staging at the host. Block external services and SMTP at the server, stop scheduled jobs, and restrict access to your team. Client data, users, passwords in hashed form and integration secrets are copied. Never share a database, cache, uploads or storage bucket with production.
4. On staging only, insert the following in wp-config.php before WordPress loads. Change existing definitions if present.

```php
define('WP_ENVIRONMENT_TYPE', 'staging');
define('DISABLE_WP_CRON', true);
```

## Transfer

1. On each site open Plugins → Add Plugin → Upload Plugin. Install client-clone.zip and activate. Requires PHP 8.1+, PHP ZIP with AES support, MySQL or MariaDB with create, rename and drop privileges, and no persistent object cache.
2. On the source open Tools → Client Clone. Generate a unique random password of 24 or more characters, store it securely and download the backup. Entry contents use AES-256. Filenames are visible. Protect the entire file.
3. On staging open Tools → Client Clone. Select that backup, enter its password, confirm the snapshot and click Replace staging site. Only import unmodified archives you created from trusted sites. Archives contain executable PHP and database schema. A password does not establish who created the archive.
4. Sign in with the source administrator account. Save Settings → Permalinks. Clear caches and regenerate page-builder CSS if applicable. Check pages, menus, media, login, forms, mobile layout, logs and staging URLs. Check that emails and payments cannot leave staging. Rotate or remove copied keys and anonymize personal data before sharing.
5. Delete unnecessary copies securely. Destroy the staging environment after review.

## Scope and recovery

Transfers prefixed database tables plus plugins, themes and uploads. Keeps destination core, wp-config.php, server rules and other directories. Excludes source must-use plugins, drop-ins and external storage. Check custom dependencies separately. Rewrites matching absolute home URLs, slash-escaped URLs and WordPress root paths in database values including serialized arrays. Inspect alternate domains, generated files and custom formats manually.

A staging-only must-use plugin discourages indexing, blocks ordinary WordPress mail and HTTP API calls and filters WooCommerce payment gateways. Direct network calls, custom payment flows, browser scripts and third-party job runners can bypass these controls. Keep host isolation in place. Never promote this copy directly to production.

Single-request processing is subject to PHP, proxy, memory, upload and timeout limits. No resumable transfer. Avoid multisite, symlinks, shared table prefixes, views, triggers, foreign keys, generated columns and complex serialized objects. Database rows are copied individually. Large stores may time out.

If interrupted, keep staging offline and restore both files and database from the host snapshot or recreate staging. Do not retry on a partially replaced site. A new import requires a fresh destination without the prior staging guard. Check temporary storage and database for leftover copies after a crash. No automatic recovery guarantee.
