# iNDECS data and attachments on gis3

`gis3` holds both iNDECS databases (production and staging, PostgreSQL + PostGIS) and, until the Synology NAS
arrives, both sets of attachments. It also keeps running SQL Server 2019 as the ArcGIS Enterprise data store.
The iNDECS application servers run the application only.

| Role | Host | Address |
|---|---|---|
| Application (production), Linux | `indecs.mbsp.gov.my` | 10.10.1.65 |
| Application (staging), Linux | `indecs-st.mbsp.gov.my` | 10.10.1.70 |
| Database, production and staging | `gis3.mbsp.gov.my` | 10.10.1.52 |
| Attachments, interim | `gis3.mbsp.gov.my` (SMB share) | 10.10.1.52 |
| Attachments and backups, final | Synology NAS, expected from IT by the end of 2026 | To be confirmed |

Why not Oracle or SQL Server: iNDECS uses about 266 PostGIS calls and builds its map tiles in the database
(`ST_AsMVT`, `ST_AsMVTGeom`, `ST_TileEnvelope`). Neither Oracle 19c nor SQL Server has an equivalent without a
rewrite or a separate tile server. Oracle stays a read-only integration source.

Status: agreed with the system owner on 8 December 2026. The gis3 side (scripts 0 to 6) was run on
8-9 December 2026; the app servers are not connected yet (sections 5, 6.2 and 6.3 are still to do).

## Setup scripts

Sections 1 to 4, 6.1 and 7 are automated by the scripts in [`scripts/gis3`](../../scripts/gis3). Copy that folder to
`C:\indecs-setup` on gis3, then run them in order in an elevated Windows PowerShell. Each script asks before
changing anything important, prompts for passwords itself (nothing is stored in the scripts), and is safe to
run again.

| Order | Script | Does |
|---|---|---|
| 0 | `0-Check-Gis3.ps1` | Read-only report: disks, RAM, services, ports, SQL Server memory cap, shares. Edit `gis3.config.psd1` from it |
| 1 | `1-Set-SqlServerMemory.ps1` | Caps SQL Server's memory (section 1) |
| 2 | `2-Install-PostgreSQL.ps1 -PostgresInstaller ... -PostgisInstaller ...` | Installs PostgreSQL unattended, then opens the PostGIS installer (section 2) |
| 3 | `3-Configure-PostgreSQL.ps1` | Settings, `pg_hba.conf`, firewall, Defender exclusions (section 3) |
| 4 | `4-New-IndecsDatabases.ps1` | Production and staging databases, roles and PostGIS (section 4) |
| 5 | `5-New-FileShares.ps1` | Attachment folders, accounts, shares and shadow copies (section 6.1) |
| 6 | `6-Install-Backup.ps1` | Nightly backup task as SYSTEM (section 7) |

Download the installers on gis3 first: the PostgreSQL 18 Windows x64 installer from EDB
(enterprisedb.com/downloads/postgres-postgresql-downloads), and the PostGIS bundle for PostgreSQL 18 from
download.osgeo.org/postgis/windows/pg18/.

Run the scripts from PowerShell, not cmd.exe: open Windows PowerShell as administrator, `cd C:\indecs-setup\gis3`,
then `Set-ExecutionPolicy -Scope Process Bypass` and `Get-ChildItem *.ps1 | Unblock-File`.

### Run log (gis3, 8-9 December 2026)

