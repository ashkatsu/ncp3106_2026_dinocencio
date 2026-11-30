# Database backup for the Docker setup (Windows PowerShell). Run from the project folder:
#     powershell -ExecutionPolicy Bypass -File tools\backup.ps1
# The dump is written INSIDE the db container to /backups, which docker-compose.yml mounts from a host folder OUTSIDE the
# project (default ..\segbin_backups, or BACKUP_DIR). It is never in the web root and is never committed.
# XAMPP users: run  mysqldump -u root --single-transaction --routines --triggers --databases segbin_db > <folder outside htdocs>\segbin-<date>.sql
$ErrorActionPreference = 'Stop'
$ts = Get-Date -Format 'yyyyMMdd-HHmmss'
$file = "segbin-$ts.sql"
docker compose exec -T -e "OUT=$file" db sh -c 'mkdir -p /backups && mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers --databases segbin_db > "/backups/$OUT" && ls -l "/backups/$OUT"'
if ($LASTEXITCODE -ne 0) { throw 'Backup failed. Is the stack running (docker compose up -d)?' }
# readability check: the dump must contain the users table
docker compose exec -T -e "OUT=$file" db sh -c 'grep -c "CREATE TABLE .users." "/backups/$OUT"'
Write-Host "Backup written to the backups folder as $file. Keep a copy somewhere safe."
