# SegBin ESP32 firmware (starter)

Firmware for the **bin controller** (device type `bin_controller`). It talks only to `device_api.php`, using the contract in
[`docs/HARDWARE_INTEGRATION.md`](../docs/HARDWARE_INTEGRATION.md). Step-by-step setup, upload and testing:
[`docs/ESP32_SETUP.md`](../docs/ESP32_SETUP.md).

**Status: starter, before Phase 7.** Wi-Fi, clock, request signing, heartbeat, the command/ack logic, retries and the safety
rules are written. **Every hardware feature is disabled** and every driver in `hardware.cpp` is a placeholder: no GPIO pins are
assigned, nothing is read from a sensor, nothing moves, and no card, closed lid or deposit is ever reported unless a real driver
says so. Not yet run on a physical ESP32.

## Required software
| What | Version this was compiled with | Where |
|---|---|---|
| Arduino IDE 2 (or `arduino-cli`) | IDE 2.x | arduino.cc/en/software |
| Board package **esp32 by Espressif Systems** | 3.3.12 | Boards Manager (URL in `docs/ESP32_SETUP.md`) |
| Library **ArduinoJson** by Benoit Blanchon | 7.4.3 (any 7.x) | Library Manager |

`WiFi`, `WiFiClientSecure`, `HTTPClient` and mbedTLS (SHA-256 / HMAC) come with the board package. No RFID, servo or sensor
library is needed yet; the library for each part is added when the part is chosen (Phase 7).

Compiled with board **ESP32 Dev Module** (`esp32:esp32:esp32`): about 1.04 MB flash (79 %), 51 KB RAM (15 %). Without a
`config.h` it compiles with one intended warning (`config.h not found`) and the device refuses to connect.

## Files (`firmware/segbin_esp32/`)
| File | Purpose |
|---|---|
| `segbin_esp32.ino` | Main program: boot (new `boot_id`, close lids safely), heartbeat, poll + execute + acknowledge commands (at most once each, at most one lid open, expiry), tap / reading / verify events, local safety close. Hardware-dependent steps run only when the hardware layer says the feature is ready. |
| `config.example.h` | Template: Wi-Fi, server URL, device id + credential, timings, and every hardware pin/option (all disabled, pins `-1`). Committed. |
| `config.h` | **Your private copy** of the template with real values. **Git-ignored; never commit it.** |
| `segbin_config.h` | Includes `config.h` if it exists, otherwise the template (so the sketch always compiles). |
| `api_client.h/.cpp` | Wi-Fi, NTP / `server_time` clock, HMAC-SHA256 signing (`X-Segbin-*` headers), JSON responses, back-off on `auth_failed` / `device_disabled` / 429 / 5xx, and an outbox that retries events with the same `event_id` and a new nonce. HTTPS only with a CA certificate (never insecure TLS). |
| `hardware.h/.cpp` | Placeholders for RFID, lid servos, lid sensors, obstruction check, ultrasonic sensors and the deposit sensor, each with a `TODO(Phase 7)` block and a `k<Feature>Driver` flag. Enabled-but-unfinished features are reported to the server as faults. |

## Rules for Phase 7 changes
- Pins go in `config.h` only after the wiring is confirmed. Never guess a GPIO.
- Set a `k<Feature>Driver` flag to `true` only after that driver has been tested on the bench.
- Physical deposit verification is **evidence only** on the server until a sensor is tested and added there
  (`PHYSICAL_VERIFICATION_TRUSTED`); do not change that from the firmware side.
- The web server never serves this folder (`.htaccess`, `firmware/.htaccess`) and the Docker image does not contain it
  (`.dockerignore`).
