# SegBin implementation progress

Branch: `phase-1-security` (from `WebApp` @ `b164527`). **Nothing is committed or pushed.** Operations guide: `docs/PHASE1_SECURITY.md`.

| Phase | Status |
|---|---|
| 1 Security and foundation | **Implemented and tested in software. Awaiting review.** Not yet verified on the group member's laptop or on XAMPP. |
| 2 Points and rewards | Not started (waiting for approval) |
| 3 Smart bin backend | Not started |
| 4 Ultrasonic and reporting | Not started |
| 5 AI and kiosk | Not started |
| 6 Simulation and QA | Not started |
| 7 Physical integration | Not started. Hardware-dependent. Nothing is claimed as working. |

## Phase 1: baseline recorded before changes
- Git: branch `WebApp`, clean tree, `.env` not tracked and never in history.
- Database `segbin_db` (MariaDB 11.8.10, system time zone UTC, STRICT mode): 1 user (simulated student card `9000000002`, 0 points), 4 cards, 0 deposits/redeems/alerts, **no administrator**.
- Backup: `..\segbin_backups\pre-phase1-20261130-233130.sql` (outside the project). Readability confirmed: restored into scratch database `segbin_verify`, row counts matched the live DB (1/4/0/0/0), scratch DB dropped.
- Working before the change (observed): site and public stats, `auth.php`, `bin_api.php`, `.env` blocked, `docs/` and `tools/` blocked. Weak points observed: public card list, default key accepted, `.git`/SQL/compose downloadable, simulator on by default.

## Phase 1 test evidence: `bash tests/phase1.sh setup && bash tests/phase1.sh run`
Last full run: **207 passed, 0 failed** (real HTTP requests and CLI/SQL against throw-away containers on :8081/:8082/:8083 and scratch databases; the live DB was only read). Two earlier runs failed because of bugs in the test script itself (path handling, reused code, a session that K1 correctly invalidated); they were fixed in the script, not in the product code.

| Group | What was proven | Result |
|---|---|---|
| A web exposure | 34 sensitive paths return 403 (`.git/*`, `.env*`, `.vscode`, Dockerfile, compose, `*.sql`, `*.md`, `lib/ tools/ docs/ tests/ migrations/ backups/`, `config.php`, encoded `.git`); 7 public files still 200; no directory listing; nosniff header | Passed |
| B/C/D registration | First admin via one-time code; reused, expired, revoked, invented, simulated-in-production codes rejected; `role=admin` field cannot elevate; old card-number-only registration rejected; public card list gone; weak password rejected; code kept on a duplicate email; plaintext code never stored (64-char hash only); code shown once | Passed |
| E concurrency | 12 parallel registrations with one code: exactly 1 account; 12 parallel with two simultaneously valid codes for one card: exactly 1 account | Passed |
| F throttling | 5 wrong logins then 429 (even for the right password), recovers after the window; 8 wrong activation codes then 429 | Passed |
| G access control | Student blocked (403) from admin/camera/simulator/users/form/infer pages; anonymous redirected / 401; admin camera diagnostics works; Detect Once creates no deposit and no points; simulator 404 in production | Passed |
| H fail closed | Old default key, forged simulator key, anonymous and student calls to `bin_api.php`: HTTP 503, no deposits, no point change; no hardware secret anywhere; no `BIN_KEY` in the container and the site still works | Passed |
| I/J simulator + stats | Simulator: admin + development + CSRF only; real student rejected; simulated deposit changes only the simulated account; public stats exclude simulated data in both modes; admin dashboards exclude it in production and include it (with banner) in development | Passed |
| K role/status | Disabled user logged out on next request; demoted admin loses admin pages; disabled admin logged out | Passed |
| L admin form | Short/reserved UIDs rejected, self-demotion blocked, points change recorded in the audit log | Passed |
| M regression | Student dashboard, redeem hold, cancel/decline refund once, no redeem beyond balance, approve, report full bin, admin empty, CSRF still enforced, public home/login, Manage users | Passed |
| N audit | Rows for provisioning, registration, card add, code issue/revoke, user update, redeem approve/decline, bin emptied; no activation code in the audit log | Passed |
| O errors/secrets | Database down: generic 503 with no host, DB name, password, stack trace or path; `display_errors` off; Roboflow key and DB password not in any page | Passed |
| P compose | `APP_ENV` defaults to production; no `BIN_KEY`; inference bound to 127.0.0.1; backup mount outside the project; dev cards no longer auto-seeded; DB port not published | Passed |
| Q migrations | Fresh DB, copy of the real data, repeated run, interrupted run (stopped after 4 statements) then resumed, third run no-op; user rows identical before/after; RFID columns widened; flag backfilled | Passed |
| R live stack | `login.html` 200; `.git`, SQL, `.env` 403; card list removed; live DB unchanged (1 user, 0 deposits, 0 redeems); migration 001 applied | Passed |

