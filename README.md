[![Meko All-in-One Backup for WordPress single sites](docs/meko.svg)](https://faiz46.github.io/meko-all-in-one-backup/)

[Download Meko 1.1.0 RC2](dist/meko-all-in-one-backup-1.1.0-rc2.zip?raw=true) · [Visit the Meko website](https://faiz46.github.io/meko-all-in-one-backup/)

# Take a client’s WordPress site to staging

Meko creates an encrypted backup of a WordPress installation and restores it on a separate staging site. Test a theme change, rehearse a WooCommerce update or troubleshoot a page builder with a copy of the client’s own content.

**1.1.0 RC2** · Release candidate · PHP 8.1+ · GPL-2.0-or-later

[Quick start](#quick-start) · [Requirements](#requirements) · [Large sites](client-clone/README.md#run-a-migration) · [Test results](TEST-1.1.md) · [FAQ](#faq)

> [!WARNING]
> Restoring replaces staging accounts, files and database tables. Start with a disposable site, take independent host snapshots and block outbound traffic before importing. Keep client archives and passwords out of GitHub.

## Who is it for?

**Agencies and freelancers** can move a client site to a private test domain before editing it. **WordPress administrators** can schedule encrypted backups and manage saved copies. **Developers with SSH access** can resume large file transfers and check progress from a terminal.

Meko supports a single WordPress installation. Choose another workflow for multisite, a production restore or a full server recovery.

## Choose a workflow

| | WordPress dashboard | Large-site CLI |
|---|---|---|
| Best for | Smaller sites on hosts with enough request time | Large media libraries and long transfers |
| Start here | Tools → Meko All-in-One Backup | SSH and WP-CLI |
| Recovery | Resume a browser upload by selecting the same file | Restart a file phase with the same job name |
| Archive | Standard encrypted ZIP | Encrypted `.cc11.zip` with 8 MiB blocks |
| Instructions | [Dashboard guide](client-clone/README.md#transfer) | [CLI commands](client-clone/README.md#run-a-migration) |

Use the same workflow on both ends. Dashboard exports and final restores each run in one server process. CLI database work and ZIP assembly restart as whole phases.

## Quick start

1. **Get the plugin.** In GitHub Actions, open a successful **Test and package** run. Download the `meko-all-in-one-backup` artifact and unzip it once. Keep the inner `meko-all-in-one-backup.zip` intact. You can also [build it locally](#build-from-source).
2. **Prepare staging.** Create a separate WordPress install with its own database and files. Password-protect it, stop scheduled jobs and block outbound mail, webhooks and payments at the host. [Follow the full isolation checklist](client-clone/README.md#prepare).
3. **Install on both sites.** Go to **Plugins → Add Plugin → Upload Plugin**, select the inner ZIP and activate it.
4. **Export on the source.** Pause changes. Open **Tools → Meko All-in-One Backup**, enter a unique password of at least 16 characters and choose **Create backup**. Save the password separately and download the archive.
5. **Restore on staging.** Select the trusted archive, enter its password and confirm isolation. Choose **Upload and restore**. Sign back in with the source administrator account and save **Settings → Permalinks**.
6. **Verify the copy.** Check the staging URL, media, menus, forms and page layouts. Test checkout only with sandbox credentials. Remove or anonymize customer data before sharing access.

## Requirements

| Component | What to check |
|---|---|
| WordPress | Same core version and table prefix on both sites. Standard content paths, matching Home and Site URLs within each install, different URLs between sites. Disable persistent object caching. |
| Access | Single-site administrator with plugin installation and unfiltered HTML permissions. Use HTTPS for the dashboard. |
| Server | PHP 8.1+, mysqli, PHP ZIP with AES-256, MySQL or MariaDB with create, rename and drop privileges. |
| Staging | Set `WP_ENVIRONMENT_TYPE` to `staging` and `DISABLE_WP_CRON` to `true` before WordPress loads. |
| Storage | Dedicated writable folder outside all web roots, mode `0700`, on the same filesystem as WordPress content. Check quotas and database space. |
| Large-site extras | 64-bit Linux and PHP, SSH, WP-CLI, Sodium and ZIP64-capable libzip. Start with 512 MiB PHP memory. |

### What moves?

Meko copies prefixed database tables, plugins, themes and uploads. It updates matching source URLs and paths, including supported serialized arrays. Staging keeps its WordPress core, configuration and server rules.

Source must-use plugins, drop-ins, external media storage and custom server configuration need separate handling. Review [unsupported database features and recovery limits](client-clone/README.md#scope-and-recovery) before choosing a client site.

## FAQ

### Can I migrate a 20 GB site?

Use the CLI workflow and rehearse on a disposable copy. Budget **at least 40 GB free on each host** for 20 GB of ordinary media, plus database space, snapshots and margin. The [20 GiB sparse-file test](TEST-1.1.md) passed interruption and checksum checks. Its archive occupied only about 338 MiB. A full 20 GB of photos or video remains unverified.

### Can I import a .wpress backup?

No. Meko reads its own archive formats. The WordPress plugin ZIP installs the tool. A backup ZIP carries site data.

### Why do I see client-clone in the commands?

Meko retains the original directory and command names for compatibility. Keep the `client-clone` folder name when packaging or upgrading.

### Can I automate backups?

Yes. [Configure daily backups](client-clone/README.md#backup-storage-and-scheduling) for the standard format. For large sites, use the [background launcher](client-clone/README.md#background-execution-and-recovery). Monitor storage and test restoration regularly.

## Build from source

From the repository root, run the following commands. Upload the resulting plugin ZIP to WordPress. GitHub’s **Download ZIP** contains the whole repository.

```sh
zip -qr meko-all-in-one-backup.zip client-clone
unzip -t meko-all-in-one-backup.zip
```

[Operations manual](client-clone/README.md) · [SSH and cloud helpers](docs/maintainers.md) · [Verification record](TEST-1.1.md)
