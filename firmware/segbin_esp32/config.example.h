// SegBin ESP32 bin controller: configuration TEMPLATE.
//
//   1. Copy this file to config.h in the same folder (config.h is git-ignored: it holds secrets).
//   2. In config.h set SEGBIN_CONFIG_IS_EXAMPLE to 0 and fill in every CHANGE_ME value.
//   3. Never commit config.h, never paste the credential into chat, issues or screenshots.
//
// Hardware: every feature is DISABLED (0) and every pin is -1 (not assigned). The GPIO numbers depend on the real wiring,
// which has not been decided yet (docs/ESP32_SETUP.md, "Hardware specifications still needed"). Do not enable a feature
// until its pins are confirmed AND its driver in hardware.cpp has been written and tested.
#pragma once

#define SEGBIN_CONFIG_IS_EXAMPLE 1        // set to 0 in config.h, otherwise the firmware refuses to connect

// ---------- Wi-Fi ----------
#define WIFI_SSID      "CHANGE_ME"
#define WIFI_PASSWORD  "CHANGE_ME"

// ---------- server ----------
// Full URL of device_api.php as seen FROM THE ESP32 (the server PC's LAN address, not "localhost").
// Plain http:// is acceptable only on an isolated network (docs/HARDWARE_INTEGRATION.md section 11).
#define SEGBIN_SERVER_URL  "http://CHANGE_ME:8080/device_api.php"
// Only for https:// URLs: the server's CA certificate in PEM format. Left empty, https:// is refused (no insecure TLS).
#define SEGBIN_SERVER_CA_PEM ""
#define SEGBIN_NTP_SERVER    "pool.ntp.org"   // if the network has no NTP, the clock is taken from the server's server_time

// ---------- device identity (from tools/device.php on the server console) ----------
#define SEGBIN_DEVICE_ID          "CHANGE_ME"   // e.g. esp32-lobby-01 (the --uid given to "device.php add")
#define SEGBIN_DEVICE_CREDENTIAL  "CHANGE_ME"   // the 64-hex value printed ONCE by "device.php issue"

// ---------- timing (milliseconds) ----------
#define SEGBIN_HEARTBEAT_MS     20000   // contract: every 10-30 s
#define SEGBIN_POLL_ACTIVE_MS    1000   // contract: about once per second while a session runs
#define SEGBIN_POLL_IDLE_MS      3000   // every few seconds otherwise
#define SEGBIN_READING_MS       45000   // ultrasonic readings: every 30-60 s
#define SEGBIN_HTTP_TIMEOUT_MS   8000

// =====================================================================================================================
// HARDWARE: all disabled until the hardware specifications are confirmed. -1 = not assigned.
// =====================================================================================================================

// RFID reader (model and interface not decided). Pins below assume an SPI reader; change when the model is chosen.
#define HW_RFID_ENABLED     0
#define HW_RFID_PIN_SS     -1
#define HW_RFID_PIN_RST    -1

// Lid servos, one per compartment (bio / non / rec). Angles are measured on the real lid.
#define HW_SERVOS_ENABLED   0
#define HW_SERVO_PIN_BIO   -1
#define HW_SERVO_PIN_NON   -1
#define HW_SERVO_PIN_REC   -1
#define HW_SERVO_OPEN_DEG  -1
#define HW_SERVO_CLOSED_DEG -1

// Lid position sensors (required: without one every close ends in NEEDS_REVIEW on the server).
// HW_LID_SOURCE must be one the server accepts: limit_switch, hall_sensor, reed_switch, lid_sensor.
#define HW_LID_SENSOR_ENABLED  0
#define HW_LID_PIN_BIO        -1
#define HW_LID_PIN_NON        -1
#define HW_LID_PIN_REC        -1
#define HW_LID_CLOSED_LEVEL   -1      // LOW (0) or HIGH (1) when the lid is closed: depends on the switch wiring
#define HW_LID_SOURCE         "limit_switch"

// Obstruction detection before closing a lid (method not decided: servo current, IR beam, limit-switch timeout ...).
#define HW_OBSTRUCTION_ENABLED 0

// Ultrasonic fill-level sensors (model and mounting not decided). The firmware sends RAW distances; the server decides.
#define HW_ULTRASONIC_ENABLED   0
#define HW_US_TRIG_PIN_BIO     -1
#define HW_US_ECHO_PIN_BIO     -1
#define HW_US_TRIG_PIN_NON     -1
#define HW_US_ECHO_PIN_NON     -1
#define HW_US_TRIG_PIN_REC     -1
#define HW_US_ECHO_PIN_REC     -1
#define HW_US_SAMPLES           3     // contract: 3-5 pings, at most 10

// Deposit verification sensor (not decided). Reported as EVIDENCE only: the server pays no points for any physical source
// until it is tested and added to PHYSICAL_VERIFICATION_TRUSTED (docs/HARDWARE_INTEGRATION.md section 10).
// HW_DEPOSIT_SOURCE: ir_break_beam, load_cell, weight_sensor, lid_sensor or camera.
#define HW_DEPOSIT_SENSOR_ENABLED 0
#define HW_DEPOSIT_PIN_BIO       -1
#define HW_DEPOSIT_PIN_NON       -1
#define HW_DEPOSIT_PIN_REC       -1
#define HW_DEPOSIT_SOURCE        "ir_break_beam"

// Local safety close: after an open, close the lid by itself after this many seconds (deposit time 30 s + margin),
// even without network, but ONLY when the obstruction check passes.
#define HW_LOCAL_CLOSE_SECONDS 45