| Script | Result |
|---|---|
| 0 | Report taken. Findings are in "Server" below |
| 1 | SQL Server max memory set from unlimited (2147483647) to 20480 MB. First run failed to read the setting; fixed in the script (sqlcmd output is now collected before the exit code is checked) |
| 2 | PostgreSQL 18.7 installed as `postgresql-x64-18`. PostGIS was skipped because the `-PostgisInstaller` wildcard matched nothing; the bundle was then run by hand. The script now stops when that path is empty |
| 3 | Settings, `pg_hba.conf` block and firewall rule applied. Firewall profiles are off on gis3, so the rule has no effect until IT turns them on |
| 4 | `iNDECS` / `indecs` and `iNDECS_st` / `indecs_st` created with PostGIS |
| 5 | Shares `indecs-files` and `indecs-files-st` and their accounts created |
| 6 | Task `iNDECS backup` registered (01:00, SYSTEM); first run succeeded. `BackupCopyTo` is empty: backups stay on gis3 until IT provides a second-copy share |
| 7 | Development database (dump of 9 December 2026, 465 MB) loaded into `iNDECS`: 13 schemas, 322 tables, 3,427,548 rows (spatial_ref_sys excluded), 96 migrations, SRIDs 990001 and 990002, all tables owned by `indecs`. Row count checked against development. gis3 runs PostGIS 3.7.0; development is still on 3.6.2. Attachments copied to `D:\indecs-files\production`: 7,452 files (9.4 GB) from `storage/app` and `output/`, plus 17,813 linked MJKP files (11.4 GB) from `O:\Projects\mjkp\web` into `mjkp-legacy`; counts and sizes match the source |

### Loading development data (script 7)

Production was not live on 9 December 2026, so the development database and attachments were copied to gis3
instead of starting empty. To refresh it with a newer copy:

1. On the development PC: `pg_dump -Fc -Z 6 --no-owner --no-privileges -h 127.0.0.1 -p 5434 -U indecs -d iNDECS -f C:\indecs-export\iNDECS-dev-<date>.dump`,
   then copy it to `\\gis3.mbsp.gov.my\C$\indecs-setup`.
2. On gis3: `.\7-Restore-IndecsDump.ps1 -DumpFile C:\indecs-setup\iNDECS-dev-<date>.dump -Replace`.
   `-Replace` drops `iNDECS` and makes it again. Add `-Target staging` to load `iNDECS_st` instead.
