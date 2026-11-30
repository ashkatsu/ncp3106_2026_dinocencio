# Phase 2: points and rewards (operations guide)

Branch `phase-2-points-rewards` (from `WebApp` @ `0d71ef0`). Status and test evidence: `docs/IMPLEMENTATION_PROGRESS.md`.
Phase 1 guide (still valid): `docs/PHASE1_SECURITY.md`.

## How points work now
- **Available points** = `users.points`. It is a cache of the **points ledger** (`points_ledger`, append-only). It changes in one
  place only (`ledger_post()` in `lib/ledger.php`), inside a database transaction that locks the user row. A database trigger
  refuses every other change to `users.points`; two more make the ledger and the audit log append-only.
- **Reserved points** = the price of the student's pending and approved requests. They already left the available balance.
- **Lifetime earned** = earning rows in the ledger (minus reversed ones) + points of deposits made before the ledger existed.
- **Redeemed** = price of claimed requests. **Penalties** = deducted penalty amounts (minus reversed ones).
- Ledger row types: `opening_balance`, `earn`, `reserve`, `refund`, `penalty`, `adjustment`, `reversal`. Every row has a UNIQUE
  `ref`, so one event can never be booked twice (one reservation per request, one refund per request, one penalty per user +
  type + incident, one reversal per row, one adjustment per submitted form).
- **Earning** goes through `ledger_earn()`. Until Phase 3 (verified disposal sessions) it accepts **simulated accounts in
  development mode only**; real accounts are refused (`VERIFIED_DISPOSAL_ENABLED = false`). The old hardware endpoint stays
  disabled (HTTP 503).

## Reward lifecycle
```
pending --approve--> approved --mark claimed--> claimed          (final, never refunded automatically)
pending --reject--> rejected      pending --cancel (student or admin)--> cancelled
approved --cancel (admin)--> cancelled        pending/approved --expire--> expired
```
- Requesting reserves the points and **one unit of stock** in one transaction (user row, then reward row locked). If the stock
  or the balance is not enough, nothing is reserved.
- Rejected, cancelled and expired requests give the points back once (`refund:<reference>`) and put the reserved unit back.
- Any active administrator may mark a reward claimed; the administrator, time, reference and transition are recorded.
- Every request has a reference (`RD-XXXXXXXX`; requests from before Phase 2 keep `RD-L000123`, based on their id).
- Real accounts use the real stock; simulated accounts use the separate simulated stock (`sim_stock_*`).
- Name and price are copied into each request, so editing the catalogue never changes history. A reward that was ever
  requested cannot be deleted, only deactivated.

### Requests from before Phase 2 (`legacy = 1`)
- Their points were already deducted by the old code: they got **no** reservation row and are never charged again.
- They reserved no stock (stock was not tracked), so they never put stock back either.
- Old **pending**: the 7-day expiry starts at migration time (no sudden mass expiry).
- Old **approved** ("legacy approvals"): **no automatic expiry and never an automatic refund**, because the item may already
  have been handed out under the old system, which recorded no hand-out. The admin dashboard shows a red **"Legacy approvals
  need a decision"** card with a count, each row is labelled **"Legacy approval: decide manually"**, and the filter
  *Legacy approvals (need a decision)* lists only them. The administrator decides:
  - handed out, or it cannot be ruled out: **Mark claimed** (no ledger movement);
  - not handed out (checked with the booth record or the student): tick **"I confirmed it was NOT handed out"**, write how it
    was checked, **Close and refund**. The plain *Cancel and refund* button is not offered for these rows, and the server
    refuses any refund of a legacy approval without the confirmation and a reason (also for a direct POST). The audit row
    records "confirmed handed out" / "confirmed NOT handed out" and the reason.
- Old **declined** stays as it is (already refunded by the old code; shown as "Rejected").

## Expiry processing
Expiry is idempotent and safe to run in parallel (each request is locked; the refund reference is unique; a whole run holds
the `segbin_housekeeping` lock). It runs in three places:
1. **Docker: the `scheduler` service** (docker-compose.yml). Nothing to install. It uses the same image, code and database
   account as `web`, runs `php tools/housekeeping.php` every `SCHEDULER_INTERVAL` seconds (default 15), and starts with the
   stack (`restart: unless-stopped`). Every run is a fresh PHP process: if the database is restarting (exit 1) or a migration is
   running (exit 2), that run changes nothing and the next one retries. `docker compose logs scheduler` shows each expiry.
2. On every load of the admin dashboard and the student portal (up to 50 / 25 overdue requests per load).
3. **XAMPP (no Docker): Windows Task Scheduler.** Create the task once in an administrator PowerShell (adjust both paths):
   ```powershell
   schtasks /Create /SC MINUTE /MO 5 /TN "SegBin housekeeping" /RU SYSTEM /TR "C:\xampp\php\php.exe C:\xampp\htdocs\segbin\tools\housekeeping.php"
   schtasks /Run /TN "SegBin housekeeping"          # run it once now
   schtasks /Query /TN "SegBin housekeeping" /V /FO LIST | findstr /i "Result Run"   # "Last Result: 0" = success
   ```
   MySQL/MariaDB (XAMPP Control Panel) must be running; a run while it is stopped fails harmlessly and the next run retries.
   **Not executed on any machine yet**: the command it runs was tested, the Task Scheduler entry itself was not created here.
   Linux/macOS without Docker: cron `*/5 * * * * php /path/to/project/tools/housekeeping.php >> ~/segbin-housekeeping.log 2>&1`.

