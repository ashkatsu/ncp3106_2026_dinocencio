<?php
/* Server-side bridge between the browser camera and the local Roboflow inference server.
   The browser never sees the API key or the inference server address.

   GET  infer_api.php?status=1
        -> {"ok":true,"state":"ready|unconfigured|unavailable","mode":"model|workflow","threshold":0.4,"max_side":640,"message":"..."}

   POST infer_api.php   (JSON body, header X-CSRF-Token = the page's CSRF token, login required)
        {"image":"<base64 JPEG, no data: prefix>"}
        -> {"ok":true,"image":{"width":640,"height":480},"detections":[{"label":"...","confidence":0.91,"x":..,"y":..,"width":..,"height":..}],"ms":123}
           x/y are the box CENTRE in pixels of the image that was sent; width/height are the box size.
        -> {"ok":false,"state":"unconfigured|unavailable|error","message":"..."}

   Results are exactly what the model returned (filtered by CONFIDENCE_THRESHOLD). Nothing is invented. */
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
$missing = inference_missing($cfg);

/* cURL to the inference server. Returns [httpCode, body|null, curlErrno]. */
function http_call($method, $url, $timeout, $json = null, $raw = null, $headers = []) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
    CURLOPT_FOLLOWLOCATION => false, CURLOPT_CUSTOMREQUEST => $method,
  ]);
  if ($json !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); $headers[] = 'Content-Type: application/json'; }
  if ($raw !== null)  { curl_setopt($ch, CURLOPT_POSTFIELDS, $raw); }
  if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
  $body = curl_exec($ch);
  $res = [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body === false ? null : $body, curl_errno($ch)];
  curl_close($ch);
  return $res;
}

/* ---------- GET ?status=1 : is the inference server configured and reachable? ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  $base = ['ok' => true, 'mode' => $cfg['mode'], 'threshold' => $cfg['threshold'], 'max_side' => $cfg['max_side']];
  session_write_close();
  if (!function_exists('curl_init')) out($base + ['state' => 'unavailable', 'message' => 'The PHP cURL extension is not enabled. Enable extension=curl in php.ini and restart Apache.']);
  if ($missing) out($base + ['state' => 'unconfigured', 'message' => 'Not configured yet. Missing in .env: ' . implode(', ', $missing) . '.']);
  [$code, , $errno] = http_call('GET', $cfg['server'] . '/', 3);
  if ($errno || $code === 0 || $code >= 500) out($base + ['state' => 'unavailable', 'message' => 'The inference server is not reachable. Make sure the Roboflow Docker container is running.']);
  out($base + ['state' => 'ready', 'message' => 'Inference server is ready.']);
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
if ($missing) fail('unconfigured', 'Inference is not configured yet. Missing in .env: ' . implode(', ', $missing) . '.');

$raw = file_get_contents('php://input', false, null, 0, 6 * 1024 * 1024 + 1);
if (strlen($raw) > 6 * 1024 * 1024) fail('error', 'Frame is too large.', 413);
$d = json_decode($raw, true);
$b64 = is_array($d) && is_string($d['image'] ?? null) ? $d['image'] : '';
$bin = $b64 !== '' ? base64_decode($b64, true) : false;
if ($bin === false || strlen($bin) < 100 || substr($bin, 0, 3) !== "\xFF\xD8\xFF") fail('error', 'No valid JPEG frame received.', 400);
$info = @getimagesizefromstring($bin);
$imgW = $info[0] ?? 0; $imgH = $info[1] ?? 0;
if ($imgW < 1 || $imgH < 1 || $imgW > 4096 || $imgH > 4096) fail('error', 'Frame size is not supported.', 400);

$t0 = microtime(true);
if ($cfg['mode'] === 'model') {
  /* classic style: POST the base64 image to /{project}/{version}?api_key=... */
  $url = $cfg['server'] . '/' . implode('/', array_map('rawurlencode', explode('/', $cfg['model_id'])))
       . '?api_key=' . rawurlencode($cfg['api_key']) . '&confidence=' . rawurlencode((string)$cfg['threshold']);
  [$code, $body, $errno] = http_call('POST', $url, $cfg['timeout'], null, base64_encode($bin), ['Content-Type: application/x-www-form-urlencoded']);
} else {
  $url = $cfg['server'] . '/infer/workflows/' . rawurlencode($cfg['workspace']) . '/' . rawurlencode($cfg['workflow_id']);
  [$code, $body, $errno] = http_call('POST', $url, $cfg['timeout'], [
    'api_key' => $cfg['api_key'],
    'inputs'  => [$cfg['wf_input'] => ['type' => 'base64', 'value' => base64_encode($bin)]],
  ]);
}
$ms = (int)round((microtime(true) - $t0) * 1000);

