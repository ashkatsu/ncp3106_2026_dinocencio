<?php
/* Camera kiosk API (Phase 5). Used only by kiosk.php in a browser that an administrator PAIRED with a camera_kiosk device.
   The browser holds no device credential and no login; see lib/kiosk.php for the trust model.

   GET  kiosk_api.php?state=1&cam=live|off|starting|disconnected|error|none
        -> {"ok":true,"station":{...},"inference":{"state":"ready|unconfigured|unavailable","message":".."},"max_side":640,
            "stable_frames":3,"session":null | {"ref","state","final","detect","category","category_name","led","secs_left","end_reason","points"}}
   POST kiosk_api.php   header X-CSRF-Token, body {"image":"<base64 JPEG>"}
        -> {"ok":true,"code":"not_detecting|none|multiple|low_confidence|stabilizing|accepted|<backend refusal>","detect":bool,
            "message":"..","detections":[...],"image":{...}}   (the server runs the model; nothing else in the body is read)
   Not paired: 401 not_paired / pairing_expired. Device or station disabled / revoked: 403 kiosk_disabled. */
require __DIR__ . '/config.php';
require __DIR__ . '/lib/kiosk.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

[$dev, $why] = kiosk_device($pdo);
if (!$dev) kiosk_out(['ok' => false, 'code' => $why, 'message' => $why === 'kiosk_disabled'
  ? 'This kiosk is disabled. An administrator can enable it on Stations and devices.'
  : 'This screen is not paired with a bin. An administrator must log in and open kiosk.php to pair it.'], $why === 'kiosk_disabled' ? 403 : 401);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['state'])) {
  $r = kiosk_state($pdo, $dev, (string)($_GET['cam'] ?? ''));
  session_write_close();
  kiosk_out($r);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') kiosk_out(['ok' => false, 'code' => 'method', 'message' => 'Method not allowed.'], 405);
if (!hash_equals(csrf(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) kiosk_out(['ok' => false, 'code' => 'denied', 'message' => 'Invalid request.'], 403);
$raw = file_get_contents('php://input', false, null, 0, 6 * 1024 * 1024 + 1);
if (strlen($raw) > 6 * 1024 * 1024) kiosk_out(['ok' => false, 'code' => 'bad_frame', 'message' => 'Frame is too large.'], 413);
$d = json_decode($raw, true);
[$http, $body] = kiosk_frame($pdo, $dev, is_array($d) ? ($d['image'] ?? null) : null);
kiosk_out($body, $http);
