// SegBin device API client (see api_client.h).
//
// Signing (docs/HARDWARE_INTEGRATION.md section 3), identical to lib/devices.php and the shell signer in the tests:
//   canonical = "SEGBIN-HMAC-SHA256\n" + device_id + "\n" + timestamp + "\n" + nonce + "\n" + hex(SHA256(body))
//   X-Segbin-Signature = lowercase hex HMAC-SHA256(key = the 64 credential characters as text, canonical)
#include "api_client.h"
#include "segbin_config.h"
#include <WiFi.h>
#include <WiFiClient.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <time.h>
#include "mbedtls/md.h"
#if __has_include(<esp_random.h>)
#include <esp_random.h>
#else
#include <esp_system.h>
#endif

static const time_t kValidUnix = 1700000000;   // anything earlier = clock not set
static const int kOutboxSize = 8;
static const uint32_t kBackoffMaxMs = 30000;

struct OutboxEntry {
  bool used = false;
  String op, body;
  uint32_t createdMs = 0, maxAgeMs = 0, nextMs = 0, backoffMs = 1000;
};

static String s_bootId;
static uint32_t s_eventCounter = 0;
static int64_t s_offset = 0;                   // server_time - time(nullptr)
static bool s_haveOffset = false;
static uint32_t s_lastClockTryMs = 0, s_lastWifiTryMs = 0, s_holdoffUntilMs = 0;
static bool s_ntpStarted = false;
static OutboxEntry s_outbox[kOutboxSize];
static ApiEventHandler s_handler = nullptr;
static WiFiClient s_plain;
static WiFiClientSecure s_tls;
static bool s_https = false;

// ---------- helpers ----------
static void to_hex(const uint8_t* in, size_t n, char* out) {
  static const char* hx = "0123456789abcdef";
  for (size_t i = 0; i < n; i++) { out[2 * i] = hx[in[i] >> 4]; out[2 * i + 1] = hx[in[i] & 15]; }
  out[2 * n] = 0;
}

static void random_hex(char* out, size_t bytes) {    // out must hold 2*bytes+1
  uint8_t buf[32];
  if (bytes > sizeof(buf)) bytes = sizeof(buf);
  esp_fill_random(buf, bytes);
  to_hex(buf, bytes, out);
}

static String sha256_hex(const String& data) {
  uint8_t d[32]; char h[65];
  mbedtls_md(mbedtls_md_info_from_type(MBEDTLS_MD_SHA256), (const uint8_t*)data.c_str(), data.length(), d);
  to_hex(d, 32, h);
  return String(h);
}

static String hmac_sha256_hex(const char* key, const String& msg) {
  uint8_t d[32]; char h[65];
  mbedtls_md_hmac(mbedtls_md_info_from_type(MBEDTLS_MD_SHA256), (const uint8_t*)key, strlen(key),
                  (const uint8_t*)msg.c_str(), msg.length(), d);
  to_hex(d, 32, h);
  return String(h);
}

static bool due(uint32_t atMs) { return (int32_t)(millis() - atMs) >= 0; }
static bool clock_ok() { return time(nullptr) >= kValidUnix || s_haveOffset; }
static int64_t now_unix() { return (int64_t)time(nullptr) + s_offset; }

static void learn_server_time(JsonDocument& doc) {
  int64_t st = doc["server_time"] | (int64_t)0;
  if (st < kValidUnix) return;
  int64_t drift = st - now_unix();
  if (!s_haveOffset || drift > 30 || drift < -30) {
    s_offset = st - (int64_t)time(nullptr);
    s_haveOffset = true;
  }
}

static void set_holdoff(uint32_t ms) { s_holdoffUntilMs = millis() + ms; }
bool api_holdoff_active() { return s_holdoffUntilMs != 0 && !due(s_holdoffUntilMs); }

// Back off on the answers the contract says must not be hammered (section 4).
static void apply_backoff_rules(const ApiResponse& r) {
  if (r.http == 401 && r.code == "auth_failed") set_holdoff(60000);
  else if (r.http == 403 && (r.code == "device_disabled" || r.code == "device_revoked" || r.code == "simulated_device_disabled" ||
                             r.code == "device_station_mismatch")) set_holdoff(180000);
  else if (r.http == 429) set_holdoff(15000);
  else if (r.http == 503) set_holdoff(60000);
  else if (r.http >= 500) set_holdoff(10000);
}

