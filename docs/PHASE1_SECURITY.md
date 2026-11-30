# Phase 1: security and foundation (operations guide)

Applies to branch `phase-1-security`. Read `docs/IMPLEMENTATION_PROGRESS.md` for status and test evidence.

## What changed (short)
| Area | Before | Now |
|---|---|---|
| Registration | Anyone could list all card numbers (`auth.php` `cards`) and claim any free card, including an admin card | Needs an **activation code** issued by an admin: bound to one card + role, single use, expires (7 days), only its SHA-256 is stored. Atomic (one DB transaction, row locks, UNIQUE keys). |
| First admin | Possible only by claiming the public admin card | `php tools/provision_admin.php` prints a one-time code. No password is typed or stored. |
| Mode | `development` when `APP_ENV` was unset | **production** unless `APP_ENV=development` is set on purpose. Banner shown in dev mode. |
| Hardware key | Default `segbin-2026`; forging it worked | Removed. ESP32 endpoints answer **HTTP 503** until the Phase 3 session backend exists. No secret is sent to a browser. |
| Simulator | Reachable by every logged-in student; key sent to the browser | Administrator + development mode + CSRF only; works on **simulated accounts only** (`users.is_simulated=1`). |
| Camera / Detect Once | Any logged-in user | Administrators only (role re-read from the DB). Never creates a deposit or points. |
| Roles | Taken from the session cookie | Re-read from the DB on every request (disable/demote is immediate). |
| Web exposure | `.git`, SQL, compose, Dockerfile, SETUP.md downloadable | Blocked in `.htaccess` (+ `lib/ migrations/ tests/ tools/ docs/` folders). |
| Sessions | No cookie flags | HttpOnly, SameSite=Lax, Secure on HTTPS, strict mode. |
| Errors | `display_errors` on, DB errors could print details | Off; generic 503 for database problems; details only in the server log. |
| Login | No throttling | 5 failures / 15 min per account, 40 per address; registration limits too. |
| Stats | Simulated and real mixed | Public stats always exclude simulated accounts; admin/user views exclude them in production. "Accuracy" no longer counts a full bin (blocked) as the student's mistake. |
| Audit | none | `audit_log` for code/card/user/redeem/bin actions. |
| Inference port | `9001` on all interfaces | `127.0.0.1:9001` only (compose). |

## Environment-specific assumptions (check on the group member's laptop)
- Docker Desktop with the compose project from this repo; `docker compose ps` shows `web` and `db`.
- The database may differ from this machine's. **Always back up first and run `migrate.php`**: it only adds/widens, it never drops or deletes.
- The database is MariaDB (the compose image is `mariadb:11`; XAMPP also ships MariaDB). Plain MySQL is not supported by the migration tool.
- Windows PowerShell commands below; `$` variables are not used.
- Time zones: PHP uses `Asia/Manila`; the DB container is UTC. Expiry checks run inside the database, so they are unaffected; existing displayed timestamps keep their old behaviour.
- XAMPP: not tested here. Put settings in `.env` (it is read when Apache has no environment variables). Backups with `mysqldump` to a folder outside `htdocs`.

## Apply on the group member's laptop
```powershell
git fetch origin
git checkout phase-1-security          # or merge it after review
powershell -ExecutionPolicy Bypass -File tools\backup.ps1          # BACKUP FIRST (written to ..\segbin_backups, outside the project)
docker compose up -d --build           # recreates web/db containers; named volumes are kept
docker compose exec web php tools/migrate.php
docker compose exec web php tools/migrate.php --status
docker compose exec web php tools/provision_admin.php              # prints a one-time admin code (skip if an admin already exists)
```
Then open http://localhost:8080/login.html, **Create account**, enter the code.
For a development PC add `APP_ENV=development` to `.env` and run `docker compose up -d`.

Verify (should all print 403): `curl -s -o NUL -w "%{http_code}`n" http://localhost:8080/.git/HEAD` (also `/.env`, `/segbin_update.sql`, `/docker-compose.yml`).

## Provision the first administrator securely
1. `docker compose exec web php tools/provision_admin.php` (optionally `--uid=<physical admin card number>`).
2. Give the printed code only to the future administrator. It works once, for 7 days.
3. They create the account on the login page with their own email and password.
4. Extra admins: run the same command again, or use **Cards and codes** in the admin console with an admin-role card.
5. Lost admin password: `docker compose exec web php tools/reset_password.php --email=<email> --yes` (prints a random password once; requires shell access to the server).

## Backups
- `tools\backup.ps1` writes `segbin-<timestamp>.sql` to the host folder mounted at `/backups` (default `..\segbin_backups`, set `BACKUP_DIR` to change). It is outside the web root and outside Git.
- Confirm a backup is readable: it must contain `CREATE TABLE ... users` (the script checks this) and restore into a scratch database (see the progress document for the exact check that was run).

## Rollback (safe, data-aware)
The Phase 1 migration is **additive** (new tables/columns, wider RFID columns). The old code runs fine on the migrated database, so **a code rollback never needs a database restore**.

1. **Code only (normal case):** `git checkout WebApp` then `docker compose up -d`. New tables stay, unused. Note the old code re-opens the weaknesses listed above, including public registration. Do this only briefly.
2. **If the database itself is damaged:** do NOT blindly restore. Newer data (registrations, deposits, redeems, alerts, audit rows) would be lost.
   1. Take a fresh backup of the damaged/current database first (`tools\backup.ps1`).
   2. Restore the older backup into a **scratch** database: `sed "s/segbin_db/segbin_restore/g" backup.sql | docker compose exec -T db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"'` (use `Get-Content` on Windows) and check it.
   3. List what exists only in the current database: rows with `created_at` after the backup time (`SELECT ... FROM users/deposits/redeems/alerts WHERE created_at > '<backup time>'`).
   4. Copy those rows over (or ask the team) before switching the application to the restored database. Only then swap.
3. **Interrupted migration:** just run `php tools/migrate.php` again. The migration is idempotent; MariaDB DDL is auto-committed and is not rolled back, which is why every statement is safe to repeat.
4. **Locked out of admin after rollback/restore:** `php tools/provision_admin.php` (new code) or `tools/reset_password.php`.

## Known limits of Phase 1 (see the progress document for the full list)
- Hardware endpoints are disabled, not replaced (Phase 3).
- Points are still a single `users.points` counter; deletion of a user still leaves orphan rows (no foreign keys yet): Phases 2/4.
- Database root user and the documented default DB password are unchanged to keep existing volumes working.
- The activation code is held briefly in the admin's server-side PHP session between issuing and the one-time display.
