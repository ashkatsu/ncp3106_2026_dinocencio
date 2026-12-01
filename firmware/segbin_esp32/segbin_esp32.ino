// SegBin ESP32 bin controller: STARTER firmware (before Phase 7 hardware integration).
//
// What it does today: connects to Wi-Fi, gets the time (NTP or the server's server_time), signs every request with the
// device credential and sends a heartbeat every SEGBIN_HEARTBEAT_MS, so the bin shows "online" on Stations and devices.
// What it does NOT do yet: every hardware feature is disabled until configured (config.h) and implemented (hardware.cpp).
//   - no RFID driver  -> no taps;
//   - no servo driver -> the bin does not fetch commands, so the server ends any session safely as FAILED (nothing moved);
//   - no ultrasonic   -> no readings, the server treats every compartment as Offline and opens nothing (fail closed);
//   - no lid / deposit sensor -> nothing is ever reported as closed or deposited.
// The command, acknowledgement, verification and safety logic below follows docs/HARDWARE_INTEGRATION.md section 8 and
// becomes active by itself once the hardware layer reports a feature as ready.
#include "segbin_config.h"
#include "api_client.h"
#include "hardware.h"

#define FIRMWARE_VERSION "0.1.0-starter"

static const char* const kTerminal[] = {"COMPLETED", "REJECTED", "CANCELLED", "EXPIRED", "FAILED"};
static const int kRecentCmds = 16;

struct DoneCommand {             // executed commands: never run twice, re-send the SAME acknowledgement on re-delivery
  char id[32] = "";
  bool done = false;
  LidPos pos = LidPos::Unknown;
  char detail[48] = "";
};

static char g_bootId[17];
static bool g_configOk = false;
static String g_configWhy;
static DoneCommand g_recent[kRecentCmds];
static int g_recentNext = 0;

static int g_openCat = -1;                     // the one lid this firmware opened (at most one at a time)
static uint32_t g_openSinceMs = 0;
static String g_openSessionRef;
static bool g_verifySent = false;
static bool g_sessionActive = false;
static uint32_t g_nextHeartbeatMs = 0, g_nextPollMs = 0, g_nextReadingMs = 0, g_nextLocalCloseTryMs = 0, g_lastConfigMsgMs = 0;
static bool g_firstHeartbeatDone = false;

static const char* g_runtimeFaults[4];
static int g_runtimeFaultCount = 0;

// ---------- small helpers ----------
static bool due(uint32_t atMs) { return (int32_t)(millis() - atMs) >= 0; }

static void add_runtime_fault(const char* f) {
  for (int i = 0; i < g_runtimeFaultCount; i++) if (strcmp(g_runtimeFaults[i], f) == 0) return;
  if (g_runtimeFaultCount < 4) g_runtimeFaults[g_runtimeFaultCount++] = f;
  g_nextHeartbeatMs = millis();                // report it now
}

// Only for answers that carry "session" (heartbeat, poll, tap, ack, verify, cancel): null = no running session.
static void track_session(ApiResponse& r) {
  if (!r.ok) return;
  JsonVariant s = r.doc["session"];
  if (!s.is<JsonObject>()) { g_sessionActive = false; return; }
  const char* state = s["state"] | "";
  bool terminal = false;
  for (const char* t : kTerminal) if (strcmp(state, t) == 0) terminal = true;
  g_sessionActive = !terminal;
}

static void log_response(const char* what, ApiResponse& r) {
  Serial.printf("[api] %s -> %d %s %s\n", what, r.http, r.code.c_str(), r.message.c_str());
}

static void schedule_reading_soon() { g_nextReadingMs = millis() + 2000; }

// ---------- heartbeat ----------
static void send_heartbeat() {
  JsonDocument b;
  b["op"] = "heartbeat";
  b["firmware"] = FIRMWARE_VERSION;
  b["boot_id"] = g_bootId;
  JsonArray faults = b["faults"].to<JsonArray>();
  const char* hf[8];
  int n = hw_faults(hf, 8);
  for (int i = 0; i < n; i++) faults.add(hf[i]);
  for (int i = 0; i < g_runtimeFaultCount && n + i < 8; i++) faults.add(g_runtimeFaults[i]);
  if (hw_lid_sensor_ready()) {                 // lid positions only from a real sensor
    JsonObject comps = b["compartments"].to<JsonObject>();
    for (int c = 0; c < HW_CAT_COUNT; c++) {
      JsonObject o = comps[HW_CATS[c]].to<JsonObject>();
      o["position"] = lid_pos_name(hw_lid_position(c));
      o["position_source"] = hw_lid_position_source();
    }
  }
  ApiResponse r = api_request(b);
  log_response("heartbeat", r);
  if (r.http == 0) return;                     // not sent (holdoff / not ready): try again next interval
  if (r.ok) {
    g_firstHeartbeatDone = true;
    if (r.doc["restart_detected"] | false) Serial.println("[api] server noticed this restart (new boot_id)");
    track_session(r);
  } else {
    hw_show(r.code.c_str(), r.message.c_str());   // e.g. device_disabled -> "out of service"
  }
}

