# Database backup for the Docker setup (Windows PowerShell). Run from the project folder:
#     powershell -ExecutionPolicy Bypass -File tools\backup.ps1
# The dump is written INSIDE the db container to /backups, which docker-compose.yml mounts from a host folder OUTSIDE the
# project (default ..\segbin_backups, or BACKUP_DIR). It is never in the web root and is never committed.
# XAMPP users: run  mysqldump -u root --single-transaction --routines --triggers --databases segbin_db > <folder outside htdocs>\segbin-<date>.sql
$ErrorActionPreference = 'Stop'
$ts = Get-Date -Format 'yyyyMMdd-HHmmss'
$file = "segbin-$ts.sql"
# (no double quotes inside the sh -c scripts: Windows PowerShell 5.1 strips them from native-command arguments)
docker compose exec -T -e "OUT=$file" db sh -c 'mkdir -p /backups && MYSQL_PWD=$MARIADB_ROOT_PASSWORD mariadb-dump -uroot --single-transaction --routines --triggers --databases segbin_db > /backups/$OUT && ls -l /backups/$OUT'
if ($LASTEXITCODE -ne 0) { throw 'Backup failed. Is the stack running (docker compose up -d)?' }
# readability check: the dump must contain the users table, the triggers and the end-of-dump marker
$chk = docker compose exec -T -e "OUT=$file" db sh -c 'grep -c CREATE.TABLE..users. /backups/$OUT; grep -c CREATE.*TRIGGER /backups/$OUT; grep -c Dump.completed /backups/$OUT'
if ($chk[0] -ne '1' -or [int]$chk[1] -lt 1 -or $chk[2] -ne '1') { throw "Backup file $file looks incomplete (users table / triggers / end marker: $($chk -join ' / ')). Do not rely on it." }
Write-Host "Check: users table found, $($chk[1]) trigger(s), dump complete."
Write-Host "Backup written to the backups folder as $file. Keep a copy somewhere safe."