// ---------- configuration ----------
bool api_config_valid(String& why) {
  if (SEGBIN_CONFIG_IS_EXAMPLE) { why = "config.h missing or SEGBIN_CONFIG_IS_EXAMPLE is still 1"; return false; }
  const char* vals[] = {WIFI_SSID, SEGBIN_SERVER_URL, SEGBIN_DEVICE_ID, SEGBIN_DEVICE_CREDENTIAL};
  for (const char* v : vals) if (strstr(v, "CHANGE_ME")) { why = "config.h still contains CHANGE_ME"; return false; }
  const char* c = SEGBIN_DEVICE_CREDENTIAL;
  if (strlen(c) != 64) { why = "SEGBIN_DEVICE_CREDENTIAL must be the 64 hex characters printed by device.php issue"; return false; }
  for (const char* p = c; *p; p++) if (!isxdigit((unsigned char)*p)) { why = "SEGBIN_DEVICE_CREDENTIAL is not hex"; return false; }
  String url = SEGBIN_SERVER_URL;
  if (url.startsWith("https://")) {
    if (strlen(SEGBIN_SERVER_CA_PEM) == 0) { why = "https:// needs SEGBIN_SERVER_CA_PEM (insecure TLS is not used)"; return false; }
  } else if (!url.startsWith("http://")) { why = "SEGBIN_SERVER_URL must start with http:// or https://"; return false; }
  return true;
}

// ---------- Wi-Fi and clock ----------
void api_begin(const char* bootId) {
  s_bootId = bootId;
  s_https = String(SEGBIN_SERVER_URL).startsWith("https://");
  if (s_https) s_tls.setCACert(SEGBIN_SERVER_CA_PEM);
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  s_lastWifiTryMs = millis();
  Serial.printf("[wifi] connecting to \"%s\"\n", WIFI_SSID);
}

static HTTPClient* open_http(HTTPClient& http) {
  http.setTimeout(SEGBIN_HTTP_TIMEOUT_MS);
  http.setReuse(false);
  bool ok = s_https ? http.begin(s_tls, SEGBIN_SERVER_URL) : http.begin(s_plain, SEGBIN_SERVER_URL);
  return ok ? &http : nullptr;
}

// No NTP time yet: an UNSIGNED GET answers 405 with server_time (no authentication attempt, nothing counted as a failure).
static void bootstrap_clock() {
  HTTPClient http;
  if (!open_http(http)) return;
  int code = http.GET();
  if (code > 0) {
    JsonDocument doc;
    if (!deserializeJson(doc, http.getString())) learn_server_time(doc);
  }
  http.end();
  if (s_haveOffset) Serial.println("[clock] set from server_time");
}

bool api_ready() { return WiFi.status() == WL_CONNECTED && clock_ok(); }

// ---------- signed request ----------
static ApiResponse send_once(const String& body) {
  ApiResponse r;
  char ts[24], nonce[33];
  snprintf(ts, sizeof(ts), "%lld", (long long)now_unix());
  random_hex(nonce, 16);                        // new nonce for every attempt, never reused
  String canonical = String("SEGBIN-HMAC-SHA256\n") + SEGBIN_DEVICE_ID + "\n" + ts + "\n" + nonce + "\n" + sha256_hex(body);
  String sig = hmac_sha256_hex(SEGBIN_DEVICE_CREDENTIAL, canonical);

  HTTPClient http;
  if (!open_http(http)) { r.code = "network_error"; return r; }
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Segbin-Device", SEGBIN_DEVICE_ID);
  http.addHeader("X-Segbin-Timestamp", ts);
  http.addHeader("X-Segbin-Nonce", nonce);
  http.addHeader("X-Segbin-Signature", sig);
  r.http = http.POST((uint8_t*)body.c_str(), body.length());
  String payload = r.http > 0 ? http.getString() : String();
  http.end();

  if (r.http <= 0) { r.code = "network_error"; r.message = HTTPClient::errorToString(r.http); return r; }
  if (deserializeJson(r.doc, payload)) { r.code = "bad_response"; return r; }
  r.ok = r.doc["ok"] | false;
  r.code = (const char*)(r.doc["code"] | "");
  r.message = (const char*)(r.doc["message"] | "");
  learn_server_time(r.doc);
  return r;
}

