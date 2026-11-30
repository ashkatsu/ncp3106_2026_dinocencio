# Phase 4: ultrasonic monitoring and full-bin reports (operations guide)

Branch `phase-4-ultrasonic-reports` (from the Phase 3 branch). Device contract (op `reading`): `docs/HARDWARE_INTEGRATION.md`.

**Implemented and tested in software only.** No ultrasonic sensor, ESP32 or bin was connected; every reading in the tests
came from signed test requests or the simulator. ESP32 firmware was not changed.

## What exists now
| Part | Where |
|---|---|
| Signed ultrasonic readings (`reading` op): median of up to 10 samples, invalid echoes ignored, hysteresis, history | `lib/bins.php`, `device_api.php` (unchanged entry point) |
| Four statuses: Available / Full / Sensor error / Offline. Only Available opens (fail closed) | `comp_status()`, `ds_availability()` in `lib/disposal.php` |
| Calibration per compartment (empty / full distance, cm); empty = Sensor error | Stations and devices page, `bin_calibrate()` |
| Thresholds: Full at 90 %, Available again below 80 %, Offline after 300 s | Points and penalties > Points settings |
| Sensor status, fill %, last reading on both dashboards | `bin_lines()` in `layout.php` |
| Student reports: choose station (if more than one) and compartment, history with status and review note | `user.php` "Alert the admin" |
| Admin review: compare with the reading at report time, readings ±15 min and now; Confirm / Dismiss (reason) / Resolved / Deliberate false report | `admin.php` "Bins and alerts", `admin_action.php` |
| False-report penalty: Phase 2 `false_report` type, same transaction as the decision, capped at the balance, once per report, audited | `report_review()` -> `ledger_penalty_in()` |
| Simulator: readings per compartment (30 / 95 / 85 / 5 %, sensor error, noisy echoes), "Sensor goes offline" | `bin.php`, `bin.js`, `bin_api.php` |

Rules worth knowing:
- A student report never changes the sensor status. The old rule "an open alert blocks the bin" was removed on purpose.
- "Done emptying" resolves the open reports of that compartment. It does not reopen anything; the next valid reading below 80 % does.
- A penalty needs: the in-person-check box, the deliberate box, written evidence, a reason, a configured amount, and a
  sensor reading at report time that showed **Available**. If the sensor showed Full, Sensor error or Offline, the penalty is
  refused (dismiss instead). Development uses 10 points while the setting is empty; production refuses until it is set.
- Real students report physical stations only; simulated students report simulated stations only. Production hides and
  refuses simulated reports, readings and stations.

## Database (migration 004, additive)
`compartments`: `empty_distance_cm`, `full_distance_cm`, `fill_pct`, `distance_cm`, `sensor_error`. New table `bin_readings`
(14 days, pruned by `tools/housekeeping.php`). `alerts` (the reports): `reference`, `station_id`, `is_simulated`,
`pending_key` (UNIQUE: one pending report per student and compartment), `sensor_status`, `sensor_fill_pct`,
`sensor_reading_at`, `reviewed_by`, `reviewed_at`, `review_note`, `evidence`, `penalty_ledger_id`. Existing open alerts
become pending reports (`FR-L000001`...). Settings `fill_full_percent` 90, `fill_release_percent` 80.

## Deploy (Docker)
```powershell
powershell -ExecutionPolicy Bypass -File tools\backup.ps1       # backup first
powershell -ExecutionPolicy Bypass -File tools\migrate.ps1      # applies 004 (the site shows maintenance until then)
docker compose exec web php tools/device.php seed-sim           # development PC only: gives SIM-01 its simulated calibration
```
Then calibrate every physical compartment on Stations and devices (measured values). No rebuild is needed.

## Rollback
Code only: check out the Phase 3 commit. Phase 3 code accepts the newer schema and ignores the new columns and table. The
reverted code treats open reports as blocking the bin again (the Phase 3 rule).

## Tests
`bash tests/phase4.sh run` (acceptance), plus the regression suites `tests/phase1.sh`, `phase2.sh`, `phase3.sh`,
`rollback.sh` and `scheduler.sh`.