3. Attachments: robocopy `storage\app\private`, `storage\app\public` and the five `output\` folders used by the
   file disks (`osc-minutes`, `osc-papers`, `jkppp-landskap`, `bantahan-hearings`, `agency-clearances`) to
   `\\gis3.mbsp.gov.my\D$\indecs-files\production\` with `/E /COPY:DAT`, so the share's permissions are inherited.
   The rest of the development `output\` folder is test and review output; do not copy it.

Stop using development as the source once production is live; from then on gis3 is the master copy.

The postgres superuser password was shown on screen during script 2: change it with `\password postgres` in psql,
then re-run `6-Install-Backup.ps1` so `pgpass.conf` gets the new one. Keep all passwords in the vault,
never in screenshots.

## Server

| | |
|---|---|
| Host | `gis3.mbsp.gov.my` (10.10.1.52), physical HPE ProLiant DL380 Gen10, domain `mbsp.gov.my` |
| OS | Windows Server 2019 Standard (1809) |
| CPU / RAM | Intel Xeon Silver 4214R (12 cores, 24 threads), 64 GB |
| Already on it | SQL Server 2019 (`MSSQLSERVER`, the ArcGIS Enterprise geodatabase), port 1433. No ArcGIS Data Store or ArcGIS Server on this machine |
| Adding | PostgreSQL 18.x + PostGIS 3.6.x on port 5432; SMB shares for attachments on port 445 |

Disks, from the check on 8 December 2026. C:, D: and E: are partitions of one HPE SSD array (7.1 TB), so there is
no separate physical disk to spread across. Everything for iNDECS goes on `D:`:

| Drive | Size | Free | Use |
|---|---|---|---|
| `C:` | 1.8 TB | 1.3 TB | Windows, programs, `C:\indecs-backup` scripts and logs |
| `D:` (Data) | 4.75 TB | 3.97 TB | `D:\pgdata` (database), `D:\pg-backup` (dumps), `D:\indecs-files` (attachments) |
| `E:` (Log) | 615 GB | 125 GB | Not used by iNDECS. Already 80% full; ask IT what fills it |

Because the dumps sit on the same disk array as the database, the second copy on another machine (section 7) is
the only protection against losing the array.

State on 8 December 2026:
- SQL Server had no memory cap and was using about 14.7 GB.
- **Windows Firewall was off on all three profiles.** Until IT turns it on, firewall rules have no effect, and
  `pg_hba.conf` plus the share accounts are the only access controls.
- SMB1 was already off.
- Microsoft Defender real-time protection was on, with no exclusions.

Use the same versions as development (currently PostgreSQL 18.6, PostGIS 3.6.2). Check with:

```sql
SELECT version();
SELECT postgis_full_version();
```

Windows Server 2019 extended support ends in January 2029. Plan the move to a newer OS before then.

## 1. Split memory with SQL Server

By default, SQL Server takes almost all free RAM. Cap it before installing PostgreSQL: in SSMS, open
**Server Properties → Memory → Maximum server memory (MB)**.

| | Now | When ArcGIS is retired |
|---|---|---|
| SQL Server max memory | 20480 MB | 8192 MB or less |
| PostgreSQL (`effective_cache_size`) | about 24 GB | about 40 GB |
| Windows, file sharing and other services | about 20 GB | about 16 GB |

## 2. Install PostgreSQL

1. Run the EDB PostgreSQL 18.x installer for Windows.
   - Install directory: `C:\Program Files\PostgreSQL\18`
   - Data directory: `D:\pgdata`
   - Port: `5432`
   - Locale: default
2. Open Stack Builder from the installer, then choose **Spatial Extensions → PostGIS 3.6 bundle**.
3. Set the `postgresql-x64-18` service to **Automatic** start.
4. Ask IT to exclude `D:\pgdata` and `D:\pg-backup` from real-time antivirus scanning. Do **not** exclude
   `D:\indecs-files`: those files come from the public and should be scanned.

## 3. Configure PostgreSQL

In `D:\pgdata\postgresql.conf`:

```
listen_addresses = '*'
port = 5432
max_connections = 150           # production and staging together
shared_buffers = 6GB
effective_cache_size = 20GB
work_mem = 32MB
maintenance_work_mem = 1GB
random_page_cost = 1.1          # only if D: is SSD; leave at 4 for spinning disks
timezone = 'UTC'
log_min_duration_statement = 2000
```

Raise `effective_cache_size` (and `shared_buffers` up to about 8GB) once SQL Server's memory cap is lowered.

In `D:\pgdata\pg_hba.conf`, each application server may reach only its own database:

```
# TYPE  DATABASE    USER        ADDRESS           METHOD
host    iNDECS      indecs      10.10.1.65/32     scram-sha-256
host    iNDECS_st   indecs_st   10.10.1.70/32     scram-sha-256
host    all         postgres    127.0.0.1/32      scram-sha-256
```

Restart the service after changing either file.

Open the firewall to the two application servers only:

```powershell
New-NetFirewallRule -DisplayName 'PostgreSQL iNDECS' -Direction Inbound -Protocol TCP -LocalPort 5432 -RemoteAddress 10.10.1.65,10.10.1.70 -Action Allow
```

## 4. Databases and users

Run as `postgres`:

```sql
-- Production
CREATE ROLE indecs LOGIN PASSWORD '<production password>';
CREATE DATABASE "iNDECS" OWNER indecs ENCODING 'UTF8';
\c "iNDECS"
CREATE EXTENSION IF NOT EXISTS postgis;

