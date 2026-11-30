# Phase 3: smart-bin backend (operations guide)

Branch `phase-3-smart-bin-backend` (from the Phase 2 checkpoint `c8f27b9`). Device API contract, state diagram, firmware rules
and open hardware decisions: `docs/HARDWARE_INTEGRATION.md`. Status and test evidence: `docs/IMPLEMENTATION_PROGRESS.md`.

**Implemented and tested in software only.** No ESP32, RFID reader, servo, sensor, camera kiosk or Roboflow detection was
connected. Real students cannot earn points from the bin yet: no physical deposit verification source is trusted.

## What exists now
| Part | Where |
|---|---|
| Device registry, per-device credentials (derived from `DEVICE_CRED_KEY`, never stored), HMAC request signing, nonce replay protection, timestamp window, per-device rate limit, failed-auth throttle | `lib/devices.php`, `tools/device.php` |
| Disposal session state machine (one active session per station and per student, DB-enforced), classification interface, availability (fail closed), command queue, acknowledgements, deposit verification, finalisation and earning through the Phase 2 ledger, timeouts, restart recovery, NEEDS_REVIEW, evidence trail | `lib/disposal.php`, `migrations/003_phase3_disposal_sessions.sql` |
| Authenticated hardware endpoint | `device_api.php` |
| Admin: stations, compartments, devices (enable / disable / revoke), sessions with evidence, Needs review | `stations.php`, `station_action.php` |
| Simulator on the same state machine (development only) | `bin.php`, `bin.js`, `bin_api.php` |
| Timeouts in the background | `tools/housekeeping.php` (scheduler service, every 15 s) |
| Manual adjustments: password re-authentication + confirmation + reason, atomic audit | `points.php`, `admin_reauth()` in `lib/ledger.php` |
| Old `bin_api.php` tap/deposit/shared key | answers HTTP 410 |

Settings (admin, Points and penalties > Points settings): detect 60 s, open 20 s, deposit 30 s, close 20 s, minimum confidence
60 %, 3 classification attempts, availability valid 300 s. Points 5 / 3 / 10, daily limit off, penalties as in Phase 2.

## Deploy (Docker)
```powershell
git checkout phase-3-smart-bin-backend                          # after review
powershell -ExecutionPolicy Bypass -File tools\backup.ps1       # backup first
docker compose up -d                                            # web + scheduler pick up the code (no rebuild needed)
powershell -ExecutionPolicy Bypass -File tools\migrate.ps1      # applies 003 (additive); maintenance page meanwhile
docker compose exec web php tools/device.php keygen             # once: put DEVICE_CRED_KEY=... into .env, then docker compose up -d
docker compose exec web php tools/reconcile.php                 # RESULT: consistent
docker compose exec web php tools/device.php seed-sim           # development PC only
```
Physical stations and devices: `docs/HARDWARE_INTEGRATION.md` section 2. On a production PC `seed-sim` is refused and every
simulated device is refused by the API.

## Rollback (tested: `P2_REF=c8f27b9 bash tests/rollback.sh run`, group C)
Migration 003 only adds tables, two nullable/unique columns-and-keys on `deposits`, settings rows and two triggers on the new
`disposal_events` table. The Phase 2 code accepts a newer schema, so **rolling back is code only, no SQL**:
1. Backup. `git checkout c8f27b9` (or `phase-2-points-rewards`). `docker compose up -d`.
2. The Phase 2 code ignores the new tables; logins, portal, ledger and reconciliation work (C2-C5). The hardware API no longer
   exists (old `bin_api.php` refuses hardware calls), so bins stop working: disable them first.
3. Forward again: check out this branch; nothing to migrate (C6); `tools/reconcile.php` (C7).
Never drop the new tables while data in them is still needed as evidence.

## Tests
`bash tests/phase3.sh run` (acceptance, signed requests against throw-away containers and a scratch DB), plus the regression
suites `tests/phase1.sh`, `tests/phase2.sh`, `tests/rollback.sh`, `tests/scheduler.sh`.