Also: `php -l` on every changed PHP file (0 problems), `node --check` on the changed JS files, `tools/backup.ps1` run end to end (dump written outside the project, `users` table found).

### Untested or not possible here
- **Group member's laptop**: not tested (different DB/config possible). Use the commands in `docs/PHASE1_SECURITY.md`.
- **XAMPP/Apache outside Docker**: not tested. Needs `AllowOverride All` (XAMPP default) for `.htaccess`; settings come from `.env`.
- **Browser UI**: `login.html`/`script.js` (activation-code field, removed card list) were checked by `node --check` and by exercising the same API calls, **not clicked through in a real browser**. Please do a manual pass.
- **Roboflow/camera**: the inference container was not running here (only the authorisation of the diagnostics page was tested; an actual detection was not).
- **Hardware (RFID reader, ESP32, servos, ultrasonic, deposit sensor)**: nothing connected; hardware endpoints are deliberately disabled.

## Remaining vulnerabilities and limitations after Phase 1
1. **No administrator exists in the live database yet.** Run `tools/provision_admin.php` (see the guide). The old way (claiming the public admin card) no longer exists.
2. **Throttle limits are per address and per account.** Behind Docker Desktop every client can appear as one address, so a single abuser can trip the shared limits (login 40/15 min, registration 30/15 min) for everyone, and repeated wrong passwords lock one account for 15 minutes (a known trade-off).
3. Points are still one mutable counter; admin edits are now audited but not ledgered (Phase 2). Rewards, stock, redemption lifecycle unchanged (Phase 2).
4. Deleting a user still leaves orphaned deposits/redeems/alerts (no foreign keys yet); `delete_account` still has no password re-check.
5. A leftover simulated account (`9000000002`, "Merylle Marquez") can still log in to the student portal in production. Remove with `php tools/card.php remove-dev` before go-live (requires your decision: it deletes that test account).
6. Database still uses the `root` user with the documented default password (changing it would break existing volumes). Not published outside Docker.
7. The Roboflow inference server has no login. Compose now binds it to localhost, but **the laptop that already runs it is outside this repository**: restrict it with that machine's firewall and disable custom Python execution there.
8. Logout works over GET; no idle session timeout; no Content-Security-Policy; Google Fonts still loaded from the internet.
9. The activation code sits in the admin's server-side session briefly between issuing and display.
10. The audit log is written best-effort (a failed audit write is logged, not blocking). Transactional audit comes with Phase 2.
11. Existing timestamps display the DB's UTC clock under a Manila label (pre-existing, unchanged).
12. Pending migration is not auto-detected: running new code on an unmigrated database fails with a generic 500/503. Always run `tools/migrate.php`.

## Decisions needed before Phase 2
1. Remove the leftover simulated account on the live DB now, or keep it for development?
2. Reward catalogue seed: keep the three current rewards (kit 100, tumbler 250, voucher 500) with what initial stock?
3. Opening balances: only the current balance per user (as a documented `opening_balance` ledger row). Confirm.
4. Where the daily earning cap and penalty amounts live (settings table, admin-editable) and their first values (not set yet, by your instruction).
5. Should "Mark claimed" be performed by any admin, and what happens to approved-but-unclaimed rewards after 7 days (default: expire and refund)?

## Git synchronisation with origin/WebApp (2026-12-01)
- Remote had one new commit: `2e88261` (IanZarceno, "updated ui design, ginitna yung mascot"): rewrote `app.css`, `app.js`, `index.html` (public home redesign: top tabs, sorting game, mascot).
- No textual conflicts with Phase 1. **One functional collision:** `app.css`/`app.js` are also the student/admin portal shell (`layout.php`). The redesign dropped the portal styles and the view switching/auto-refresh, which broke the portal pages on `origin/WebApp` itself (independent of Phase 1).
- Resolution (nothing of the teammate's work was discarded or edited): his three files are kept byte-identical; the previous shell is preserved as `portal.css` / `portal.js` (identical to the pre-redesign `app.css`/`app.js`) and `layout.php` now loads those. The public home keeps using his `app.css`/`app.js`.
- Re-run of the whole suite on the merged tree: **220 passed, 0 failed** (207 earlier + 13 integration checks, group S).
- Not verified: how the redesigned home and the portal pages *look* in a browser (only asset wiring and served content were checked).