-- Staging
\c postgres
CREATE ROLE indecs_st LOGIN PASSWORD '<staging password, different>';
CREATE DATABASE "iNDECS_st" OWNER indecs_st ENCODING 'UTF8';
\c "iNDECS_st"
CREATE EXTENSION IF NOT EXISTS postgis;
```

Neither role is a superuser, so `postgis` is created here in advance. The migration that creates it skips it when
it already exists.

Keep staging and production apart:
- Staging never uses the production role, password or database.
- `pg_hba.conf` already stops 10.10.1.70 from reaching `iNDECS`.
- To refresh staging from production, restore a production dump into `iNDECS_st` with `--no-owner`. Then remove
  or mask personal data before testers use it.

## 5. Point iNDECS at gis3

In `.env` on each application server, then run `php artisan config:cache`:

| Key | Production (10.10.1.65) | Staging (10.10.1.70) |
|---|---|---|
| `DB_CONNECTION` | `pgsql` | `pgsql` |
| `DB_HOST` | `gis3.mbsp.gov.my` | `gis3.mbsp.gov.my` |
| `DB_PORT` | `5432` | `5432` |
| `DB_DATABASE` | `iNDECS` | `iNDECS_st` |
| `DB_USERNAME` | `indecs` | `indecs_st` |
| `DB_PASSWORD` | production password | staging password |
| `DB_TIMEZONE` | `UTC` | `UTC` |
| `MJKP_LEGACY_WEB_ROOT` | `/mnt/indecs-files/mjkp-legacy` | `/mnt/indecs-files/mjkp-legacy`, once the staging share has a copy |

Development uses port 5434; both servers use 5432.

Then run `php artisan migrate --force`, and load reference GIS layers with `php artisan gis:replicate --all`
([GIS layers runbook](gis-layers.md)). `ogr2ogr` runs on the application server, not on gis3.

## 6. Attachments on gis3 (interim)

Until the NAS arrives, each application server keeps its files on a gis3 share, mounted where Laravel already
expects them. No code or `.env` change is needed, and moving to the NAS later only changes the mount source.

These iNDECS folders move to the share:

| On the application server | Disk in `config/filesystems.php` | On the share |
|---|---|---|
| `storage/app/private` | `local`: uploaded PDFs and images | `private/` |
| `storage/app/public` | `public` | `public/` |
| `output/` | `osc_minutes`, `osc_papers`, `jkppp_landskap`, `bantahan_hearings`, `surat_agensi` | `output/` |
| `O:\Projects\mjkp\web` on development (`\\10.10.1.20\Data`) | `mjkp_legacy`: legacy MJKP plans, photos and documents (`mjkp://` paths), read only | `mjkp-legacy/` |

`mjkp_legacy` is not linked with a symlink: point `MJKP_LEGACY_WEB_ROOT` at it in `.env` (section 5). Only the files
that `core.application_documents` links to were copied (9 December 2026: 18,386 documents pointing at 17,813
distinct files in `plan`, `gambar` and `doc`, 11.4 GB, each checked by size against the source), not the whole MJKP folder. If more MJKP records are imported later, copy their files the same way.

### 6.1 Share on gis3

1. Create `D:\indecs-files\production` and `D:\indecs-files\staging`.
2. Create two local accounts on gis3, `svc_indecs_files` and `svc_indecs_files_st`, with strong passwords that
   never expire.
3. Grant each account **Modify** on its own folder only (NTFS). Remove inherited access for ordinary users.
4. Share them:

   ```powershell
   New-SmbShare -Name 'indecs-files'    -Path 'D:\indecs-files\production' -ChangeAccess 'GIS3\svc_indecs_files'
   New-SmbShare -Name 'indecs-files-st' -Path 'D:\indecs-files\staging'    -ChangeAccess 'GIS3\svc_indecs_files_st'
   Set-SmbServerConfiguration -EnableSMB1Protocol $false -Confirm:$false
   New-NetFirewallRule -DisplayName 'SMB iNDECS' -Direction Inbound -Protocol TCP -LocalPort 445 -RemoteAddress 10.10.1.65,10.10.1.70 -Action Allow
   ```

5. Turn on **Shadow Copies** for `D:` (up to 200 GB) (drive Properties → Shadow Copies), twice a day. This lets you recover a
   file that was deleted or overwritten by mistake. It is not a backup (see section 7).

### 6.2 Mount on the application server (Linux)

Shown for production. On staging, use the share `indecs-files-st` and the account `svc_indecs_files_st`. Replace
`<app>` with the iNDECS directory and `www-data` with the user that runs PHP-FPM and the queue workers.

1. Credentials file `/etc/indecs-files.cred`, mode `600`, owner `root`:

   ```
   username=svc_indecs_files
   password=<password>
   domain=GIS3
   ```

