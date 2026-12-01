# ESP32 setup: from a new board to "online" on the website

Audience: a team member setting up the bin controller for the first time. No ESP32 experience needed.
What you get at the end: the ESP32 is on Wi-Fi, signs its requests with its own credential, and shows as **online** on the
admin page **Stations and devices**. It does **not** read cards, move lids or measure fill levels yet: all hardware is
disabled until the hardware specifications at the end of this guide are confirmed (Phase 7).

Background (read later): API contract `docs/HARDWARE_INTEGRATION.md`; file descriptions `firmware/README.md`.

---

## 1. What you need
- An ESP32 development board and a USB cable **that carries data** (some cables only charge).
- The server PC with SegBin running (`docker compose up -d`, see `SETUP.md`). You need access to its console.
- A 2.4 GHz Wi-Fi network that both the ESP32 and the server PC are on (ESP32 boards cannot use 5 GHz).
  For anything beyond a bench test, use an isolated network (`docs/HARDWARE_INTEGRATION.md` section 11).

## 2. Install the Arduino IDE and the ESP32 board package
1. Install **Arduino IDE 2** from arduino.cc/en/software and start it.
2. **File > Preferences**. In **Additional boards manager URLs** paste:
   `https://espressif.github.io/arduino-esp32/package_esp32_index.json` and click **OK**.
3. **Tools > Board > Boards Manager**. Search `esp32` and install **esp32 by Espressif Systems** (compiled with 3.3.12).
   Do *not* use "Arduino ESP32 Boards" (that one is for Arduino-branded boards).
4. **Tools > Manage Libraries**. Search `ArduinoJson` and install **ArduinoJson by Benoit Blanchon**, version 7.x.
5. Plug the ESP32 in. If no new port appears under **Tools > Port**, install the USB driver for the chip printed next to
   the USB connector on your board (usually **CP210x** from Silicon Labs, or **CH340** from WCH) and re-plug.

## 3. Register the ESP32 on the server (server console)
Credentials are created only on the server console, never on the website. Open PowerShell in the project folder.

1. **Once per installation** (skip if `.env` already has `DEVICE_CRED_KEY`):
   ```powershell
   docker compose exec web php tools/device.php keygen
   ```
   Copy the printed `DEVICE_CRED_KEY=...` line into `.env`, then `docker compose up -d`.
2. Create the station (one physical bin) and the ESP32 device. Pick your own names; examples:
   ```powershell
   docker compose exec web php tools/device.php station-add ST-01 "Lobby bin" --location="Ground floor"
   docker compose exec web php tools/device.php add ST-01 bin_controller "Lobby ESP32" --uid=esp32-lobby-01
   ```
3. Issue its credential. It is printed **once**: keep the window open until step 5.2.
   ```powershell
   docker compose exec -T web php tools/device.php issue esp32-lobby-01
   ```
   Lost it? `docker compose exec -T web php tools/device.php rotate esp32-lobby-01` prints a new one (the old one stops working).
4. Leave the device **disabled** for now; you enable it in step 7.

## 4. Find the server address
The ESP32 cannot use `localhost` (that would be the ESP32 itself).
1. On the server PC run `ipconfig` and note the **IPv4 Address** of the Wi-Fi/Ethernet adapter on the same network,
   e.g. `192.168.1.20`.
2. From a phone on the same Wi-Fi, open `http://192.168.1.20:8080/device_api.php`. You should see a short JSON text with
   `"method_not_allowed"`. That means the ESP32 will reach it too.
   Nothing loads? Allow inbound TCP port 8080 for **Private** networks in Windows Defender Firewall, and check the PC is on
   the same network.
3. Give the server PC a fixed address (DHCP reservation in the router) so the ESP32 configuration stays valid.

## 5. Configure the firmware
1. In Arduino IDE: **File > Open** `firmware/segbin_esp32/segbin_esp32.ino`. The other files open as tabs.
2. In the folder `firmware/segbin_esp32/`, copy `config.example.h` to **`config.h`** (same folder). Open `config.h` and set:
   | Setting | Value |
   |---|---|
   | `SEGBIN_CONFIG_IS_EXAMPLE` | `0` |
   | `WIFI_SSID`, `WIFI_PASSWORD` | your 2.4 GHz network |
   | `SEGBIN_SERVER_URL` | `http://192.168.1.20:8080/device_api.php` (your address from step 4) |
   | `SEGBIN_DEVICE_ID` | `esp32-lobby-01` (the `--uid` from step 3.2) |
   | `SEGBIN_DEVICE_CREDENTIAL` | the 64 characters from step 3.3 |
   Leave every `HW_...` setting as it is (disabled, pins `-1`).
3. `config.h` is git-ignored. Check with `git status`: it must **not** be listed. Never commit, paste or screenshot it.

