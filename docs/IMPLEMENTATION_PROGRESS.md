# SegBin implementation progress

Branches: `phase-2-points-rewards` (from `WebApp` @ `0d71ef0`) holds the **Phase 2 checkpoint** (local commit, not pushed,
not merged). Phase 3 continues on `phase-3-smart-bin-backend`, created from that checkpoint.
Guides: `docs/PHASE1_SECURITY.md` (Phase 1), `docs/PHASE2_POINTS.md` (Phase 2, deployment, scheduler, DB account, rollback).

| Phase | Status |
|---|---|
| 1 Security and foundation | **Complete.** |
| 2 Points and rewards | **Finalized (2026-12-01), local checkpoint commit.** Accepted conditionally: not verified in a real browser, on XAMPP, or on the group member's laptop. |
| 3 Smart bin backend | **Implemented and tested in software** (branch `phase-3-smart-bin-backend`, local commit, not pushed/merged). No hardware connected; real students cannot earn from the bin yet. |
| 4 Ultrasonic and reporting | **Implemented and tested in software** (branch `phase-4-ultrasonic-reports`, local commit, not pushed/merged). No sensor connected; firmware unchanged; physical compartments uncalibrated. Guide: `docs/PHASE4_ULTRASONIC_REPORTS.md`. |
| 5 AI and kiosk | **Implemented and tested with the real inference server and model** (branch `phase-5-ai-kiosk`, local commit, not pushed/merged). Live Iriun feed NOT verified in a browser (no browser control here). Guide: `docs/PHASE5_AI_KIOSK.md`. |
| 6 Simulation and QA | Not started |
| 7 Physical integration | Not started. Hardware-dependent. Preparation only: starter ESP32 firmware in `firmware/` (compiles; all hardware disabled; not run on a board), guide `docs/ESP32_SETUP.md`. Nothing is claimed as working. AI detection and hardware were NOT tested. |

