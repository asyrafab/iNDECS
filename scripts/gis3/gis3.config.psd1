# Settings for the gis3 setup scripts. Edit this file after running 0-Check-Gis3.ps1.
# Runbook: docs/runbooks/gis3-postgres-server.md
@{
    # Drives, from the 0-Check-Gis3.ps1 report of 2026-12-08: C:, D: (Data) and E: (Log) are all on one
    # HPE SSD array, so there is no separate disk to use. D: has 3.9 TB free. E: is 80% full; leave it alone.
    PgDataDir        = 'D:\pgdata'
    BackupDir        = 'D:\pg-backup'
    FilesDir         = 'D:\indecs-files'
    ShadowMaxSize    = '200GB'      # shadow-copy storage on the FilesDir drive

    # PostgreSQL
    PgVersion        = '18'
    PgPrefix         = 'C:\Program Files\PostgreSQL\18'
    PgServiceName    = 'postgresql-x64-18'
    PgPort           = 5432

    # Memory (MB). SQL Server is capped so PostgreSQL gets its share of the 64 GB.
    SqlInstance      = '.'          # '.' = default instance; use '.\NAME' for a named instance
    SqlMaxMemoryMB   = 20480
    PgSharedBuffers  = '6GB'
    PgCacheSize      = '20GB'
    PgRandomPageCost = 1.1          # 1.1 if the PgDataDir disk is SSD; 4 if it is a spinning disk

    # Application servers
    ProdAppIp        = '10.10.1.65'
    StagingAppIp     = '10.10.1.70'

    # Databases and roles
    ProdDb           = 'iNDECS'
    ProdRole         = 'indecs'
    StagingDb        = 'iNDECS_st'
    StagingRole      = 'indecs_st'

    # File-share accounts (local accounts on gis3)
    ProdShareName    = 'indecs-files'
    ProdShareUser    = 'svc_indecs_files'
    StagingShareName = 'indecs-files-st'
    StagingShareUser = 'svc_indecs_files_st'

    # Second backup copy on another machine. Leave empty until IT provides one:
    # backups then stay on gis3 only, and every run logs a warning.
    BackupCopyTo     = ''           # e.g. '\\server\indecs-backup'
    ProdKeepDays     = 14
    StagingKeepDays  = 7
}