ApiResponse api_request(JsonDocument& body) {
  ApiResponse r;
  if (api_holdoff_active()) { r.code = "holdoff"; return r; }
  if (!api_ready()) { r.code = "not_ready"; return r; }
  String raw;
  serializeJson(body, raw);
  if (raw.length() > 8192) { r.code = "too_large"; return r; }
  r = send_once(raw);
  if (r.http == 401 && r.code == "stale_timestamp") r = send_once(raw);   // clock corrected from server_time; new nonce
  apply_backoff_rules(r);
  return r;
}

// ---------- event outbox ----------
String api_new_event_id() { return s_bootId + "-" + String(++s_eventCounter); }
void api_set_event_handler(ApiEventHandler h) { s_handler = h; }

bool api_queue_event(JsonDocument& body, uint32_t maxAgeMs) {
  if (body["event_id"].isNull()) body["event_id"] = api_new_event_id();
  for (auto& e : s_outbox) {
    if (e.used) continue;
    e.used = true;
    e.op = (const char*)(body["op"] | "");
    e.body = "";
    serializeJson(body, e.body);               // stored once: every retry sends exactly these bytes
    e.createdMs = millis(); e.maxAgeMs = maxAgeMs; e.nextMs = millis(); e.backoffMs = 1000;
    return true;
  }
  Serial.println("[api] outbox full, event dropped");
  return false;
}

static bool should_retry(const ApiResponse& r) {
  return r.http <= 0 || r.http >= 500 || r.http == 429 || r.code == "in_progress";
}

static void process_outbox() {
  if (!api_ready() || api_holdoff_active()) return;
  OutboxEntry* pick = nullptr;
  for (auto& e : s_outbox) {
    if (!e.used) continue;
    if (millis() - e.createdMs > e.maxAgeMs) {  // too old to be meaningful (e.g. a tap from a student who left)
      Serial.printf("[api] %s expired locally, dropped\n", e.op.c_str());
      e.used = false; continue;
    }
    if (due(e.nextMs) && (!pick || (int32_t)(e.createdMs - pick->createdMs) < 0)) pick = &e;
  }
  if (!pick) return;

  ApiResponse r = send_once(pick->body);
  if (r.http == 401 && r.code == "stale_timestamp") r = send_once(pick->body);
  apply_backoff_rules(r);
  if (should_retry(r)) {                       // same body (same event_id), new nonce, exponential back-off 1,2,4..30 s
    Serial.printf("[api] %s retry in %lu ms (%d %s)\n", pick->op.c_str(), (unsigned long)pick->backoffMs, r.http, r.code.c_str());
    pick->nextMs = millis() + pick->backoffMs;
    pick->backoffMs = pick->backoffMs * 2 > kBackoffMaxMs ? kBackoffMaxMs : pick->backoffMs * 2;
    return;
  }
  String op = pick->op;
  pick->used = false;
  if (s_handler) s_handler(op.c_str(), r);
}

void api_loop() {
  if (WiFi.status() != WL_CONNECTED) {
    if (millis() - s_lastWifiTryMs > 15000) {
      s_lastWifiTryMs = millis();
      Serial.println("[wifi] not connected, retrying");
      WiFi.disconnect();
      WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
    }
    return;
  }
  if (!s_ntpStarted) {
    s_ntpStarted = true;
    Serial.printf("[wifi] connected, IP %s\n", WiFi.localIP().toString().c_str());
    configTime(0, 0, SEGBIN_NTP_SERVER);
  }
  if (!clock_ok() && millis() - s_lastClockTryMs > 5000) {
    s_lastClockTryMs = millis();
    bootstrap_clock();
  }
  process_outbox();
}