## Phase 2 finalization (2026-12-01, this development laptop only)
| Item | Done | Evidence |
|---|---|---|
| Backup before changes | `..\segbin_backups\pre-finalize-live-20261201-013718.sql` (users table, 6 triggers, complete); `.env` copy `..\segbin_backups\env-before-finalize.bak` (private, outside the project) | checked |
| Live containers recreated | `docker compose --profile inference-gpu up -d --no-build --pull never`: no image pulled or rebuilt; volumes `segbin_db_data` and `inference_cache` kept; Roboflow settings and model cache intact | data 1 user / 0 points / 4 cards before and after; reconcile consistent |
| BIN_KEY removed | absent from the containers' environment and from compose / `.env` | `printenv BIN_KEY` empty; phase1 P2 |
| Mode | production stays the compose default; **this laptop sets `APP_ENV=development` in `.env` on purpose** (simulator) | phase1 P1 (default checked against an empty env file); production container on a scratch copy: simulated login refused, simulator/hardware POST refused; development container: allowed |
| Inference port | `127.0.0.1:9001` only | reachable from localhost and from the web container, **not** from the LAN address |
| Dedicated DB account | `segbin_app` (SELECT/INSERT/UPDATE/DELETE on `segbin_db`) created; `web` and `scheduler` use it; root password unchanged | on the live DB (writes rolled back): CREATE/DROP/ALTER/TRIGGER/GRANT/mysql.user refused; triggers fire; full ledger transaction works; GET_LOCK works; reconcile/housekeeping run; `migrate.php` refuses with guidance |
| Migrations with the admin account | `tools/migrate.ps1` (root password piped from the db container to `migrate.php --password-stdin`; never on a command line, in `.env` or the web environment) | run on the live stack (`--status`, no-op apply) |
| Nested old copy | moved to `Desktop\segbin_archive\nested-old-copy-ncp3106_2026_dinocencio-20261201\` (outside the project, Git and the Docker build context); its gitlink removed from the outer index; `README.txt` next to it | before: 15 commits all in the main repo, no stash, no changes, 2 empty untracked files; after: 198 files, `git fsck --full` clean, 15 commits |
| First administrator | flow verified under the restricted DB account on a scratch DB (code -> account -> admin dashboard; code single-use; stored only as a hash; not in any file). **Live DB: still 0 administrators** (to be created by you) | ad-hoc check + phase1 B, phase2 M25 |
| Reward expiry schedule | compose service `scheduler` (same image/code/account, `tools/housekeeping.php` every 15 s, restart unless-stopped); XAMPP: Task Scheduler command documented, **not executed** | `tests/scheduler.sh` 15/15 |
| Legacy approvals | red "Legacy approvals need a decision" card + count, row label, filter; refund only with "NOT handed out" confirmation + reason (server-side, also for direct POST); no plain Cancel button for those rows; audited | phase2 L8b-L11b |
| Rollback procedure | executed on a scratch DB with the real WebApp code: trigger refusal without the step, documented trigger removal, old code works, `migrate.php --reapply=002`, `reconcile.php --book-rollback-differences` (new) books the difference once without changing balances | `tests/rollback.sh` group B |
| Backup script | `tools/backup.ps1` fixed for Windows PowerShell 5.1 (its readability check never worked there: embedded quotes are stripped) and now fails on an incomplete dump | run on the live stack |

Defects found and fixed during finalization: (1) my first legacy-guard version read `$o` inside a closure that did not capture it,
so even confirmed refunds were refused; caught by the new tests L8g-L11b (7 failures), fixed. (2) Test containers without an
explicit `APP_ENV` silently became development once `.env` said so (the project folder, including `.env`, is mounted); every
test container now sets `APP_ENV` explicitly. (3) `backup.ps1` / the first `migrate.ps1` were broken by Windows PowerShell 5.1
quote stripping and pipe re-encoding (BOM); rewritten without embedded double quotes, ASCII pipe encoding, BOM tolerated.
Not done on purpose: no root password change, no `down -v`, no push/merge, nothing on the group member's laptop.

## Baseline found on this machine (2026-12-01), before Phase 1-2 changes
- Git: `WebApp` = `origin/WebApp` = `0d71ef0`, clean. `.env` not tracked.
- **The running Docker stack was started from the pre-Phase-1 compose file** (`APP_ENV=development`, a `BIN_KEY` variable,
  inference published on `0.0.0.0:9001`), and **the live database had never been migrated** (no `schema_migrations`). Because
  the web container bind-mounts the source, Phase 1 code was running on the old schema: **login and public statistics returned
  HTTP 500** (missing `login_attempts` / `is_simulated`). This is exactly the "pending migration not detected" gap.
- Live data: 1 user (simulated card `9000000002`, 0 points), 4 simulated cards, 0 deposits / redeems / alerts.
- **Nested old copy `ncp3106_2026_dinocencio/`** (gitlink to commit `798ba9b`): its PHP was served over HTTP (200). In Docker it
  cannot reach the database (it leaked a stack trace with file paths); on XAMPP (`localhost`, `root`, empty password) it would
  connect to the real database with the old unauthenticated registration and user management.
- Backups (outside the project, readability verified): `..\segbin_backups\pre-phase1-20261201-003056.sql` (restored into a
  scratch DB, row counts matched 1/4/0/0/0, scratch dropped) and `..\segbin_backups\pre-phase2-live-20261201-010046.sql`
  (taken right before migrating; identical content).
- Live database then migrated (001 + 002, additive): the one balance is unchanged, reconciliation consistent, site works again.
  The running containers were **not** recreated (their stale environment is listed under limitations).

## Remaining Phase 1 corrections (done)
| Correction | Implementation | Evidence |
|---|---|---|
| Simulated accounts cannot authenticate in production, incl. existing sessions | `auth.php` refuses; `current_user()` ends a simulated session when not in development | phase2 S4, S6b, S6c |
| Schema version check + safe maintenance | `config.php`: `SCHEMA_VERSION = '002'`; pending / running / interrupted migration -> HTTP 503 maintenance page, CLI tools exit 2; `migrate.php --to=NNN` | phase2 M1-M1e, M17, M22 |
| POST logout with CSRF | `logout.php` (GET shows a confirmation form only); all portal / admin links replaced by POST forms; cookie deleted | phase2 O1-O7 |
| Idle expiry + secure regeneration | `SESSION_IDLE_MINUTES` (30), `SESSION_MAX_HOURS` (12); new id at login; rotation every min(15 min, idle/2) with a 60-second hand-over so in-flight requests survive and the old id dies | phase2 I1-I6, phase1 C4 |
| Dedicated database account (prepared, not switched) | `tools/create_app_db_user.php` (SELECT/INSERT/UPDATE/DELETE on one DB); compose uses `DB_APP_USER`/`DB_APP_PASSWORD` when set, root otherwise; `migrate.php` explains the admin account | phase2 U1-U9 |
| Atomic audit for critical admin operations | `audit_tx()` inside the same transaction (points, penalties, reversals, settings, rewards, stock, request transitions, user edits/deactivation, cards, codes, bin emptied); audit table append-only | phase2 Q1-Q2 (forced audit failure -> nothing changed) |
| First-administrator provisioning | unchanged and re-verified: CLI only, one-time hashed code | phase1 B1-B4, N; phase2 M25, Z9 |
| Sensitive-file restrictions for new files | `.htaccess` also blocks `ncp3106_2026_dinocencio/`; new files live in protected folders | phase1 A1, phase2 Z9 (15 paths) |

## Phase 2 summary
- **Points ledger** (`points_ledger`, append-only, UNIQUE `ref` per event): opening balance, earning, reservation, refund,
  penalty, adjustment, reversal. `users.points` = cached available balance, changed only by `ledger_post()` under a row lock;
  DB triggers enforce it. Available / reserved / lifetime earned / redeemed / penalties are shown separately.
- **Opening balances:** one `opening_balance` row per nonzero balance, exactly the current balance; no history invented.
  Old pending/approved requests are marked `legacy` (already deducted: never charged again, no stock).
- **Settings table** (admin-editable, audited): 5 / 3 / 10 points, daily limit 0 (off), penalties empty (not configured),
  7 / 7 expiry days. Development uses the suggested 10 / 20 penalties only while empty.
- **Rewards and inventory** (`rewards`): the three rewards with unchanged names and prices, real stock 0 until counted by an
  administrator; separate simulated stock; optional development-only rewards via `tools/seed_dev_rewards.php`.
- **Lifecycle** pending -> approved -> claimed; rejected / cancelled / expired refund once and return stock; claimed is final.
  Enforced server-side under row locks. Expiry: page loads + `tools/expire_redemptions.php` (schedule documented).
- **Penalties** only by an administrator, with confirmation, incident reference and reason; capped at the available balance;
  requested and actual amounts stored; one per user + type + incident; reversible once.
- **Deactivation instead of deletion** (admin and student self-service); accounts without any history can still be deleted.
- **Portals:** student: available / reserved / lifetime, rewards with stock, references, expiry dates, points history,
  penalties with reasons. Admin: Reward requests (approve / reject with reason / mark claimed / cancel / expire, filters),
  **Rewards and stock**, **Points and penalties** (settings, adjustment, penalty, ledger with reversal, reconciliation),
  **Audit history**. Same portal design; Ian's public home untouched.

## Test evidence
Final runs (real HTTP requests, CLI and SQL against throw-away containers and scratch databases; the live DB only read):
- `bash tests/phase1.sh setup && bash tests/phase1.sh run`: **228 passed, 0 failed** (re-run at the Phase 2 checkpoint, 2026-12-01)
- `bash tests/phase2.sh run`: **264 passed, 0 failed** (256 + 8 new legacy-approval checks L8b-L9b)
- `bash tests/rollback.sh run`: **22 passed, 0 failed** (group B: documented rollback to the WebApp code and roll-forward, scratch DB)
- `bash tests/scheduler.sh run`: **15 passed, 0 failed** (scheduler failure recovery, idempotency, concurrency; live scheduler checks)
- Live database: `tools/reconcile.php` (run as `segbin_app`): RESULT consistent

Earlier runs that failed and why (fixed in the tests unless stated): phase2 run 1, 16 failures, all from the harness: curl
`--parallel` shares one cookie engine between transfers (requests went out with the wrong session); a missing `2>&1`; SQL quoting.
Phase2 run 2: 1 failure, a **real application defect**: replaying an already-used redemption submission was refused (safe) but
with the wrong message ("not enough points"); fixed in `lib/rewards.php` (request key checked first). Phase1 run 1: J6 failed
because the test hard-coded the simulated student's name from another machine ("Merylle"; here "Meril"), which also meant
J3/J5/J7 had been passing without checking anything; the test now reads the name from the database.

| Group (phase2) | What was proven |
|---|---|
| M migration | staged `--to=001`; maintenance 503 + CLI exit 2 while pending, running or interrupted; balances identical; 6 opening rows (none for 0); no invented history; old requests unchanged, legacy + references, no re-deduction; catalogue prices kept, stock 0; retired reward kept inactive; repeated + forced re-run: no duplicates; interrupted after 9 statements, resumed, identical to the clean run |
| L legacy | old pending approved then claimed (no ledger movement); legacy approval flagged on the admin page (label, filter, no plain Cancel button); refund refused without the "NOT handed out" confirmation (also via cancel) and without a reason; with both: refunded once, audited, second refused; old declined cannot reopen; student cancels old pending once |
| R stock/concurrency | stock 0 refuses; 8 simultaneous requests with 300 points: exactly 3; last item, 8 simultaneous requests from 2 students: one winner, loser untouched; same submission 6x at once: one reservation; replay refused; 6 simultaneous cancellations: one refund, one unit back |
| T transitions | claim pending, approve/claim rejected, reject approved, student cancel approved, student calling admin actions (403), expire not due, all actions on claimed, cancel someone else's: refused; states unchanged |
| X expiry | job expires overdue pending once, second run nothing; claimed never expired; configurable 3/5 days; overdue approved expires on a page load; 3 race rounds of claim x3 + expire x3 + job x3 at the deadline: exactly one outcome and matching refund count |
| H history | price/name edit keeps request snapshots, new request uses new price, change audited; used reward cannot be deleted; deactivated reward hidden and not redeemable by direct POST; unused reward deletable; dev reward refused in production |
| P penalties | unconfigured amount refused in production; dev suggested 10; confirmation required; capped at balance (10 requested, 4 deducted, 0 left); duplicate incident refused; zero-balance penalty records actual 0; reversal once; reversal that would go negative refused; duplicate adjustment once; self-adjustment refused; reason required; student sees reasons, requested vs deducted |
| A authorization | 7 student POSTs (adjust, settings, penalty, stock, price, approve, reverse) 403; pages 403 / anonymous 302; missing CSRF 403; nothing changed; every cached balance equals its ledger sum |
| S simulated | dev rewards refused in production, seeded once in dev; simulated login refused in production and its existing session ended; simulator earnings through the ledger (flagged); daily limit 25 pays 5 then 0; simulated stock used, real stock untouched; real student cannot see/redeem dev rewards; production hides simulated rewards/requests and refuses to act on them; real balances, real ledger and public statistics unchanged |
| D deactivation | user with history deactivated (deposits, reports, ledger, balance kept), cannot log in; user without history deleted; student self-close keeps history, session ended |
| G guards | DB refuses direct points update, ledger/audit update/delete, new user with points; reconcile detects a bypass (exit 1) |
| I sessions | rotation after half the idle time, old id valid only during the hand-over, idle logout |
| O logout | GET does not log out, POST without token 403, POST with token logs out |
| U DB account | restricted account created once; grants DML on one DB only; DROP/ALTER/CREATE/drop trigger/other DB/ledger delete refused; site, login and a ledger write work with it; migrate refuses with guidance |
| Q atomic audit | with the audit insert forced to fail, adjustment / stock / settings / reject all fail and change nothing |
| Z final | reconcile consistent, no negative balance, unique refunds, legacy hardware endpoint 503 (dev + prod), no real deposit earned points, teammate files byte-identical to origin/WebApp, public home without portal assets and portal without app.css, 15 internal paths 403, new admin pages 200, live DB unchanged |

Also: `php -l` on every PHP file (0 errors), `bash -n` on both suites, `docker compose config` (root default, `DB_APP_*` override).

### Not tested / not possible here
- **Real browser:** pages were exercised through the same HTTP requests a browser sends, not clicked (see the checklist in the
  final report). Layout of the new admin pages was not visually checked.
- **XAMPP / Apache outside Docker, group member's laptop:** not tested.
- **AI detection and hardware** (camera, RFID reader, ESP32, sensors): not tested; hardware endpoints remain disabled.
- **Windows Task Scheduler entry** for the expiry job: documented, not installed on this machine (the command itself was tested).
- `SESSION_MAX_HOURS` (absolute limit) was not waited out (12 h); only the idle limit was tested.

## Remaining vulnerabilities and limitations (after the Phase 2 finalization)
Resolved on this laptop: stale container environment (recreated, BIN_KEY gone, inference on localhost), root connection
(`segbin_app`), nested old copy (archived outside the project). Still open:
1. **No administrator exists in the live database.** Create one: `docker compose exec -T web php tools/provision_admin.php`.
2. **The group member's laptop has none of the finalization steps** (containers, DB account, archive): procedure in
   `docs/PHASE2_POINTS.md`, "Dedicated database account". Nothing was done or verified there.
3. **This laptop runs in development mode** on purpose (simulator). It must not serve the real bin.
4. The MariaDB root password is the compose default unless `DB_PASSWORD` was set before the volume was created; the database
   port is not published outside Docker, but anyone with Docker access (or code execution in a container on that network) could
   use it. Changing it is a separate, deliberate step (not done).
5. **Real stock is 0** for all rewards until an administrator counts and enters it; production penalty amounts are not set.
6. DB triggers protect against code mistakes, not against someone with direct SQL access (who can set `@segbin_ledger`).
7. Throttling per address (Docker Desktop may show every client as one address), as in Phase 1.
8. Timestamps: the DB clock is UTC and is displayed under a Manila label (pre-existing). Expiry comparisons run inside the
   database and are unaffected; the daily earning limit counts from midnight Asia/Manila.
9. No Content-Security-Policy; Google Fonts loaded from the internet; the Roboflow inference server has no login.
10. The activation code is held briefly in the admin's session between issuing and display (Phase 1 item).
11. Windows Task Scheduler (XAMPP) entry documented but never executed; XAMPP itself untested.

## Decisions taken for Phase 3 (2026-12-01)
- Device identity: one registered identity and its own random credential per ESP32 and per camera kiosk, simulated and physical
  identities separate; activation / deactivation / revocation / rotation; never in browser JavaScript; rate limiting, replay
  protection, authenticated heartbeat, authorization on every request; HTTP API (TLS preferred; HTTP only on an isolated LAN).
- Real points need TRUSTED physical deposit verification; the sensor is not chosen yet, so real accounts cannot earn yet.
  Camera, object disappearance, ultrasonic change or servo acknowledgement alone are never proof. Simulated verification is
  development-only.
- Evidence is recorded per session (no video, no unnecessary personal data); failed/abandoned sessions are not cheating;
  penalties only by an administrator for confirmed deliberate abuse with reason and evidence reference.
- Points 5 / 3 / 10, daily limit off, development penalties 10 / 20; production penalties and stock set by an administrator.
- Manual adjustments: password re-authentication, explicit confirmation, reason, atomic audit (no second administrator).

## Phase 3: smart-bin backend (2026-12-01)
Guides: `docs/PHASE3_SMART_BIN.md` (deploy, rollback, files), `docs/HARDWARE_INTEGRATION.md` (API contract, signing, error
codes, state diagram, firmware rules, network/security limits, open hardware decisions).
- **Devices:** registry (`devices`, `stations`, `compartments`); per-device credential derived from `DEVICE_CRED_KEY` (none
  stored); HMAC-SHA256 signed requests, nonce replay protection, 120 s timestamp window, per-device rate limit, failed-auth
  throttle that never locks out a correctly signed device; enable / disable / revoke / rotate; simulated and physical identities
  separate; credentials only printed by `tools/device.php`, never in a browser.
- **Sessions:** server-side state machine (RFID_VALIDATED ... COMPLETED / REJECTED / CANCELLED / EXPIRED / FAILED / NEEDS_REVIEW),
  whitelist of transitions, station row lock serialising every event, one active session per station and per student enforced
  by UNIQUE keys, configurable timeouts enforced on every request and by the scheduler, append-only evidence trail, informational
  suspicious-activity flags (never automatic penalties).
- **Commands:** persistent queue, one open and one close per session (UNIQUE), expiry, re-delivery of the same id, idempotent
  acknowledgements, conflicts -> NEEDS_REVIEW; acknowledgement kept separate from lid-position evidence.
- **Classification:** backend label mapping, unknown / low-confidence / ambiguous refused, 3 attempts, one item per session;
  devices may only send *simulated* labels in development; production labels must come from `disposal_classify_backend()` (Phase 5).
- **Availability:** fail closed (unknown, stale, full, fault, student-reported full, lid open, command pending); visible, audited
  development bypass for simulated stations only.
- **Verification and points:** points only from FINALIZING with a trusted verification and a sensor-confirmed close, exactly
  once (`earn:session:<ref>`); `PHYSICAL_VERIFICATION_TRUSTED` is empty and `VERIFIED_DISPOSAL_ENABLED` stays false.
- **Recovery:** device offline / command timeouts / failed open or close / no lid evidence / ESP32 restart (boot_id) / server
  restart; uncertain physical states -> NEEDS_REVIEW, released only by an administrator who confirms the inspection.
- **Simulator** rebuilt on the same `device_dispatch()`; old `bin_api.php` tap/deposit answer 410.
- **Manual adjustments:** password re-authentication (throttled), explicit confirmation, reason, atomic audit.
- Live dev DB: migration 003 applied (backup first), `DEVICE_CRED_KEY` in `.env`, simulated station SIM-01 seeded.

### Phase 3 test evidence (branch `phase-3-smart-bin-backend`)
| Suite | Result |
|---|---|
| `tests/phase3.sh` (acceptance items 1-27, signed real HTTP, parallel requests) | **191 passed, 0 failed** (two full runs) |
| `tests/phase1.sh` (ported: legacy endpoint 410, simulator sessions, adjustment re-auth) | **228 passed, 0 failed** |
| `tests/phase2.sh` (ported likewise) | **264 passed, 0 failed** |
| `tests/rollback.sh` with `P2_REF=c8f27b9` (B: Phase 2 -> Phase 1 -> back; C: Phase 3 -> Phase 2 code -> back) | **29 passed, 0 failed** |
| `tests/scheduler.sh` | **15 passed, 0 failed** |
Failed runs on the way: rollback group B failed 9 checks on this branch because it used the current (schema 003) code against
a DB migrated only to 002 (tools correctly refused); the test now uses the Phase 2 checkpoint code for group B.

### Not tested / limitations (Phase 3)
- No ESP32, RFID reader, servo, lid or deposit sensor, ultrasonic, camera kiosk or Roboflow detection was connected.
- Physical stations cannot complete a paid disposal: by design until a verification sensor is chosen, implemented and tested.
- Plain HTTP on port 8080 (TLS not set up): acceptable only on an isolated network (see the hardware doc, section 11).
- `DEVICE_CRED_KEY` in `.env` is a single master secret for all device credentials; a leaked `.env` means rotating everything.
- Server-side inference for production classification (Phase 5) and fill-level computation (Phase 4) are not implemented.
- Simulator UI and the new admin page were exercised over HTTP, not clicked in a real browser.

## Phase 4: ultrasonic monitoring and full-bin reports (2026-12-01, software only)
Guide: `docs/PHASE4_ULTRASONIC_REPORTS.md`. Device op `reading`: `docs/HARDWARE_INTEGRATION.md`.
- Live: backup `segbin-20261201-030237.sql` (8 triggers, complete) taken first, then migration 004 applied (additive). The
  one open alert became pending report `FR-L000001`; 3 users, 0 points unchanged; reconcile consistent; SIM-01 got the
  simulator's calibration through `seed-sim`. No image rebuilt or pulled, no volume touched.
- Intentional rule change: a student report no longer blocks a compartment (Phase 3 test C12 changed accordingly); a physical
  device can no longer send a status directly (`use_reading`; Phase 3 group H now sends readings).

| Suite | Result |
|---|---|
| `bash tests/phase4.sh run` | **134 passed, 0 failed** (first run 133/1: I10c expected the reason "stale" but the compartment was Full before it went stale; refusal itself correct, check loosened to the refusal code) |
| `bash tests/phase3.sh run` | **192 passed, 0 failed** (first run 189/3: group H reused an earlier session close to its 60 s detect deadline, made visible by the extra calibration step; group H now starts from a fresh session. Isolated rerun of group H: 21/21) |
| `bash tests/phase1.sh setup && run` | **228 passed, 0 failed** (R5 hard-coded "1 live user", the live DB has 3 since before Phase 4: now compared with the count at the start; asset versions v=3) |
| `bash tests/phase2.sh run` | **264 passed, 0 failed** (asset version v=3) |
| `P2_REF=c8f27b9 P3_REF=78830c3 bash tests/rollback.sh run` | **34 passed, 0 failed** (new group D: Phase 3 code on the 004 schema and back) |
| `bash tests/scheduler.sh run` | **15 passed, 0 failed** |

Not tested: real ultrasonic sensor / ESP32 / bin (nothing physical was connected), real browser clicks (HTTP requests only), XAMPP.

## Phase 5: AI detection and camera kiosk (2026-12-01)
Guide: `docs/PHASE5_AI_KIOSK.md`. No migration, no image rebuilt or pulled, no retraining, no volume touched; live DB only read.
- Real Roboflow output verified on the running GPU inference server: object detection, classes `biodegradable`,
  `non-biodegradable`, `recyclable` (mapped by the existing `CLASS_LABELS`). Can -> 1 x recyclable 0.93; can + mug -> 2 items;
  street scene -> none.
- Kiosk (`kiosk.php`/`kiosk.js`/`kiosk_api.php`/`lib/kiosk.php`): admin-paired screen without credential or login; detection
  starts after the RFID tap, server-side inference and stability (3 consecutive single-item frames >= 60 %), then the existing
  `disposal_classify_backend()` (availability + open command). Detection stops on acceptance, resets after the outcome.
- `infer_api.php` now uses the shared `inference_run()` in `inference_config.php` (same behaviour, Phase 1 G-tests pass).

| Suite | Result |
|---|---|
| `bash tests/phase5.sh run` | **98 passed, 0 failed** (first run 96/2: W8b/C1b found a real defect: the "stop detecting" flag was lost in a PHP array union on the accepted/refused answers; fixed) |
| `bash tests/phase1.sh setup && run` | **228 passed, 0 failed** |
| `bash tests/phase3.sh run` | **192 passed, 0 failed** |
| `bash tests/phase4.sh run` | **134 passed, 0 failed** |
Not re-run: `phase2.sh`, `rollback.sh`, `scheduler.sh` (points, rewards, rollback and scheduler code unchanged).

Not tested / blockers: the **live Iriun webcam feed through a browser** (frames were posted exactly as `kiosk.js` posts them,
from real photos); a real ESP32/RFID reader/servo; HTTPS for a kiosk on another PC. Real students still cannot earn (no
trusted physical verification). Known limitation: items the model boxes separately are refused as "multiple" even when they
belong together (a cup on its saucer: 0.86 + 0.54), conservative by design.