2. Mount point. Make the empty folder immutable, so that if the share is ever not mounted, writes fail instead
   of silently landing on the local disk:

   ```bash
   sudo apt install cifs-utils        # Ubuntu/Debian; on RHEL use: sudo dnf install cifs-utils
   sudo mkdir -p /mnt/indecs-files
   sudo chattr +i /mnt/indecs-files
   ```

3. Add to `/etc/fstab`:

   ```
   //gis3.mbsp.gov.my/indecs-files  /mnt/indecs-files  cifs  credentials=/etc/indecs-files.cred,uid=www-data,gid=www-data,file_mode=0660,dir_mode=0770,vers=3.0,_netdev  0  0
   ```

   Then run `sudo mount -a` and check it with `findmnt /mnt/indecs-files`.

### 6.3 Link the folders

**A server with no iNDECS installed yet** (staging, as of 8 December 2026): mount the share (6.2) first. Then,
right after the first checkout and before the first `php artisan` command, run:

```bash
cd <app>
mkdir -p /mnt/indecs-files/private /mnt/indecs-files/public /mnt/indecs-files/output
rm -rf storage/app/private storage/app/public output   # only the empty folders from the checkout
ln -s /mnt/indecs-files/private storage/app/private
ln -s /mnt/indecs-files/public  storage/app/public
ln -s /mnt/indecs-files/output  output
```

Upload a test file through iNDECS and check that it appears under `D:\indecs-files\staging\private` on gis3.

If a deploy tool creates a fresh release folder each time (for example Deployer or Envoyer), make these links part
of its shared folders. That way, every release points at the share.

**A server already running iNDECS with files on its disk:** move them across in a quiet period:

```bash
cd <app>
php artisan down
sudo supervisorctl stop all

mkdir -p /mnt/indecs-files/private /mnt/indecs-files/public /mnt/indecs-files/output
rsync -a storage/app/private/ /mnt/indecs-files/private/
rsync -a storage/app/public/  /mnt/indecs-files/public/
rsync -a output/              /mnt/indecs-files/output/

# compare file counts before switching
find storage/app/private -type f | wc -l; find /mnt/indecs-files/private -type f | wc -l

mv storage/app/private storage/app/private.pre-gis3
mv storage/app/public  storage/app/public.pre-gis3
mv output              output.pre-gis3
ln -s /mnt/indecs-files/private storage/app/private
ln -s /mnt/indecs-files/public  storage/app/public
ln -s /mnt/indecs-files/output  output

sudo supervisorctl start all
php artisan up
```

Open a few existing attachments and upload a test file. Delete the `.pre-gis3` folders after 30 days.

### 6.4 Space

Before moving, check the current size on each application server by running
`du -sh storage/app/private storage/app/public output` from the iNDECS folder (not the home folder), and the free
space on gis3's `D:`. Staging starts empty. For scale, the development copy's `storage/app/private` was 1.6 GB on
8 December 2026. Uploads are up to 20 MB
each. Alert when `D:` passes 80%. If space runs short before the NAS arrives, staging files are the first to
trim.

## 7. Backups

### Interim, until the NAS arrives

Everything is on gis3, so a second copy on another machine is required. Without it, one disk failure or a
ransomware attack loses both the data and the attachments. Ask IT for a share on another server, written here as
`\\<second-copy-host>\indecs-backup`.