// ---------- commands (poll / execute / ack) ----------
static DoneCommand* find_done(const char* id) {
  for (auto& d : g_recent) if (d.id[0] && strcmp(d.id, id) == 0) return &d;
  return nullptr;
}

static void send_ack(const DoneCommand& d) {
  JsonDocument b;
  b["op"] = "ack";
  b["command_id"] = d.id;
  b["result"] = d.done ? "done" : "failed";
  b["position"] = lid_pos_name(d.pos);         // "unknown" unless a lid sensor reported it
  b["position_source"] = d.pos == LidPos::Unknown ? "" : hw_lid_position_source();
  b["detail"] = d.detail;
  ApiResponse r = api_request(b);              // idempotent by command_id: a lost ack is re-sent on the next delivery
  log_response("ack", r);
  track_session(r);
}

// Close one lid only when the obstruction check passes (a few tries). Never force it closed onto something.
static HwResult safe_close(int cat, const char** detail) {
  for (int attempt = 0; attempt < 3; attempt++) {
    if (hw_obstruction_clear(cat)) {
      HwResult res = hw_lid_close(cat);
      *detail = res == HwResult::Ok ? "" : res == HwResult::NotConfigured ? "actuator_not_configured" : "close_failed";
      return res;
    }
    delay(500);
  }
  *detail = "obstruction_or_unchecked";
  add_runtime_fault("lid_close_blocked");
  return HwResult::Failed;
}

static void execute_command(JsonObject c, uint32_t receivedMs) {
  const char* id = c["command_id"] | "";
  const char* action = c["action"] | "";
  const char* comp = c["compartment"] | "";
  long expiresInMs = c["expires_in_ms"] | 0L;
  if (!id[0] || strlen(id) >= sizeof(DoneCommand::id)) return;

  if (DoneCommand* prev = find_done(id)) { send_ack(*prev); return; }   // repeated delivery: acknowledge again only
  if ((long)(millis() - receivedMs) >= expiresInMs - 250) {             // expired (or about to): never start it
    Serial.printf("[cmd] %s expired before execution, not run\n", id);
    return;
  }

  DoneCommand d;
  strlcpy(d.id, id, sizeof(d.id));
  int cat = hw_cat_index(comp);
  const char* detail = "";

  if (strcmp(action, "open") == 0) {
    if (cat < 0) detail = "unknown_compartment";
    else if (g_openCat >= 0 && g_openCat != cat) detail = "another_lid_open";   // rule 1: at most one lid open
    else {
      HwResult res = hw_lid_open(cat);
      d.done = res == HwResult::Ok;
      detail = res == HwResult::Ok ? "" : res == HwResult::NotConfigured ? "actuator_not_configured" : "open_failed";
      if (d.done) {
        g_openCat = cat; g_openSinceMs = millis(); g_verifySent = false;
        g_openSessionRef = (const char*)(c["session_ref"] | "");
      }
    }
    d.pos = cat >= 0 ? hw_lid_position(cat) : LidPos::Unknown;
  } else if (strcmp(action, "close") == 0) {
    if (cat < 0) detail = "unknown_compartment";
    else {
      d.done = safe_close(cat, &detail) == HwResult::Ok;
      if (d.done && g_openCat == cat) g_openCat = -1;
    }
    d.pos = cat >= 0 ? hw_lid_position(cat) : LidPos::Unknown;
    schedule_reading_soon();
  } else if (strcmp(action, "recover") == 0) {   // close every lid, where safe; "closed" only if every sensor says so
    bool allDone = true, allClosed = hw_lid_sensor_ready();
    for (int i = 0; i < HW_CAT_COUNT; i++) {
      const char* dt = "";
      if (safe_close(i, &dt) != HwResult::Ok) { allDone = false; detail = dt; }
      if (hw_lid_position(i) != LidPos::Closed) allClosed = false;
    }
    d.done = allDone;
    if (allDone) g_openCat = -1;
    d.pos = allClosed ? LidPos::Closed : LidPos::Unknown;
  } else {
    detail = "unknown_action";
  }
  strlcpy(d.detail, detail, sizeof(d.detail));
  Serial.printf("[cmd] %s %s %s -> %s (%s)\n", id, action, comp, d.done ? "done" : "failed", d.detail);
  g_recent[g_recentNext] = d;
  g_recentNext = (g_recentNext + 1) % kRecentCmds;
  send_ack(d);
}

static void poll_commands() {
  JsonDocument b;
  b["op"] = "poll";
  ApiResponse r = api_request(b);
  uint32_t receivedMs = millis();
  if (r.http == 0) return;
  if (!r.ok) { log_response("poll", r); return; }
  track_session(r);
  for (JsonObject c : r.doc["commands"].as<JsonArray>()) execute_command(c, receivedMs);
}

