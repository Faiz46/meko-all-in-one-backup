# Meko All-in-One Backup 1.1.0 RC2 | Large-site migration

**Use the SSH / WP-CLI path for large sites.** The dashboard, scheduled task and original CLI commands still use the standard archive format. Large .cc11.zip files require the new commands on both ends. Do not unpack or upload them through the dashboard. Install the same plugin on both sites and follow the staging isolation and snapshot instructions below before starting.

## Requirements and capacity

Use a 64-bit Linux host with SSH, WP-CLI, standard mysqli, PHP 8.1+, Sodium, and PHP ZIP linked to a ZIP64-capable libzip. Start with 512 MiB PHP memory. Catalog memory grows with file count, and database memory depends on the largest row. Use matching WordPress versions, URL layout and table prefixes. Set a dedicated persistent CLIENT_CLONE_DIR outside web roots on the same filesystem as wp-content. Use an independent private directory per site, mode 0700. Run as the PHP file owner.

For a 20 GB media site, budget at least 40 GB **free** on the source for encrypted blocks and the final archive, plus database scratch files and margin. Also budget at least 40 GB free on staging for the transferred archive and restored tree, plus room for database tables and margin. These estimates exclude existing sites, snapshots and other copies. Check hosting quotas, inodes, database space, maximum file sizes and process limits separately. The automated checks use filesystem free space and a 256 MiB reserve. They cannot predict quotas or database growth.

## Run a migration

1. Freeze source writes, caches, background jobs and automatic updates. Keep the site frozen across retries. The database snapshot occurs before file processing. Make a host snapshot of both installations. Keep the destination isolated from public traffic, SMTP, payments, webhooks and shared data stores.
2. From the source WordPress root, use a hidden Bash prompt and a unique random password from a password manager. Replace example paths and job labels.

```bash
read -rsp 'Backup password: ' password
printf '%s\n' "$password" | wp client-clone large-export --job=client-a
unset password
```

Add an optional flag such as `--exclude=uploads/cache,uploads/old-backups,uploads/debug.log` for exact paths relative to wp-content. Review these carefully. Top-level wp-content/cache is already outside the transfer. The job prints the final path. Transfer the completed archive to a private staging directory using a resumable tool and verify its SHA-256 against the source over a trusted channel.

```bash
rsync --partial --progress /private/source/export-client-a.cc11.zip staging:/private/incoming/
```

3. On the fresh staging installation only, confirm WP_ENVIRONMENT_TYPE is staging, then run from the destination WordPress root.

```bash
read -rsp 'Backup password: ' password
printf '%s\n' "$password" | wp client-clone large-restore /private/incoming/export-client-a.cc11.zip --job=client-a --isolated
unset password
```

4. Check the home and site URLs, sign in with the source account, save permalinks, purge caches and test pages, media, forms, store and integrations in isolation. Remove transfer copies and obsolete work files after verifying the snapshot and restore.

## Background execution and recovery

The source kit includes bin/large-job for Linux Bash with nohup. Run it from the WordPress directory using a private existing log folder owned by your user, mode 0700. For example, `/tools/bin/large-job /private/logs large-export --job=client-a`. Substitute the large-restore command and its arguments for imports. The wrapper requests the password once and prints a PID and log path. Follow with `tail -f /path/to/log`. The host must allow background processes. The CLI does not require an open browser. A provider can still stop jobs.

Progress shows logical file bytes, average rate, ETA and peak PHP allocator use. It excludes scanning, database work, archive assembly and final cutover. File transfer uses encrypted 8 MiB blocks. Re-run the same command with the same password, job name, flags and unchanged files after interruption. Prior blocks are checked again. New work starts after verified checkpoints. Database export and final ZIP assembly restart as whole phases. Do not change credentials, file contents or the database between attempts. Start a new job after any change.

**Never blindly retry during cutover.** The committing marker locks that restore job after a failed database or folder switch. Inspect the site, restore the host snapshot or use a fresh destination. No crash-proof transaction spans the filesystem and database. Intermediate folders can contain plaintext database rows or extracted site files. Keep private, and remove abandoned jobs only when no worker or recovery operation needs them.

The optional --sparse flag estimates storage using allocated source blocks for known sparse test fixtures on sparse-capable filesystems. Avoid it for client sites. Normal mode budgets logical file sizes. Empty blocks are encoded compactly. Ordinary media are stored without additional compression. The authenticated file manifest and blocks use Sodium secretbox with an Argon2id-derived key. The inner database ZIP uses AES and is checked against the authenticated manifest. Only restore trusted source backups.

