// SegBin hardware layer: PLACEHOLDERS (see hardware.h).
//
// How to bring a feature up in Phase 7, one at a time:
//   1. confirm the part, its wiring and its GPIO pins; put the pins in config.h and set HW_<FEATURE>_ENABLED 1;
//   2. write the driver in the marked TODO block below and set its k<Feature>Driver constant to true;
//   3. test it on the bench (docs/ESP32_SETUP.md) before connecting it to a real station.
// Until step 2 the feature reports a fault ("<feature>_driver_missing") and behaves as "not configured".
#include "hardware.h"
#include "segbin_config.h"

const char* const HW_CATS[HW_CAT_COUNT] = {"bio", "non", "rec"};

// Set to true only when the real driver code below has been written AND tested.
static const bool kRfidDriver = false;
static const bool kServoDriver = false;
static const bool kLidSensorDriver = false;
static const bool kObstructionDriver = false;
static const bool kUltrasonicDriver = false;
static const bool kDepositDriver = false;

static const int kServoPins[HW_CAT_COUNT] = {HW_SERVO_PIN_BIO, HW_SERVO_PIN_NON, HW_SERVO_PIN_REC};
static const int kLidPins[HW_CAT_COUNT] = {HW_LID_PIN_BIO, HW_LID_PIN_NON, HW_LID_PIN_REC};
static const int kTrigPins[HW_CAT_COUNT] = {HW_US_TRIG_PIN_BIO, HW_US_TRIG_PIN_NON, HW_US_TRIG_PIN_REC};
static const int kEchoPins[HW_CAT_COUNT] = {HW_US_ECHO_PIN_BIO, HW_US_ECHO_PIN_NON, HW_US_ECHO_PIN_REC};
static const int kDepositPins[HW_CAT_COUNT] = {HW_DEPOSIT_PIN_BIO, HW_DEPOSIT_PIN_NON, HW_DEPOSIT_PIN_REC};

static bool s_rfid = false, s_servo = false, s_lid = false, s_obstruction = false, s_us = false, s_deposit = false;
static const char* s_faults[8];
static int s_faultCount = 0;

static void add_fault(const char* f) { if (s_faultCount < 8) s_faults[s_faultCount++] = f; }
static bool pins_set(const int* pins, int n) { for (int i = 0; i < n; i++) if (pins[i] < 0) return false; return true; }

// enabled + pins + driver -> ready; otherwise record why not
static bool feature(bool enabled, bool pinsOk, bool driver, const char* pinsFault, const char* driverFault) {
  if (!enabled) return false;
  if (!pinsOk) { add_fault(pinsFault); return false; }
  if (!driver) { add_fault(driverFault); return false; }
  return true;
}

int hw_cat_index(const char* code) {
  if (!code) return -1;
  for (int i = 0; i < HW_CAT_COUNT; i++) if (strcmp(code, HW_CATS[i]) == 0) return i;
  return -1;
}

const char* lid_pos_name(LidPos p) { return p == LidPos::Open ? "open" : p == LidPos::Closed ? "closed" : "unknown"; }

void hw_begin() {
  s_faultCount = 0;
  s_rfid = feature(HW_RFID_ENABLED, HW_RFID_PIN_SS >= 0 && HW_RFID_PIN_RST >= 0, kRfidDriver, "rfid_pins_unset", "rfid_driver_missing");
  s_servo = feature(HW_SERVOS_ENABLED, pins_set(kServoPins, HW_CAT_COUNT) && HW_SERVO_OPEN_DEG >= 0 && HW_SERVO_CLOSED_DEG >= 0,
                    kServoDriver, "servo_config_unset", "servo_driver_missing");
  s_lid = feature(HW_LID_SENSOR_ENABLED, pins_set(kLidPins, HW_CAT_COUNT) && HW_LID_CLOSED_LEVEL >= 0, kLidSensorDriver,
                  "lid_sensor_config_unset", "lid_sensor_driver_missing");
  s_obstruction = feature(HW_OBSTRUCTION_ENABLED, true, kObstructionDriver, "obstruction_config_unset", "obstruction_driver_missing");
  s_us = feature(HW_ULTRASONIC_ENABLED, pins_set(kTrigPins, HW_CAT_COUNT) && pins_set(kEchoPins, HW_CAT_COUNT), kUltrasonicDriver,
                 "ultrasonic_pins_unset", "ultrasonic_driver_missing");
  s_deposit = feature(HW_DEPOSIT_SENSOR_ENABLED, pins_set(kDepositPins, HW_CAT_COUNT), kDepositDriver, "deposit_pins_unset",
                      "deposit_driver_missing");
  if (!s_rfid && !s_servo && !s_lid && !s_us && !s_deposit) add_fault("hardware_not_configured");

  // TODO(Phase 7): initialise each READY feature here (SPI + RFID reader, servo PWM, input pins with pull-ups, trigger pins).
  // Servo power/brown-out at boot must be checked on the real bin before any servo is attached.
}

