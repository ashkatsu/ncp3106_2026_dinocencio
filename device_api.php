<?php
/* Authenticated hardware API (Phase 3): ESP32 bin controllers and camera kiosks. Contract: docs/HARDWARE_INTEGRATION.md.
     POST device_api.php   Content-Type: application/json   body: {"op": "...", ...}
     headers: X-Segbin-Device, X-Segbin-Timestamp, X-Segbin-Nonce, X-Segbin-Signature   (HMAC-SHA256, lib/devices.php)
   Every request is authenticated and authorised (device status, device type per operation, station). No browser session or
   cookie is used or created here, and nothing here is reachable with a website login. Responses are JSON:
     {"ok": true|false, "code": "...", "message": "...", "server_time": <unix>, ...}
   The HTTP status says what kind of answer it is (200 done, 202 recorded/pending, 4xx refused, 5xx server side). */
define('NO_SESSION', true);
require __DIR__ . '/config.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function dev_out($http, array $body) {
  http_response_code($http);
  echo json_encode($body + ['server_time' => time()], JSON_UNESCAPED_SLASHES);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') dev_out(405, ['ok' => false, 'code' => 'method_not_allowed', 'message' => 'POST only.']);
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > 8192) dev_out(413, ['ok' => false, 'code' => 'too_large', 'message' => 'Request body too large (8 KB maximum).']);
$body = (string)file_get_contents('php://input', false, null, 0, 8193);

try {
  $dev = device_authenticate($body);
  $in = json_decode($body, true);
  if (!is_array($in)) throw new DeviceError('bad_request', 400, 'The body must be a JSON object.');
  $r = device_dispatch($dev, $in);
  dev_out($r['http'], $r['body']);
} catch (DeviceError $e) {
  dev_out($e->http, ['ok' => false, 'code' => $e->codeName, 'message' => $e->getMessage()] + $e->extra);
} catch (Throwable $e) {
  error_log('segbin device_api: ' . get_class($e) . ': ' . $e->getMessage());
  dev_out(500, ['ok' => false, 'code' => 'server_error', 'message' => 'Server error. Retry with the same event_id; nothing was half-done.']);
}