// ---------- events (queued, retried with the same event_id) ----------
static void on_event_answer(const char* op, ApiResponse& r) {
  log_response(op, r);
  if (strcmp(op, "reading") != 0) track_session(r);
  if (strcmp(op, "tap") == 0) hw_show(r.code.c_str(), r.message.c_str());
}

static void send_reading() {
  JsonDocument b;
  b["op"] = "reading";
  b["source"] = "ultrasonic";
  JsonObject comps = b["compartments"].to<JsonObject>();
  for (int c = 0; c < HW_CAT_COUNT; c++) {
    float samples[10];
    const char* err = "";
    int n = hw_ultrasonic_sample(c, samples, HW_US_SAMPLES < 10 ? HW_US_SAMPLES : 10, &err);
    JsonObject o = comps[HW_CATS[c]].to<JsonObject>();
    if (n > 0) { JsonArray a = o["distance_cm"].to<JsonArray>(); for (int i = 0; i < n; i++) a.add(samples[i]); }
    else o["error"] = err;
  }
  api_queue_event(b, 60000);
}

static void check_rfid() {
  char uid[40];
  if (!hw_rfid_read(uid, sizeof(uid))) return;
  Serial.printf("[rfid] card %s\n", uid);      // copy this text when registering the card
  JsonDocument b;
  b["op"] = "tap";
  b["uid"] = uid;
  api_queue_event(b, 15000);                   // a tap older than 15 s is dropped: the student has probably left
}

static void check_deposit() {
  if (g_openCat < 0 || g_verifySent || !hw_deposit_sensor_ready() || !hw_deposit_detected(g_openCat)) return;
  JsonDocument b;
  b["op"] = "verify";
  b["session_ref"] = g_openSessionRef;
  b["compartment"] = HW_CATS[g_openCat];
  b["source"] = hw_deposit_source();           // evidence only; the server decides whether this source is trusted
  g_verifySent = api_queue_event(b, 60000);
}

// Rule 4: close the lid by itself after HW_LOCAL_CLOSE_SECONDS, even offline, but only when the obstruction check passes.
static void check_local_close() {
  if (g_openCat < 0 || millis() - g_openSinceMs < (uint32_t)HW_LOCAL_CLOSE_SECONDS * 1000UL || !due(g_nextLocalCloseTryMs)) return;
  const char* detail = "";
  if (safe_close(g_openCat, &detail) == HwResult::Ok) {
    Serial.println("[safety] lid closed locally after timeout");
    g_openCat = -1;
    g_nextHeartbeatMs = millis();              // report the resulting position
    schedule_reading_soon();
  } else {
    g_nextLocalCloseTryMs = millis() + 5000;
  }
}

// ---------- Arduino entry points ----------
void setup() {
  Serial.begin(115200);
  delay(200);
  uint8_t rnd[8];
  esp_fill_random(rnd, sizeof(rnd));           // new boot_id at every boot (restart detection on the server)
  for (int i = 0; i < 8; i++) snprintf(g_bootId + 2 * i, 3, "%02x", rnd[i]);
  Serial.printf("\nSegBin bin controller %s, boot_id %s\n", FIRMWARE_VERSION, g_bootId);

  hw_begin();
  const char* f[8];
  int n = hw_faults(f, 8);
  for (int i = 0; i < n; i++) Serial.printf("[hw] %s\n", f[i]);

  // Rule 7: drive every lid to the safe closed position at boot (with the obstruction check) before talking to the server.
  if (hw_actuators_ready()) for (int c = 0; c < HW_CAT_COUNT; c++) { const char* d; safe_close(c, &d); }

  g_configOk = api_config_valid(g_configWhy);
  if (!g_configOk) return;
  api_set_event_handler(on_event_answer);
  api_begin(g_bootId);
}

void loop() {
  if (!g_configOk) {
    if (millis() - g_lastConfigMsgMs > 10000) {
      g_lastConfigMsgMs = millis();
      Serial.printf("[config] not connecting: %s. See docs/ESP32_SETUP.md.\n", g_configWhy.c_str());
    }
    delay(50);
    return;
  }

  api_loop();
  check_local_close();                         // safety first, also without network
  if (!api_ready()) { delay(20); return; }

  if (due(g_nextHeartbeatMs)) { g_nextHeartbeatMs = millis() + SEGBIN_HEARTBEAT_MS; send_heartbeat(); }
  if (!g_firstHeartbeatDone) { delay(20); return; }   // contract: heartbeat right after boot, before anything else

  check_rfid();
  check_deposit();
  if (hw_actuators_ready() && due(g_nextPollMs)) {
    g_nextPollMs = millis() + (g_sessionActive || g_openCat >= 0 ? SEGBIN_POLL_ACTIVE_MS : SEGBIN_POLL_IDLE_MS);
    poll_commands();
  }
  if (hw_ultrasonic_ready() && due(g_nextReadingMs)) { g_nextReadingMs = millis() + SEGBIN_READING_MS; send_reading(); }
  delay(10);
}
