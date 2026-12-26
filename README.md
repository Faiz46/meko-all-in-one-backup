# Meko All-in-One Backup 1.1.0-rc2

See [large-site test results](TEST-1.1.md). Use the new WP-CLI commands and bin/large-job for large sites. The original helpers below use the standard archive format.

[Install and operate the plugin](client-clone/README.md). Private staging utility. Keep client files, credentials and backup archives out of Git.

## Companion commands

* Run `bin/push-staging my-staging-host /srv/www/staging --isolated` from the source WordPress root, using the absolute path to the script. Confirm the host and path first. Requires Bash, WP-CLI on both hosts, Linux sha256sum, and key-based SSH with a verified known host. The script checks staging mode, prompts for a new archive password, exports, streams through SSH, compares digests and invokes the CLI restore. The encrypted source archive remains. Check for leftover remote temporary files after interruption.
* Run `bin/cloud-copy /private/example/client-a encrypted_remote:client-a` using an existing private rclone remote. Use a dedicated bucket with restrictive access, retention rules and preferably rclone crypt. Schedule via host cron after daily backups. The script copies completed archives without deleting remote data. Test recovery before relying on it.

## Development

Package from the project root with `zip -qr meko-all-in-one-backup.zip client-clone`. Use a private GitHub repo. Pushes and pull requests run syntax checks and disposable WordPress integration tests. Version tags beginning with v also create draft releases after successful tests. Download the inner plugin ZIP from workflow artifacts. No automatic plugin updater is included.

## Previous 1.0 verification and release gates

Local PHP 8.4, MariaDB 11.8 and WordPress 7.2 tests covered a 16 MB admin transfer, session restart after one chunk, duplicate rejection, production lockout, wrong password, homepage, backup deletion, forced stylesheet rollback, WP-Cron and rclone local copy. A separate roughly 58 MiB CLI transfer loaded WooCommerce 11.4.1 and Elementor 4.4.4 and preserved a simple product price and an escaped URL in Elementor metadata. These are smoke tests. Full checkout, visual builder rendering, external integrations, real SSH and cloud providers, hosted CI, multi-gigabyte sites, load and recovery under hard process kills remain unverified. Run these and an independent security review before tagging stable.
