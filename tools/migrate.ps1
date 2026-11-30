# Run database migrations with the ADMINISTRATIVE database account while the web application itself uses the restricted
# account (DB_APP_USER, see docs/PHASE2_POINTS.md). Windows PowerShell, from the project folder, Docker stack running:
#     powershell -ExecutionPolicy Bypass -File tools\migrate.ps1            apply pending migrations
#     powershell -ExecutionPolicy Bypass -File tools\migrate.ps1 --status   any tools/migrate.php option is passed through
# The root password is read from the db container's own environment and handed to tools/migrate.php on STDIN
# (--password-stdin). It never appears on a command line, in the web container's environment, in .env, on screen or in a log.
# Linux/macOS equivalent:
#     docker compose exec -T db printenv MARIADB_ROOT_PASSWORD | docker compose exec -T web php tools/migrate.php --password-stdin
# Back up first:  powershell -ExecutionPolicy Bypass -File tools\backup.ps1
$ErrorActionPreference = 'Stop'
# Windows PowerShell re-encodes text piped between two programs; a UTF-8 profile would prepend a byte-order mark. Plain ASCII.
$OutputEncoding = New-Object System.Text.ASCIIEncoding
docker compose exec -T db printenv MARIADB_ROOT_PASSWORD | docker compose exec -T web php tools/migrate.php --password-stdin @args
if ($LASTEXITCODE -ne 0) { throw "Migration did not finish (exit $LASTEXITCODE). If a migration was started the site stays in maintenance until it finishes; run this again." }
