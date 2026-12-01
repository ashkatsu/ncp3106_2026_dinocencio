# SegBin hardware integration (Phase 3 device API)

Audience: the hardware/firmware team (ESP32 bin controller, camera kiosk) and whoever installs a bin.
Status: the **server side** described here is implemented and tested in software (`tests/phase3.sh`). **No physical ESP32,
RFID reader, servo, sensor, camera kiosk or Roboflow detection has been connected or tested.** A starter ESP32 firmware (network,
signing, heartbeat; all hardware disabled) is in `firmware/`, setup in `docs/ESP32_SETUP.md`. Values marked *decision needed* are
open questions for the hardware team (section 13).

> History: before Phase 3 the ESP32 was meant to call `bin_api.php` with one shared key (`BIN_KEY`) and send `tap` / `deposit`.
> That design let anyone with the key pay points to any account and was removed in Phase 1. Those calls now answer **HTTP 410**.
> Use only `device_api.php`, described below.

## 1. Pieces and responsibilities
| Piece | Talks to | Responsible for |
|---|---|---|
| **Server** (`device_api.php`, PHP + MariaDB) | everything | identity of every device, the disposal session state machine, timeouts, the command queue, availability rules, verification rules, points (ledger), evidence |
| **Bin controller** (ESP32, device type `bin_controller`) | server | RFID reading, compartment availability reports, executing open/close commands safely, lid position and deposit sensor events, heartbeat, local safety timeouts |
| **Camera kiosk** (device type `camera_kiosk`) | server | showing the camera; from Phase 5 the *server* runs the inference on its frames. A device can never decide the category itself |

One **station** = one physical bin = one bin controller + (optionally) one camera kiosk, with three compartments
`bio` (biodegradable), `non` (non-biodegradable), `rec` (recyclable). The server, never the device, decides which compartment
opens, when, and whether points are paid.

## 2. Provisioning a device
All on the **server console** (credentials are never shown in the website and never reach a browser):
```powershell
docker compose exec web php tools/device.php keygen                 # ONCE per installation -> put DEVICE_CRED_KEY=... into .env
docker compose up -d                                                # so web + scheduler see the key (XAMPP: .env is read directly)
docker compose exec web php tools/device.php station-add ST-01 "Lobby bin" --location="Ground floor"
docker compose exec web php tools/device.php add ST-01 bin_controller "Lobby ESP32" --uid=esp32-lobby-01
docker compose exec web php tools/device.php add ST-01 camera_kiosk  "Lobby kiosk" --uid=kiosk-lobby-01
docker compose exec -T web php tools/device.php issue esp32-lobby-01    # prints the 64-hex credential ONCE
#   -> store it in the ESP32 (NVS / secure storage, or a config file that is NOT in Git); never in code that is committed
docker compose exec web php tools/device.php enable esp32-lobby-01
docker compose exec web php tools/device.php list
```
- New devices start **disabled**. A device without a credential cannot be enabled.
- **Rotate** (`rotate <uid>`): new credential, the old one stops working immediately. **Disable**: temporary stop, credential
  kept. **Revoke** (lost or stolen device): immediate and final for that credential; to use the device again: `rotate`, install,
  `enable`. Disable / enable / revoke are also buttons in the admin page **Stations and devices** (`stations.php`).
- Each device has its own credential. The camera kiosk's credential is separate from the ESP32's. Simulated devices
  (ids `sim-...`, simulated stations `SIM-...`) are separate identities and are refused in production.
- The server stores **no** credential: it derives it from `DEVICE_CRED_KEY` + device id + version + a random salt. Keep
  `DEVICE_CRED_KEY` secret; changing it invalidates every credential (rotate them all). Back it up with `.env`, privately.
- Servo/pin mapping per compartment is **not** set by the server (column `servo_channel` is empty until the hardware team
  confirms it). The command says which *compartment*; the firmware maps it to its servo.

## 3. Request format and signing
Every request: `POST /device_api.php`, header `Content-Type: application/json`, JSON body with `"op"`, plus four headers:

| Header | Value |
|---|---|
| `X-Segbin-Device` | the device id, e.g. `esp32-lobby-01` |
| `X-Segbin-Timestamp` | current Unix time in seconds (must be within **120 s** of the server clock) |
| `X-Segbin-Nonce` | 16 to 64 characters `[A-Za-z0-9_-]`, random, **never reused** (e.g. 32 hex chars from the ESP32 RNG) |
| `X-Segbin-Signature` | lowercase hex `HMAC-SHA256(credential, canonical)` |

```
canonical = "SEGBIN-HMAC-SHA256" + "\n" + device_id + "\n" + timestamp + "\n" + nonce + "\n" + hex(SHA256(raw body bytes))
```
The HMAC key is the credential **text** (its 64 ASCII characters). Sign the exact bytes you send. Body at most 8 KB.
Shell example (the test suite signs exactly like this):
```bash
BODY='{"op":"heartbeat","firmware":"1.0.0","boot_id":"3f9a12"}'; TS=$(date +%s); N=$(openssl rand -hex 16)
SIG=$(printf 'SEGBIN-HMAC-SHA256\n%s\n%s\n%s\n%s' esp32-lobby-01 $TS $N "$(printf '%s' "$BODY" | openssl dgst -sha256 -r | cut -d' ' -f1)" | openssl dgst -sha256 -hmac "$CRED" -r | cut -d' ' -f1)
curl -H 'Content-Type: application/json' -H "X-Segbin-Device: esp32-lobby-01" -H "X-Segbin-Timestamp: $TS" -H "X-Segbin-Nonce: $N" -H "X-Segbin-Signature: $SIG" --data-binary "$BODY" http://<server>:8080/device_api.php
```
ESP32 (Arduino core, mbedTLS is built in): SHA-256 of the body with `mbedtls_md(MBEDTLS_MD_SHA256)`, then
`mbedtls_md_hmac()` over the canonical string with the credential as key; nonce from `esp_fill_random()`.

**Clock.** Use NTP if the network has it. Otherwise: every response contains `"server_time"`; on `stale_timestamp` (401)
keep `offset = server_time - local_time` and sign again with a new nonce. Never reuse a nonce, also not on retry.

## 4. Responses and error codes
Body: `{"ok": true|false, "code": "...", "message": "...", "server_time": 1764560000, ...}`. Show `message` on the bin's
display if you have one; act on `code` and the HTTP status.

| HTTP | code | Meaning / what the firmware does |
|---|---|---|
| 200 | (op-specific) | done |
| 202 | `verification_not_trusted`, `cancel_pending` | recorded, nothing else to do now |
| 400 | `bad_request`, `unknown_op` | firmware bug: do not retry the same body |
| 401 | `auth_failed` | wrong id/credential/headers. Do not hammer: back off 30 s+ (repeated failures from one address -> 429) |
| 401 | `stale_timestamp` | fix the clock offset from `server_time`, re-sign with a new nonce, retry |
| 403 | `device_disabled`, `device_revoked`, `simulated_device_disabled`, `device_station_mismatch` | stop; show "out of service"; retry every few minutes |
| 403 | `wrong_device_type`, `wrong_station`, `card_inactive`, `account_disabled`, `not_a_student`, `card_not_allowed_here`, `simulated_not_allowed` | refused; show the message |
| 404 | `card_not_registered`, `unknown_session`, `unknown_command` | refused |
| 405 / 413 | `method_not_allowed`, `too_large` | firmware bug |
| 409 | `busy` | another student is using the bin: show "busy, please wait" |
| 409 | `session_active_elsewhere`, `invalid_state`, `session_ended`, `already_classified`, `not_delivered`, `compartment_unavailable`, `ack_conflict` | refused (see the op) |
| 409 | `replayed` | that nonce was already used: new nonce |
| 409 | `event_id_reused` / `in_progress` | event_id used for a different body / still processing: retry later with the SAME body |
| 410 | `command_expired` | the command is no longer valid: **do not execute it**; if a lid is open, close it locally when safe, report the position |
| 422 | `invalid_uid`, `unknown_label`, `low_confidence`, `ambiguous`, `wrong_compartment`, `unknown_source` | refused input |
| 429 | `rate_limited` | slow down (default 240 requests per device per minute; poll about once per second) |
| 501 | `backend_inference_required` | devices cannot submit their own labels |
| 503 | `server_not_configured`, `station_disabled`, `station_fault`, or the text "maintenance" | server side: retry after 30-120 s |
| 500 | `server_error` | retry the same request (same event_id) later; nothing was half-done |

