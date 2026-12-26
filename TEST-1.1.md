# Meko All-in-One Backup 1.1 RC1 test record

Local WordPress single-site installations, PHP 8.4 CLI, libzip 1.11.3 and MariaDB. The shared local volume had 5.9 GiB free initially. No network upload or third-party hosting benchmark was performed.

| Check | Observation |
|---|---|
| Source fixture | 21,474,836,480 logical bytes, about 240 MiB allocated. Random data at 20 offsets and the end, with sparse holes. |
| All included files | 21,493,136,633 logical bytes |
| Completed archive | 354,622,090 bytes |
| Interrupted export | Terminated after 2,474,639,360 bytes, resumed from same job |
| Interrupted restore | Timed out after 2,785,017,856 bytes, resumed from same job |
| Peak reported PHP memory during file phases | 96.1 MiB export and 82.1 MiB restore. This excludes native allocations. |
| Restored test file | 21,474,836,480 bytes, about 320 MiB allocated |
| SHA-256 on both copies | 04139ffd71480397ac66cf299ac508085d375595a3b68c5509e99754e14a6135 |
| Destination | Staging URL preserved, correct source title returned by HTTP, excluded uploads/omit/test absent |
| Disk preflight | Default dense mode refused the 20 GiB export on the small volume as expected |
| ZIP64 | Separate libzip test created and read 65,537 entries and checked the ZIP64 end record |
| Database | After the large test, replaced paginated reads with unbuffered mysqli. Separate 18,300,153-byte file set exported and restored with this change. Incorrect password rejected. |

Reproduce on disposable fixtures only. Run tests/sparse.py with a new path under uploads on a sparse-capable volume. Create uploads/omit/test, follow the large CLI guide using --sparse at both ends and --exclude=uploads/omit on export, interrupt a file phase and rerun. Compare sha256sum on both files. Run php tests/zip64.php separately.

Release gates remain a dense 20 GB migration, an actual archive over 4 GiB, 100 GB scale, very large database and file counts, real hosting limits, and independent review. The sparse test does not predict real media throughput or storage cost.