## Standard dashboard workflow and shared staging requirements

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

1. On each site open Plugins → Add Plugin → Upload Plugin. Install meko-all-in-one-backup.zip and activate. Requires PHP 8.1+, PHP ZIP with AES support, MySQL or MariaDB with create, rename and drop privileges, and no persistent object cache.
2. On the source open Tools → Meko All-in-One Backup. Generate a unique random password of 24 or more characters, store it securely and click Create backup, then Download under Saved backups. Entry contents use AES-256. Filenames are visible. Protect the entire file.
3. On staging open Tools → Meko All-in-One Backup. Select that backup, enter its password, confirm the snapshot and click Replace staging site. Only import unmodified archives you created from trusted sites. Archives contain executable PHP and database schema. A password does not establish who created the archive.
4. Sign in with the source administrator account. Save Settings → Permalinks. Clear caches and regenerate page-builder CSS if applicable. Check pages, menus, media, login, forms, mobile layout, logs and staging URLs. Check that emails and payments cannot leave staging. Rotate or remove copied keys and anonymize personal data before sharing.
5. Delete unnecessary copies securely. Destroy the staging environment after review.

## Scope and recovery

Transfers prefixed database tables plus plugins, themes and uploads. Keeps destination core, wp-config.php, server rules and other directories. Excludes source must-use plugins, drop-ins and external storage. Check custom dependencies separately. Rewrites matching absolute home URLs, slash-escaped URLs and WordPress root paths in database values including serialized arrays. Inspect alternate domains, generated files and custom formats manually.

A staging-only must-use plugin discourages indexing, blocks ordinary WordPress mail and HTTP API calls and filters WooCommerce payment gateways. Direct network calls, custom payment flows, browser scripts and third-party job runners can bypass these controls. Keep host isolation in place. Never promote this copy directly to production.

Browser uploads use 1 MiB pieces. On interruption, reload and select the identical file to resume. Use HTTPS and allow at least 2 MiB per request. Archive creation and final restoration each run in one process with indeterminate progress and remain subject to PHP, proxy, memory and timeout limits. Avoid multisite, symlinks, shared table prefixes, views, triggers, foreign keys, generated columns and complex serialized objects. Database inserts are batched. Large stores may time out.

If interrupted, keep staging offline and restore both files and database from the host snapshot or recreate staging. Do not retry on a partially replaced site. A new import requires a fresh destination without the prior staging guard. Check temporary storage and database for leftover copies after a crash. Detected folder swap errors trigger automatic recovery. If the home URL or active stylesheet check fails after the swap, the plugin attempts to reverse the database and folder changes. This cannot cover process termination, fatal errors, post-launch plugin problems or failed recovery operations.

## Backup storage and scheduling

Set CLIENT_CLONE_DIR to an existing absolute, private directory outside every web root, dedicated to one site, writable by its PHP account with mode 0700. Use the same filesystem as wp-content. Without it, manual backups use a temporary location tied to the site's salts. Set these constants before WordPress loads in wp-config.php on the production source only.

```php
define('CLIENT_CLONE_DIR', '/private/example/client-a');
define('CLIENT_CLONE_KEY', getenv('CLIENT_CLONE_KEY'));
define('CLIENT_CLONE_DAILY', true);
```

Inject a long random key through the host's secret manager and keep a separate secure copy. The daily event starts about one hour after scheduling, subject to WP-Cron traffic. Verify the last result in Tools. Run a real cron worker if needed. Remove the daily flag to stop. There is no automatic deletion. Monitor disk use, download or delete backups, and remove abandoned upload-* files only while idle. Treat unfinished work-* directories as sensitive plaintext and potential recovery material.

## Large sites and automation

The dashboard works independently of the companion scripts. For long jobs use WP-CLI as the PHP file owner. From the source WordPress folder, run `wp client-clone export` with a password on standard input via a secret manager or a hidden shell prompt. It prints the saved path. On isolated staging run `wp client-clone restore /private/backup.zip --isolated` with the same password on standard input. Avoid putting passwords in history. Verify the backup's origin independently before restoring. Never allow strangers to supply archives. No support for untrusted PHP or SQL.

Limits include per-entry ZIP encryption overhead, a manifest held in memory, DB row size, and compatibility with server SQL modes. The plugin skips empty folders. A snapshot remains essential. Check source and destination plugin licenses and generated assets manually.