## 5. Operations
`event_id` (8-64 chars `[A-Za-z0-9_.:-]`, unique per event, e.g. `<boot_id>-<counter>`) is **required** for `tap`,
`availability`, `reading`, `verify`, `cancel`, `classify`. A retry of the same event must send the **same body** (same event_id) with a
**new nonce**: the server then returns the stored first answer with `"duplicate":true,"replayed_event":true` and does not run
it twice. `ack` is idempotent by `command_id`; `poll` and `heartbeat` are safe to repeat.

### heartbeat (both types; every 10-30 s and right after boot)
```json
{"op":"heartbeat","firmware":"1.2.0","boot_id":"a1b2c3d4","faults":["ultrasonic_bio_timeout"],
 "compartments":{"bio":{"position":"closed","position_source":"limit_switch"},"non":{"position":"closed","position_source":"limit_switch"},"rec":{"position":"closed","position_source":"limit_switch"}}}
-> {"ok":true,"code":"heartbeat_ok","restart_detected":false,"station":{"code":"ST-01","fault":false},"session":null,"server_time":...}
```
`boot_id`: a new random value at every boot. A different boot_id = restart (section 8). `faults`: short codes of what the
firmware detected (shown to administrators). `compartments`: lid position **from a sensor**, if the bin has one.

### tap (bin controller)
```json
{"op":"tap","event_id":"a1b2c3d4-17","uid":"04:A1:B2:C3"}
-> 200 {"ok":true,"code":"session_started","message":"Hello, Ana. Show your item to the camera.","session":{"session_ref":"DS-7KQ2M9XW3H","state":"AWAITING_DETECTION","category":null}}
-> 200 {"ok":true,"code":"session_active",...}           same student tapped again: nothing new
-> 409 {"ok":false,"code":"busy","message":"The bin is busy with another student. Please wait."}
```
A tap only identifies the student. It never opens a compartment, never pays points and never logs anyone in to the website.

### reading (bin controller; Phase 4: ultrasonic fill level)
```json
{"op":"reading","event_id":"a1b2c3d4-18","source":"ultrasonic",
 "compartments":{"bio":{"distance_cm":[41.2,40.9,41.0]},"non":{"distance_cm":12.5},"rec":{"error":"echo_timeout"}}}
-> {"ok":true,"code":"reading_recorded","compartments":{"bio":{"status":"available","fill_pct":57},"non":{"status":"full","fill_pct":96},
     "rec":{"status":"fault","fill_pct":null,"error":"sensor:echo_timeout"}}}
```
Send the **raw distance** from the sensor to the waste, in centimetres: one number or up to 10 samples (recommended: 3-5
pings, a few ms apart). If the sensor gives no echo, send `{"error":"<short code>"}` for that compartment. The firmware does
**not** decide full / available: the server does, with the calibration and thresholds set by an administrator:
- fill % = (empty distance - median distance) / (empty distance - full distance). `empty` / `full` distances are per
  compartment, measured on the real bin and entered on Stations and devices. **Not calibrated = Sensor error** (never guessed).
- invalid samples (<= 0 cm or more than 25 % beyond the empty depth) are ignored; if half or more are invalid: Sensor error.
- Full at `fill_full_percent` (default 90); a Full compartment becomes Available only below `fill_release_percent`
  (default 80), so emptying must be confirmed by a valid reading. Both are settings (Points and penalties > Points settings).
- Offline: no reading for `availability_max_age_seconds` (default 300). Send readings every 30-60 s and right after a
  deposit, always with a new `event_id`.