`tools/expire_redemptions.php` (reward expiry only) still works for a manual run. Tested in `tests/scheduler.sh`: database
unreachable, maintenance window, automatic resumption, 2 schedulers + 6 manual runs at the same moment -> exactly one refund per
request; claim-versus-expiry races at the deadline: `tests/phase2.sh` group X.
Durations are settings (`redeem_pending_days`, `redeem_claim_days`, default 7 and 7) under **Points and penalties > Points settings**.

## Settings (admin: Points and penalties)
| Setting | Default | Notes |
|---|---|---|
| Points per category | 5 / 3 / 10 | Biodegradable / non-biodegradable / recyclable |
| Daily earning limit | 0 (off) | Earnings above the limit on the same day (Asia/Manila) are not paid |
| Penalty: deliberate false report | empty | Empty = not configured: the penalty cannot be applied in production. Development uses 10 while empty |
| Penalty: deliberate disposal cheating | empty | Same; development uses 20 while empty |
| Pending / claim days | 7 / 7 | |

Penalties are only applied by an administrator who ticks "verified as deliberate", with an incident reference and a reason. They
are capped at the available balance (no negative balance, no debt). Requested and actual deduction are both stored. Nothing in
the system applies a penalty automatically (hardware faults, sensor disagreement, abandoned sessions, failed detections and
unverified disposals never call it).

## Development data (optional)
`docker compose exec web php tools/seed_dev_rewards.php` (refused unless `APP_ENV=development`): adds Ballpen 50 (10), Pencil 50
(10), Notebook 100 (5), Snack 200 (5) as development-only rewards with simulated stock, and gives the three real rewards a
simulated stock of 5. Real stock is never touched. Simulated accounts are kept; in production they cannot log in (existing
sessions are ended too) and are excluded from every total. `tools/card.php remove-dev` now refuses once simulated accounts have
ledger history.

## Deploy / migrate (Docker)
```powershell
git fetch origin
git checkout phase-2-points-rewards               # after review
powershell -ExecutionPolicy Bypass -File tools\backup.ps1      # BACKUP FIRST (outside the project)
docker compose up -d --build                      # named volumes are kept; also starts the scheduler service
powershell -ExecutionPolicy Bypass -File tools\migrate.ps1     # applies 001 (if missing) and 002; the site shows "maintenance" meanwhile
powershell -ExecutionPolicy Bypass -File tools\migrate.ps1 --status
docker compose exec web php tools/reconcile.php   # must print RESULT: consistent
```
Never `docker compose down -v` (it deletes the database volume). A development laptop adds `APP_ENV=development` to `.env`
before `docker compose up -d`; the real bin's PC never does.
Then, as an administrator: **Rewards and stock** > count the physical items and enter them (stock starts at 0), **Points
settings** > enter the production penalty amounts if penalties will be used, and review old approved requests (Reward
requests > filter "Approved").
- Until `migrate.php` has finished, every PHP page answers HTTP 503 "maintenance" instead of failing half-way. CLI tools stop
  with a message (exit code 2).
- Staged upgrade: `php tools/migrate.php --to=001` applies only up to 001.
- XAMPP: `php tools\migrate.php` from the project folder (settings from `.env`), backup with `mysqldump` to a folder outside `htdocs`.
- Optionally use a `.env` line `SESSION_IDLE_MINUTES=30` (default 30) and `SESSION_MAX_HOURS=12`.

## Dedicated database account (applied on the development laptop 2026-12-01)
The web application and the scheduler connect as **`segbin_app`** (SELECT, INSERT, UPDATE, DELETE on the SegBin database only).
Migrations and account management use the administrative account (`root`), and only for that command.
The MariaDB root password itself was **not** changed.

**This laptop (done 2026-12-01, verified):** account created with `tools/create_app_db_user.php`, password stored only in `.env`
(`DB_APP_USER` / `DB_APP_PASSWORD`), containers recreated, `web` and `scheduler` run as `segbin_app`. Checked on the live
database (writes inside transactions that were rolled back): CREATE / DROP / ALTER / TRIGGER / GRANT and reading `mysql.user`
are refused (errors 1142 / 1044); the balance trigger and the append-only triggers still fire for this account; a complete
ledger transaction (row lock, ledger insert, balance update) works; `GET_LOCK` works; reconcile and housekeeping run with it;
`migrate.php` refuses with guidance. Scratch-database tests: group U of `tests/phase2.sh`.

