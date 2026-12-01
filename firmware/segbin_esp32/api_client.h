// SegBin device API client: Wi-Fi, clock, HMAC-SHA256 signed requests to device_api.php, and an outbox that retries
// event operations (tap, reading, verify, cancel) with the SAME body and a NEW nonce. Contract: docs/HARDWARE_INTEGRATION.md.
#pragma once
#include <Arduino.h>
#include <ArduinoJson.h>

struct ApiResponse {
  int http = 0;              // HTTP status; <= 0 = no answer (network / timeout)
  bool ok = false;           // body "ok"
  String code;               // body "code" (or "network_error" / "bad_response")
  String message;            // body "message"
  JsonDocument doc;          // whole parsed body
};

// Called with the FINAL answer to a queued event (after retries), and for direct requests by the caller itself.
typedef void (*ApiEventHandler)(const char* op, ApiResponse& r);

bool api_config_valid(String& why);         // false while config.h still has placeholders
void api_begin(const char* bootId);
bool api_ready();                           // Wi-Fi connected and clock usable
void api_loop();                            // keep Wi-Fi + clock up, send due outbox entries

ApiResponse api_request(JsonDocument& body);              // signed POST; handles stale_timestamp once
bool api_queue_event(JsonDocument& body, uint32_t maxAgeMs);   // adds "event_id" (if missing) and queues it
void api_set_event_handler(ApiEventHandler h);
String api_new_event_id();

bool api_holdoff_active();                  // true while backing off after auth / out-of-service / rate / server errors