Physical stations: source must be `ultrasonic`. The older `availability` op (sending a status directly) is refused for physical
stations (`use_reading`); it remains only for simulated stations in scripted tests.
**Fail closed:** a compartment that is Full, Sensor error, Offline (never read / stale), disabled, or while any lid is reported
open or another command is pending, is NOT opened; the session is REJECTED with `compartment_unavailable`. A student's full-bin
report does **not** block or unblock a compartment (Phase 4); an administrator reviews it.

### poll (bin controller; about once per second while a session runs, every few seconds otherwise)
```json
{"op":"poll"}
-> {"ok":true,"code":"commands","commands":[{"command_id":"C3f0e...","action":"open","compartment":"rec","servo_channel":null,
     "session_ref":"DS-7KQ2M9XW3H","expires_in_ms":18750,"delivery":1}],"session":{...}}
```
`action`: `open` / `close` (one compartment) or `recover` (compartment `null` = close every compartment where it is safe).
The same command is delivered again on every poll until it is acknowledged or expires (`delivery` counts). **Execute a
command_id at most once** (remember the last ~16 command_ids); on a repeated delivery only re-send the acknowledgement.
Never execute a command after `expires_in_ms` has elapsed since you received it.

### ack (bin controller)
```json
{"op":"ack","command_id":"C3f0e...","result":"done","position":"open","position_source":"limit_switch","detail":""}
-> {"ok":true,"code":"ack_recorded","session":{"session_ref":"...","state":"AWAITING_DEPOSIT","category":"rec"}}
```
- `result`: `done` (the actuator did what was asked) or `failed` (it could not / refused, e.g. obstruction).
- `position` + `position_source`: what a **lid sensor** reports (`limit_switch`, `hall_sensor`, `reed_switch`, `lid_sensor`).
  Without a sensor send `"position":"unknown","position_source":""`. **An acknowledgement alone is never treated as proof that a
  lid is closed.** A close acknowledged without lid evidence puts the session into NEEDS_REVIEW (station blocked until checked).
- Repeating the same ack is harmless (`duplicate_ack`). A *different* answer for the same command is a conflict -> NEEDS_REVIEW.

### verify (bin controller): an item was deposited
```json
{"op":"verify","event_id":"a1b2c3d4-21","session_ref":"DS-7KQ2M9XW3H","compartment":"rec","source":"ir_break_beam"}
-> 202 {"ok":true,"code":"verification_not_trusted","message":"Recorded as evidence only..."}       (today, for every physical sensor)
-> 200 {"ok":true,"code":"deposit_verified","command_id":"C...","session":{"state":"CLOSE_REQUESTED",...}}   (trusted source)
```
Only accepted for the station's own session in `AWAITING_DEPOSIT`, for the compartment that was opened. A second deposit event
in the same session is ignored (`already_verified`, one item per session) and flagged. `source` names the sensor:
`ir_break_beam`, `load_cell`, `weight_sensor`, `lid_sensor`, `camera`. See section 10 for which sources pay points.

### cancel (bin controller: the student pressed cancel)
```json
{"op":"cancel","event_id":"a1b2c3d4-22","session_ref":"DS-7KQ2M9XW3H"}
```
Before classification: CANCELLED. Before the open command was fetched: CANCELLED. While opening: `cancel_pending` (202), closed
right after. While waiting for the deposit: a close command is queued.

### classify (camera kiosk) - development only
`{"op":"classify","event_id":"...","session_ref":"...","label":"Plastic bottle","confidence":0.93,"candidates":[...],"source":"simulated"}`
accepted ONLY for simulated devices / stations / sessions in development mode. Any other request answers
`501 backend_inference_required`: in production the label comes from the server's own inference (Phase 5, function
`disposal_classify_backend()`), never from text a browser or device sends. The server maps labels to categories itself (the
item list in `items.php`/`config.php` and the class names `biodegradable`, `non-biodegradable`, `recyclable`); unknown,
low-confidence (< `classify_min_confidence`, default 60 %) and ambiguous results (a different category within 15 points) are
refused; after `classify_max_attempts` (3) refusals the session is REJECTED. One accepted item per session.
Phase 5: the camera kiosk does not use this op. It is a paired browser screen (`kiosk.php`) that sends frames to `kiosk_api.php`; the server runs the model and calls `disposal_classify_backend()` after 3 stable single-item frames (`docs/PHASE5_AI_KIOSK.md`).