**The group member's laptop (NOT done yet; follow exactly, in order):**
1. `git pull` the reviewed branch; Docker Desktop running; `docker compose up -d` so the stack is on the current compose file.
2. Backup: `powershell -ExecutionPolicy Bypass -File tools\backup.ps1` (must print "dump complete").
3. Migrations first, still as root: `powershell -ExecutionPolicy Bypass -File tools\migrate.ps1`, then `... migrate.ps1 --status`.
4. `docker compose exec -T web php tools/create_app_db_user.php` -> copy the printed password **directly** into `.env` as
   `DB_APP_USER=segbin_app` and `DB_APP_PASSWORD=...` (no quotes, no spaces). Do not paste it anywhere else.
5. `docker compose up -d` (recreates web and scheduler; volumes are kept). Never `down -v`.
6. Verify: `docker compose exec web sh -c 'echo $DB_USER'` prints `segbin_app`; `docker compose exec web php tools/reconcile.php`
   ends with `RESULT: consistent`; log in once in the browser; `docker compose logs scheduler` shows no "exited with".
7. From now on: migrations with `tools\migrate.ps1` (it reads the root password from the db container and passes it on
   standard input; it is never typed, shown, stored in `.env` or put in the web container's environment).
- XAMPP instead of Docker: `php tools\create_app_db_user.php --host=localhost`, then in `.env` set `DB_USER=segbin_app` and
  `DB_PASS=<password>`; migrations: `php tools\migrate.php --password-stdin` and type the root password (XAMPP's default root has
  no password: set one in phpMyAdmin first if the PC is shared).
- Undo: remove the two lines from `.env`, `docker compose up -d` (back to root). New password: `create_app_db_user.php --rotate`.

## Rollback
The migration is additive: new tables, new columns, new triggers. Nothing was deleted or rewritten. **Tested end to end on a
scratch database** with `bash tests/rollback.sh run` (group B, real HTTP against the old code exported from Git).
1. **Back up first** (`tools\backup.ps1`).
2. **Code:** switch to the Phase 1 code (`git checkout WebApp`), then **remove the two Phase 2 balance triggers**, because the old
   code changes `users.points` directly and would otherwise fail with HTTP 500 (test B5):
   ```sql
   DROP TRIGGER IF EXISTS users_points_via_ledger; DROP TRIGGER IF EXISTS users_points_start_zero;
   ```
   (open the SQL prompt with `docker compose exec db mariadb -uroot -p segbin_db`; it asks for the root password, which is
   `DB_PASSWORD` from `.env`, or `segbin-root` if that line was never set). Keep the four ledger/audit append-only
   triggers: the old code works with them (B6-B9). The new tables stay unused. The Phase 1 code has no schema check and no ledger,
   and deletes cancelled requests; balance changes made while rolled back are NOT in the ledger.
3. **Forward again:** switch back to this code, then re-apply 002, which restores the two triggers (every statement is idempotent):
   ```powershell
   powershell -ExecutionPolicy Bypass -File tools\migrate.ps1 --reapply=002
   docker compose exec web php tools/reconcile.php        # lists each account whose balance changed without the ledger
   docker compose exec web php tools/reconcile.php --book-rollback-differences --reason="rolled back to WebApp from <date> to <date>"
   ```
   The booking adds ONE audited `adjustment` row per listed account for exactly the difference and does **not** change the
   balance again (the old code already did), so nothing is charged or paid twice; running it twice books nothing (B13-B18).
   Requests made while rolled back have no reference: re-applying 002 turns them into legacy requests (`RD-L...`, never charged
   again, B12); an approved one then appears under **Legacy approvals**.
4. **Database damaged:** follow the data-aware procedure in `docs/PHASE1_SECURITY.md` (fresh backup first, restore into a
   scratch database, carry over newer rows). Never restore blindly over newer data. Backups include the triggers (`--triggers`).
5. **Interrupted migration:** run `tools\migrate.ps1` again (it resumes; the site stays in maintenance until it finishes).

## First administrator (live database: none exists yet)
```powershell
docker compose exec -T web php tools/provision_admin.php            # add --uid=<card number> if the admin has a physical card
```
It prints a one-time code `XXXX-XXXX-XXXX` (valid 7 days, stored only as a hash, not in any file). Then in the browser:
http://localhost:8080/login.html -> **Create account** -> enter the code, your name, email and your own password (8+ characters)
-> log in -> the admin dashboard opens. The code works once; a lost or expired code: run the command again (the old code is revoked).

## Files
`lib/ledger.php` (ledger, settings, penalties, adjustments, reversals, deactivation, reconciliation), `lib/rewards.php`
(catalogue, inventory, lifecycle, expiry), `points.php`, `rewards.php`, `audit.php` (admin pages), `tools/housekeeping.php`,
`tools/expire_redemptions.php`, `tools/reconcile.php`, `tools/seed_dev_rewards.php`, `tools/create_app_db_user.php`,
`tools/migrate.ps1`, `migrations/002_phase2_points_rewards.sql`, `tests/phase2.sh`, `tests/scheduler.sh`, `tests/rollback.sh`.