int hw_faults(const char** out, int max) {
  int n = s_faultCount < max ? s_faultCount : max;
  for (int i = 0; i < n; i++) out[i] = s_faults[i];
  return n;
}

// ---------- RFID ----------
bool hw_rfid_read(char* uid, size_t len) {
  if (!s_rfid || !uid || len == 0) return false;
  // TODO(Phase 7): read the reader; on a NEW card write its UID (e.g. "04:A1:B2:C3", the format the cards are registered
  // in) into uid and return true. Debounce: the same card held on the reader must not produce repeated taps.
  return false;
}

// ---------- lids ----------
bool hw_actuators_ready() { return s_servo; }

HwResult hw_lid_open(int cat) {
  if (!s_servo || cat < 0 || cat >= HW_CAT_COUNT) return HwResult::NotConfigured;
  // TODO(Phase 7): drive servo kServoPins[cat] to HW_SERVO_OPEN_DEG; return Failed if it cannot move (stall, timeout).
  return HwResult::NotConfigured;
}

HwResult hw_lid_close(int cat) {
  if (!s_servo || cat < 0 || cat >= HW_CAT_COUNT) return HwResult::NotConfigured;
  // TODO(Phase 7): drive servo kServoPins[cat] to HW_SERVO_CLOSED_DEG; stop and return Failed on an obstruction.
  return HwResult::NotConfigured;
}

bool hw_lid_sensor_ready() { return s_lid; }

LidPos hw_lid_position(int cat) {
  if (!s_lid || cat < 0 || cat >= HW_CAT_COUNT) return LidPos::Unknown;
  // TODO(Phase 7): debounced read of kLidPins[cat]; Closed only when the level equals HW_LID_CLOSED_LEVEL, Open otherwise.
  return LidPos::Unknown;
}

const char* hw_lid_position_source() { return s_lid ? HW_LID_SOURCE : ""; }

bool hw_obstruction_clear(int cat) {
  if (!s_obstruction || cat < 0 || cat >= HW_CAT_COUNT) return false;   // cannot check -> not clear
  // TODO(Phase 7): return true only when the chosen obstruction check says the opening is free.
  return false;
}

// ---------- ultrasonic ----------
bool hw_ultrasonic_ready() { return s_us; }

int hw_ultrasonic_sample(int cat, float* out, int max, const char** err) {
  *err = "not_configured";
  if (!s_us || cat < 0 || cat >= HW_CAT_COUNT || !out || max <= 0) return 0;
  // TODO(Phase 7): take HW_US_SAMPLES pings a few ms apart on kTrigPins[cat]/kEchoPins[cat]; write raw distances in cm
  // to out and return the count; on no echo set *err = "echo_timeout" and return 0. Never convert to full/available here.
  *err = "driver_missing";
  return 0;
}

// ---------- deposit sensor ----------
bool hw_deposit_sensor_ready() { return s_deposit; }

bool hw_deposit_detected(int cat) {
  if (!s_deposit || cat < 0 || cat >= HW_CAT_COUNT) return false;
  // TODO(Phase 7): debounced detection on kDepositPins[cat]; must reject a hand reaching in (protocol not decided).
  return false;
}

const char* hw_deposit_source() { return HW_DEPOSIT_SOURCE; }

// ---------- feedback ----------
void hw_show(const char* code, const char* message) {
  // TODO(Phase 7): display / LED / buzzer per response code (not decided).
  Serial.printf("[show] %s: %s\n", code ? code : "", message ? message : "");
}