## 6. RFID UID rules
- Normalisation (server side, `normalize_uid()`): upper-case; spaces, `:` and `-` removed; then 4 to 32 letters/digits, else
  `invalid_uid`. `04:a1:b2:c3`, `04-A1-B2-C3` and `04A1B2C3` are the same card.
- No conversion between decimal and hex, no assumption of 10 digits. Existing 10-digit cards stay valid. **The firmware must
  send the UID in the same representation the administrator registered** (*decision needed*: hex as printed by the reader
  library is recommended; register every card by tapping it once and copying what the firmware prints).
- Collision prevention: `cards.rfid` and `users.rfid` are UNIQUE after normalisation, so two cards can never map to the same
  account; a UID that normalises to an existing one cannot be registered. The range `90000000...` is reserved for simulated cards
  and refused for real cards; simulated cards only work at simulated stations and real cards only at physical stations.
- Unknown UIDs are logged only as a hash.

## 7. Session state machine
```mermaid
stateDiagram-v2
  [*] --> RFID_VALIDATED: valid tap (idle station)
  RFID_VALIDATED --> AWAITING_DETECTION
  AWAITING_DETECTION --> ITEM_CLASSIFIED: accepted classification
  AWAITING_DETECTION --> REJECTED: 3 refused classifications
  AWAITING_DETECTION --> EXPIRED: detect timeout
  AWAITING_DETECTION --> CANCELLED: cancel
  AWAITING_DETECTION --> FAILED: bin restarted
  ITEM_CLASSIFIED --> CHECKING_AVAILABILITY
  CHECKING_AVAILABILITY --> OPEN_REQUESTED: available (open command queued)
  CHECKING_AVAILABILITY --> REJECTED: not available
  OPEN_REQUESTED --> AWAITING_DEPOSIT: ack done
  OPEN_REQUESTED --> CANCELLED: cancel before delivery
  OPEN_REQUESTED --> FAILED: never delivered / failed with lid closed / restart before delivery
  OPEN_REQUESTED --> NEEDS_REVIEW: delivered, no ack / failed, lid unknown / conflict / restart
  AWAITING_DEPOSIT --> CLOSE_REQUESTED: verified deposit / deposit timeout / cancel
  AWAITING_DEPOSIT --> FAILED: restart, lid confirmed closed
  AWAITING_DEPOSIT --> NEEDS_REVIEW: restart, lid unknown
  CLOSE_REQUESTED --> FINALIZING: ack done + lid sensor closed
  CLOSE_REQUESTED --> NEEDS_REVIEW: close failed / no lid evidence / timeout / restart, lid unknown
  FINALIZING --> COMPLETED: trusted verification (points)
  FINALIZING --> EXPIRED: no trusted verification (0 points)
  FINALIZING --> CANCELLED: cancelled by the student
  NEEDS_REVIEW --> FINALIZING: administrator inspected, trusted verification exists
  NEEDS_REVIEW --> FAILED: administrator inspected, no award
  COMPLETED --> [*]
```
IDLE = no active session. Every state except COMPLETED / REJECTED / CANCELLED / EXPIRED / FAILED holds the station, NEEDS_REVIEW
included: a station is never handed to the next student while a lid may be open. Timeouts (seconds, admin settings):
`disposal_detect_seconds` 60, `disposal_open_seconds` 20, `disposal_deposit_seconds` 30, `disposal_close_seconds` 20. They are
enforced by the scheduler (every 15 s) **and** at the start of every request for that station, so they survive a server restart.
Every transition, tap, classification, availability decision, command, acknowledgement, sensor/verification event, fault, flag
and review is stored in the append-only `disposal_events` table (admin page: Stations and devices > session).