if ($errno === 28) fail('unavailable', 'The inference server took too long to respond.');
if ($errno || $code === 0) fail('unavailable', 'The inference server is not reachable. Make sure the Roboflow Docker container is running.');
if ($code === 401 || $code === 403) fail('error', 'The inference server rejected the API key. Check ROBOFLOW_API_KEY in .env.');
if ($code === 404) fail('error', 'Model or workflow not found. Check the model/workflow settings in .env.');
if ($code >= 400) fail('error', 'The inference server returned an error (HTTP ' . $code . ').');

$res = json_decode((string)$body, true);
if (!is_array($res)) fail('error', 'The inference server returned an unreadable response.');

/* find the predictions list inside a response node */
function find_predictions($node, $depth = 0) {
  if (!is_array($node) || $depth > 4) return null;
  if (isset($node['predictions']) && is_array($node['predictions'])) {
    $p = $node['predictions'];
    if (!$p || isset($p[0])) return $p;
    return find_predictions($p, $depth + 1);   /* nested {"predictions": {"predictions": [...]}} */
  }
  foreach ($node as $v) { $r = find_predictions($v, $depth + 1); if ($r !== null) return $r; }
  return null;
}

if ($cfg['mode'] === 'workflow') {
  $o = $res['outputs'][0] ?? null;
  if (!is_array($o)) fail('error', 'The workflow returned no outputs.');
  $node = $o[$cfg['wf_output']] ?? null;
  if ($node === null) fail('error', 'Workflow output "' . $cfg['wf_output'] . '" not found. Check ROBOFLOW_WORKFLOW_OUTPUT in .env.');
  $preds = (is_array($node) && (!$node || isset($node[0]))) ? $node : find_predictions($node);
  $resImg = is_array($node) ? ($node['image'] ?? null) : null;
} else {
  $preds = $res['predictions'] ?? null;
  $resImg = $res['image'] ?? null;
}
if (!is_array($preds)) fail('error', 'The response did not contain predictions.');

/* coordinates are in the pixel space of the image the server saw; report that size so the browser can scale */
$w = (float)($resImg['width'] ?? $imgW); $h = (float)($resImg['height'] ?? $imgH);
if ($w < 1 || $h < 1) { $w = $imgW; $h = $imgH; }

$dets = [];
foreach ($preds as $p) {
  if (!is_array($p) || !isset($p['x'], $p['y'], $p['width'], $p['height'])) continue;
  $conf = (float)($p['confidence'] ?? 0);
  if ($conf < $cfg['threshold']) continue;
  $dets[] = [
    'label' => (string)($p['class'] ?? $p['class_name'] ?? 'unknown'),
    'confidence' => round($conf, 4),
    'x' => (float)$p['x'], 'y' => (float)$p['y'], 'width' => (float)$p['width'], 'height' => (float)$p['height'],
  ];
}
usort($dets, fn($a, $b) => $b['confidence'] <=> $a['confidence']);

out(['ok' => true, 'image' => ['width' => $w, 'height' => $h], 'detections' => $dets, 'ms' => $ms]);