## 6. Upload
1. **Tools > Board > esp32 > ESP32 Dev Module** (or your exact board if it is listed), **Tools > Port** = the ESP32 port.
2. Click **Verify** (check mark). It must end with "Sketch uses ... bytes". The warning `config.h not found` means step 5.2
   was not done in the right folder.
3. Click **Upload** (arrow). If it stops at `Connecting....`, hold the board's **BOOT** button until uploading starts.
4. **Tools > Serial Monitor**, set **115200 baud**. Press the board's **EN/RST** button. You should see:
   ```
   SegBin bin controller 0.1.0-starter, boot_id 3f9a12c4d5e6f708
   [hw] hardware_not_configured
   [wifi] connecting to "YourWiFi"
   [wifi] connected, IP 192.168.1.57
   [api] heartbeat -> 403 device_disabled This device is disabled. An administrator must enable it.
   ```
   `403 device_disabled` is correct here: it proves Wi-Fi, clock and signature all work.

## 7. Website integration test
1. Enable the device: console `docker compose exec web php tools/device.php enable esp32-lobby-01`, or log in as
   administrator > **Stations and devices** > the device's **Enable** button.
2. After a disabled answer the ESP32 waits 3 minutes; press **EN/RST** to skip the wait. Serial Monitor:
   `[api] heartbeat -> 200 heartbeat_ok`, then one every 20 s.
3. Refresh **Stations and devices**. The ESP32 row shows:
   - last heartbeat with an **online** label (offline after 60 s without a heartbeat);
   - firmware `0.1.0-starter`;
   - the fault **hardware_not_configured** (expected: no hardware enabled yet).
4. Restart check: press **EN/RST**. A new `boot_id` is printed; the server records `restart_detected` for the station.
5. Disable check: disable the device on the website. Within one heartbeat the Serial Monitor shows `403 device_disabled`
   and about a minute later the row shows offline. Enable it again (step 7.1).
6. Optional wrong-credential check: change one character of `SEGBIN_DEVICE_CREDENTIAL`, upload: `401 auth_failed`
   (it retries about once a minute). Put the correct value back.

Not testable yet (needs Phase 7 hardware): card taps, lid commands, fill-level readings, deposit events. With the
hardware disabled, the bin does not fetch commands and sends no readings, so the server opens nothing (compartments show
Offline) and ends any session safely.

## 8. Troubleshooting
| Serial Monitor shows | Cause / fix |
|---|---|
| `[config] not connecting: ...` | `config.h` missing, `SEGBIN_CONFIG_IS_EXAMPLE` still `1`, a `CHANGE_ME` left, or the credential is not 64 hex characters |
| `[wifi] not connected, retrying` | wrong SSID/password, 5 GHz network, or out of range |
| `heartbeat -> 0 network_error` | wrong server address/port, firewall (step 4.2), or the server is not running |
| `401 auth_failed` | device id or credential wrong, or credential rotated: issue/rotate and update `config.h` |
| `403 device_disabled` / `device_revoked` | enable the device (revoked: `rotate`, update `config.h`, `enable`) |
| `401 stale_timestamp` repeatedly | clock problem; the firmware corrects itself from `server_time` once per request. Check the server PC clock |
| `503 server_not_configured` | `DEVICE_CRED_KEY` missing in `.env` (step 3.1) |
| upload stuck at `Connecting....` | hold **BOOT** while uploading; try another USB cable/port |

## 9. Hardware specifications still needed (before Phase 7)
Nothing below may be guessed; each must be confirmed by the hardware team, then entered in `config.h` and implemented in
`hardware.cpp`.
1. **ESP32 board model** (exact module/dev board) and power supply, including servo power and brown-out behaviour at boot.
2. **RFID reader**: model, interface (SPI / I2C / UART), GPIO pins, and the UID text format the cards are registered in.
3. **Lid servos**: model, GPIO pin per compartment (bio / non / rec), open and closed angles, external power.
4. **Lid position sensor** per compartment (limit / reed / hall switch): GPIO pins, closed level (LOW/HIGH), debounce.
   Without it every close ends in NEEDS_REVIEW.
5. **Obstruction detection** method before closing, and the local safety close time (default 45 s).
6. **Ultrasonic sensors**: model, trigger/echo (or bus) pins per compartment, mounting, measured empty and full distances
   (entered on Stations and devices), behaviour with the lid open.
7. **Deposit verification sensor**: type (IR break-beam, load cell, ...), pins, debounce, how a hand reaching in is
   rejected, and the test protocol. Required before any real points.
8. **Display / LED / buzzer** for student feedback (busy, unavailable, out of service, completed).
9. **Network**: isolated Wi-Fi/VLAN, fixed server address, NTP availability, and HTTPS (certificate) or the documented
   HTTP exception.
10. **Credential storage**: `config.h` in flash for the starter; decide on NVS + flash encryption and how a replacement
    ESP32 is provisioned.