## 8. Bin controller flow, retries and safety (firmware rules)
```mermaid
sequenceDiagram
  participant S as Student
  participant E as ESP32
  participant API as Server
  S->>E: taps card
  E->>API: tap (event_id)
  API-->>E: session_started DS-...
  Note over API: Phase 5: server classifies the item from the kiosk camera
  loop about every 1 s
    E->>API: poll
  end
  API-->>E: command open rec (C...)
  E->>E: obstruction check, open lid, start LOCAL deposit timer
  E->>API: ack done, lid sensor = open
  S->>E: drops the item
  E->>API: verify (deposit sensor, event_id)
  E->>API: poll
  API-->>E: command close rec
  E->>E: obstruction check, close lid
  E->>API: ack done, lid sensor = closed
  API-->>E: COMPLETED (+points only with trusted verification)
```
1. **At most one lid open at a time.** Refuse an `open` while another lid is open (ack `failed`).
2. **Duplicates:** keep the last ~16 command_ids; never execute one twice; re-send the acknowledgement instead.
3. **Expiry:** do not start a command after its `expires_in_ms` has elapsed since you received it.
4. **Local safety timeout:** after opening, close the lid by yourself after the deposit time (30 s) + a margin (e.g. 45 s
   total), even with no network, **but only if the obstruction check passes**. Report the resulting position in the next
   heartbeat and acknowledge the pending close (or let the server time it out).
5. **Obstruction:** never force a lid closed onto an obstruction (hand, item). Stop, retry a limited number of times, then ack
   `failed` and report a fault; the server blocks the station for an administrator (NEEDS_REVIEW). *Decision needed: how the
   obstruction is detected (servo current, IR beam across the opening, lid limit switch timeout).*
6. **Network loss:** keep a closed bin closed; finish or abort the current physical action safely; retry requests with
   exponential back-off (1, 2, 4 ... 30 s) using the **same** event_id and a new nonce. The server times the session out on its
   side; nothing is paid without the verification and the confirmed close.
7. **Restart:** on every boot create a new `boot_id`, drive every lid to the safe closed position (with the obstruction check),
   then send a heartbeat with the lid positions. The server supersedes every command issued before the restart, ends the session
   safely if the lids are confirmed closed, or blocks the station for review if it cannot know.
8. **Recover command:** `recover` = close every lid that is open, when safe; ack with the resulting positions.
9. Heartbeat every 10-30 s; poll about every second during a session.

## 9. Failure handling summary (server side)
| Situation | Result |
|---|---|
| Invalid / unknown / inactive card, disabled student, admin card | refused, logged, no session |
| Second student while busy | `busy`; same student again: the running session |
| Classification timeout / invalid label | EXPIRED / REJECTED after 3 attempts; nothing opened |
| Compartment not available | REJECTED, nothing opened |
| Open command never fetched (device offline) | FAILED (safe: nothing moved) |
| Open fetched, no acknowledgement | NEEDS_REVIEW + a safe-close request queued |
| Open failed, lid sensor closed / unknown | FAILED / NEEDS_REVIEW |
| No deposit verification in time | close requested, then EXPIRED, 0 points |
| Close failed, no lid evidence, or not confirmed in time | NEEDS_REVIEW + station fault |
| Duplicate / out-of-order / late events | ignored or refused, recorded; never a second command, never a second payment |
| Server restart | nothing in memory; sessions, deadlines and commands continue from the database |
| ESP32 restart | see section 8.7 |
Hardware faults never pay points and never cause a penalty. A failed or abandoned session is not, by itself, cheating.

## 10. Deposit verification: what pays points
Points are paid **exactly once** (ledger reference `earn:session:<DS-ref>`, one deposit row per session, row locks) and only when
ALL of these hold: valid card and active student; accepted classification; compartment available; open acknowledged; a
**trusted** deposit verification for that session and compartment; close acknowledged **with lid sensor evidence "closed"**.
- **Trusted sources today: none for physical stations** (`PHYSICAL_VERIFICATION_TRUSTED` in `lib/disposal.php` is empty).
  Physical verification events are stored as evidence (`verification_not_trusted`), so **real students cannot earn points from
  the bin yet**. Additionally `VERIFIED_DISPOSAL_ENABLED` (lib/ledger.php) stays `false` until the hardware is tested.