1. Create `C:\indecs-backup\backup.ps1`:

   ```powershell
   $pgBin  = 'C:\Program Files\PostgreSQL\18\bin'
   $local  = 'D:\pg-backup'
   $copyTo = '\\<second-copy-host>\indecs-backup'   # the NAS once it arrives
   $stamp  = Get-Date -Format 'yyyyMMdd-HHmm'
   $keep   = @{ 'iNDECS' = 14; 'iNDECS_st' = 7 }     # days

   foreach ($db in $keep.Keys) {
     $dir  = Join-Path $local $db
     New-Item -ItemType Directory -Force $dir | Out-Null
     $file = Join-Path $dir "$db-$stamp.dump"

     & "$pgBin\pg_dump.exe" -h 127.0.0.1 -U postgres -d $db -Fc -f $file
     if ($LASTEXITCODE -ne 0) { throw "pg_dump $db failed with exit code $LASTEXITCODE" }

     $remote = Join-Path $copyTo "db\$db"
     New-Item -ItemType Directory -Force $remote | Out-Null
     Copy-Item $file $remote -ErrorAction Stop

     foreach ($d in $dir, $remote) {
       Get-ChildItem $d -Filter "$db-*.dump" |
         Where-Object LastWriteTime -lt (Get-Date).AddDays(-$keep[$db]) |
         Remove-Item
     }
   }

   # Attachments: copy new and changed files. Deletions are not copied, so a mistake on gis3 can be recovered.
   robocopy 'D:\indecs-files\production' (Join-Path $copyTo 'files\production') /E /XO /R:2 /W:10 /NP /LOG:C:\indecs-backup\robocopy.log
   if ($LASTEXITCODE -ge 8) { throw "robocopy failed with exit code $LASTEXITCODE" }
   ```

   Staging attachments are not copied. They can be recreated.
2. Store the `postgres` password in `C:\indecs-backup\pgpass.conf` (`127.0.0.1:5432:*:postgres:<password>`),
   readable by Administrators and SYSTEM only, and point `PGPASSFILE` at it.
3. In Task Scheduler, run the script daily at 01:00 as SYSTEM. SYSTEM reaches the second-copy share as the
   computer account `GIS3$`, so that account needs write access there. Check the last run result every morning
   until monitoring exists.

`6-Install-Backup.ps1` does steps 1 to 3 with `Backup-Indecs.ps1`, which reads its settings from
`gis3.config.psd1`, so the script above is for reference.

### When the NAS arrives

1. Copy `D:\indecs-files` to the NAS with `robocopy /E`, then run a final copy during a short maintenance window
   (`php artisan down`, queue workers stopped).
2. On each application server, change the `fstab` source to the NAS share (NFS or SMB), then run `mount -a`.
   The symlinks from 6.3 stay as they are.
3. Set `$copyTo` to the NAS backup share, and raise production retention to 30 days.
4. Set a Synology alert for the backup share not receiving a new file for 36 hours, and turn on the NAS's own
   snapshots and off-site copy.
5. Keep `D:\indecs-files` read-only for 30 days, then free the space.
6. Record the NAS host in the table at the top of this runbook.

Later, add WAL archiving (`archive_mode = on`, `archive_command` copying to the NAS) so the database can be
restored to an exact point in time.

### Test restore

Before go-live, and every quarter after that:

```
createdb -U postgres iNDECS_restore_test
pg_restore -U postgres -d iNDECS_restore_test --no-owner D:\pg-backup\iNDECS\iNDECS-<stamp>.dump
```

Compare row counts of a few large tables with production, then drop the scratch database. Also open a few
attachments from the second copy.

## 8. Operations

- **Windows Update reboots.** Agree a reboot window with IT. When gis3 reboots, both the database and the
  attachments go offline, so treat it as a maintenance window for both iNDECS servers. The PostgreSQL service
  starts automatically. Afterwards, check `findmnt /mnt/indecs-files` on each application server and open an
  attachment.
- **Disks.** Alert when `D:` passes 80%. `E:` (Log) was already 80% full on 8 December 2026; ask IT what fills it.
- **Slow queries.** Statements over two seconds are logged under `D:\pgdata\log`.
- **Read-only GIS access.** If GIS officers need QGIS access, create a separate role with `SELECT` only on the
  reference schemas, and add their addresses to `pg_hba.conf` and the firewall rule.

## 9. Retiring ArcGIS

As MBSP moves to open-source mapping:

1. Confirm that every layer iNDECS reads has an active PostGIS snapshot (`core.gis_layer_snapshots`).
2. Lower SQL Server's maximum memory, then raise `shared_buffers` and `effective_cache_size`.
3. When the ArcGIS data store is no longer needed, IT retires SQL Server, and gis3 becomes a dedicated iNDECS
   database server.
