<?php
/* Server-side bridge between the browser camera and the local Roboflow inference server (admin camera diagnostics).
   The browser never sees the API key or the inference server address. The disposal kiosk uses kiosk_api.php instead.

   GET  infer_api.php?status=1
        -> {"ok":true,"state":"ready|unconfigured|unavailable","mode":"model|workflow","threshold":0.4,"max_side":640,"message":"..."}

   POST infer_api.php   (JSON body, header X-CSRF-Token = the page's CSRF token, login required)
        {"image":"<base64 JPEG, no data: prefix>"}
        -> {"ok":true,"image":{"width":640,"height":480},"detections":[{"label":"...","confidence":0.91,"x":..,"y":..,"width":..,"height":..}],"ms":123}
           x/y are the box CENTRE in pixels of the image that was sent; width/height are the box size.
        -> {"ok":false,"state":"unconfigured|unavailable|error","message":"..."}

   Results are exactly what the model returned (filtered by CONFIDENCE_THRESHOLD). Nothing is invented. The inference itself is
   inference_run() in inference_config.php, shared with the kiosk. */
require __DIR__ . '/config.php';
require __DIR__ . '/inference_config.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function out($arr, $status = 200) { http_response_code($status); echo json_encode($arr); exit; }
function fail($state, $message, $status = 200) { out(['ok' => false, 'state' => $state, 'message' => $message], $status); }

$who = current_user();   /* camera diagnostics: administrators only; role re-read from the database */
if (!$who) fail('error', 'Please log in first.', 401);
if ($who['role'] !== 'admin') fail('error', 'Administrators only.', 403);
$cfg = inference_config();

/* ---------- GET ?status=1 : is the inference server configured and reachable? ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  session_write_close();
  out(['ok' => true, 'mode' => $cfg['mode'], 'threshold' => $cfg['threshold'], 'max_side' => $cfg['max_side']] + inference_status($cfg));
}

/* ---------- POST : run inference on one frame ---------- */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('error', 'Method not allowed.', 405);
if (!hash_equals(csrf(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('error', 'Invalid request.', 403);

/* light rate limit, then release the session lock so other pages stay responsive */
$now = microtime(true);
$tooSoon = ($now - ($_SESSION['infer_last'] ?? 0)) < 0.15;
$_SESSION['infer_last'] = $now;
session_write_close();
if ($tooSoon) fail('error', 'Too many requests. Slow down.', 429);

if (!function_exists('curl_init')) fail('unavailable', 'The PHP cURL extension is not enabled.');
if ($missing = inference_missing($cfg)) fail('unconfigured', 'Inference is not configured yet. Missing in .env: ' . implode(', ', $missing) . '.');

$raw = file_get_contents('php://input', false, null, 0, 6 * 1024 * 1024 + 1);
if (strlen($raw) > 6 * 1024 * 1024) fail('error', 'Frame is too large.', 413);
$d = json_decode($raw, true);
$f = inference_frame(is_array($d) ? ($d['image'] ?? null) : null);
if (is_string($f)) fail('error', $f, 400);

$r = inference_run($cfg, ...$f);
if (!$r['ok']) fail($r['state'], $r['message']);
out($r);