- Never accepted as proof on their own: camera classification, the object disappearing from the camera, an ultrasonic level
  change, or a servo acknowledgement.
- `simulated` verification exists only for simulated devices, stations and sessions in development mode; it is refused for a
  physical session (403 + flag) and never reaches a real account.
- *Decision needed (required before Phase 4/7):* the physical verification sensor (for example an IR break-beam across the
  compartment throat plus a lid switch, or a load cell), how it is debounced, how it rejects a hand reaching in, and the test
  protocol. When it is implemented **and tested**, add its source name to `PHYSICAL_VERIFICATION_TRUSTED` and switch
  `VERIFIED_DISPOSAL_ENABLED` on (both are code changes that go through review).

## 11. Local network and security limitations
- **Prefer HTTPS.** The ESP32 supports TLS (`WiFiClientSecure`; pin the server certificate). The Docker setup serves plain
  HTTP on port 8080; TLS needs a reverse proxy with a certificate (*decision needed*).
- **Prototype over plain HTTP is acceptable only on an isolated network** (a dedicated Wi-Fi/VLAN with only the server, the
  bins and the kiosk; client isolation on; no port forwarding; never on the public internet). What the signing protects even
  over HTTP: nobody can forge or replay a device request or change its body without the credential (HMAC + nonce + timestamp).
  What it does NOT protect over HTTP: anyone on that network can **read** requests and responses (card UIDs, session
  references, first names shown on the display), and can delay or drop them (the server then times out safely). The credential
  itself is never sent.
- The device credential lives on the ESP32: anyone with physical access to an unprotected ESP32 can read it. Enable flash
  encryption / NVS encryption if possible; revoke immediately if a device is lost.
- The inference server (port 9001) has no login and stays bound to `127.0.0.1`. The database is not exposed.
- Rate limits: 240 requests per device per minute (`DEVICE_RATE_PER_MINUTE`), failed authentications throttled per address.

## 12. Simulator (development PC only)
`docker compose exec web php tools/device.php seed-sim` creates the simulated station `SIM-01` with `sim-esp32-01` and
`sim-kiosk-01`. As an administrator open **Bin simulator** (`bin.php`): it plays the simulated ESP32 and kiosk step by step
(tap, availability, classify, poll, ack with or without lid evidence, deposit, duplicate events, cancel, deadline now, restart)
or runs a complete successful disposal. It uses the same server functions and rules as `device_api.php`, holds no credential,
cannot use physical stations or real cards, and does not exist in production. Signed test requests from a PC: `rotate
sim-esp32-01` prints a credential for the simulated device.

## 13. Decisions needed from the hardware team before Phase 4
1. **Physical deposit verification sensor** (section 10) and its test protocol: required before any real points.
2. **Lid position sensor** per compartment (limit/reed/hall switch). Without it every close ends in NEEDS_REVIEW.
3. **Obstruction detection** and the local safety timeout value.
4. **Servo / pin mapping** per compartment (then set `servo_channel`), and servo power/brown-out behaviour at boot.
5. **RFID reader model and UID output format** (hex vs decimal, byte order), so cards are registered in the same format.
6. **Ultrasonic sensors** (Phase 4 server side done): sensor model and mounting, measured empty / full distance per compartment (enter on Stations and devices), report interval, behaviour with the lid open.
7. **Network**: isolated Wi-Fi/VLAN, fixed server address, NTP availability, TLS (certificate) or documented HTTP exception.
8. **Firmware storage of the credential** (NVS, flash encryption) and how a replacement ESP32 is provisioned.
9. **Display/LED/buzzer** feedback per response code (busy, unavailable, out of service, completed +points).
10. Camera kiosk hardware (a PC/tablet with a browser and the Iriun phone camera). Pairing is implemented in Phase 5: an administrator pairs the kiosk screen with its station's `camera_kiosk` device on `kiosk.php` (`docs/PHASE5_AI_KIOSK.md`). Still open: the kiosk PC itself, its mounting/lighting, and HTTPS if the kiosk is not the server PC (browsers allow the camera only on localhost or HTTPS).
