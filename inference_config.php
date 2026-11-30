<?php
/* Camera inference settings. Values come from ".env" (copy .env.example to .env and fill it in).
   To switch to a retrained model or a different workflow, only edit .env. No code changes needed.
   The API key is read here on the server and never sent to the browser. */

require_once __DIR__ . '/lib/env.php';   /* env_val(), shared with config.php */

function inference_config() {
  $mode = strtolower(env_val('ROBOFLOW_MODE', 'model'));
  return [
    'mode'        => $mode === 'workflow' ? 'workflow' : 'model',
    'server'      => rtrim(env_val('ROBOFLOW_SERVER_URL', 'http://localhost:9001'), '/'),
    'api_key'     => env_val('ROBOFLOW_API_KEY'),
    'model_id'    => env_val('ROBOFLOW_MODEL_ID'),
    'workspace'   => env_val('ROBOFLOW_WORKSPACE'),
    'workflow_id' => env_val('ROBOFLOW_WORKFLOW_ID'),
    'wf_input'    => env_val('ROBOFLOW_WORKFLOW_IMAGE_INPUT', 'image'),
    'wf_output'   => env_val('ROBOFLOW_WORKFLOW_OUTPUT', 'predictions'),
    'threshold'   => max(0, min(1, (float)env_val('CONFIDENCE_THRESHOLD', '0.4'))),
    'timeout'     => max(2, min(60, (int)env_val('INFERENCE_TIMEOUT', '10'))),
    'max_side'    => max(160, min(1920, (int)env_val('FRAME_MAX_SIDE', '640'))),
  ];
}

/* What is still missing before inference can run. Empty list = configured. Never reveals values. */
function inference_missing($c) {
  $m = [];
  if ($c['api_key'] === '') $m[] = 'ROBOFLOW_API_KEY';
  if ($c['mode'] === 'model') { if ($c['model_id'] === '') $m[] = 'ROBOFLOW_MODEL_ID'; }
  else {
    if ($c['workspace'] === '') $m[] = 'ROBOFLOW_WORKSPACE';
    if ($c['workflow_id'] === '') $m[] = 'ROBOFLOW_WORKFLOW_ID';
  }
  if (!preg_match('#^https?://#i', $c['server'])) $m[] = 'ROBOFLOW_SERVER_URL';
  return $m;
}

/* ---------- shared by infer_api.php (admin camera diagnostics) and lib/kiosk.php (Phase 5 kiosk) ---------- */

/* cURL to the inference server. Returns [httpCode, body|null, curlErrno]. */
function inference_http($method, $url, $timeout, $json = null, $raw = null, $headers = []) {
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

/* Is the inference server configured and reachable? ['state' => ready|unconfigured|unavailable, 'message' => ...] */
function inference_status($cfg) {
  if (!function_exists('curl_init')) return ['state' => 'unavailable', 'message' => 'The PHP cURL extension is not enabled. Enable extension=curl in php.ini and restart Apache.'];
  $missing = inference_missing($cfg);
  if ($missing) return ['state' => 'unconfigured', 'message' => 'Not configured yet. Missing in .env: ' . implode(', ', $missing) . '.'];
  [$code, , $errno] = inference_http('GET', $cfg['server'] . '/', 3);
  if ($errno || $code === 0 || $code >= 500) return ['state' => 'unavailable', 'message' => 'The inference server is not reachable. Make sure the Roboflow Docker container is running.'];
  return ['state' => 'ready', 'message' => 'Inference server is ready.'];
}

/* base64 JPEG from a request -> [binary, width, height], or a string saying why the frame is refused */
function inference_frame($b64) {
  $bin = is_string($b64) && $b64 !== '' ? base64_decode($b64, true) : false;
  if ($bin === false || strlen($bin) < 100 || substr($bin, 0, 3) !== "\xFF\xD8\xFF") return 'No valid JPEG frame received.';
  $info = @getimagesizefromstring($bin);
  $w = $info[0] ?? 0; $h = $info[1] ?? 0;
  if ($w < 1 || $h < 1 || $w > 4096 || $h > 4096) return 'Frame size is not supported.';
  return [$bin, $w, $h];
}

/* find the predictions list inside a response node */
function inference_find_predictions($node, $depth = 0) {
  if (!is_array($node) || $depth > 4) return null;
  if (isset($node['predictions']) && is_array($node['predictions'])) {
    $p = $node['predictions'];
    if (!$p || isset($p[0])) return $p;
    return inference_find_predictions($p, $depth + 1);   /* nested {"predictions": {"predictions": [...]}}: the workflow's real shape */
  }
  foreach ($node as $v) { $r = inference_find_predictions($v, $depth + 1); if ($r !== null) return $r; }
  return null;
}

/* Runs the model on one JPEG, on the SERVER. Results are exactly what the model returned, filtered by CONFIDENCE_THRESHOLD and
   sorted by confidence; nothing is invented.
   -> ['ok' => true, 'image' => ['width','height'], 'detections' => [['label','confidence','x','y','width','height'], ...], 'ms' => int]
      x/y are the box CENTRE in pixels of the image that was sent
   -> ['ok' => false, 'state' => 'unconfigured|unavailable|error', 'message' => ...] */
function inference_run($cfg, $bin, $imgW, $imgH) {
  $fail = fn($state, $message) => ['ok' => false, 'state' => $state, 'message' => $message];
  if (!function_exists('curl_init')) return $fail('unavailable', 'The PHP cURL extension is not enabled.');
  if ($m = inference_missing($cfg)) return $fail('unconfigured', 'Inference is not configured yet. Missing in .env: ' . implode(', ', $m) . '.');
  $t0 = microtime(true);
  if ($cfg['mode'] === 'model') {
    /* classic style: POST the base64 image to /{project}/{version}?api_key=... */
    $url = $cfg['server'] . '/' . implode('/', array_map('rawurlencode', explode('/', $cfg['model_id'])))
         . '?api_key=' . rawurlencode($cfg['api_key']) . '&confidence=' . rawurlencode((string)$cfg['threshold']);
    [$code, $body, $errno] = inference_http('POST', $url, $cfg['timeout'], null, base64_encode($bin), ['Content-Type: application/x-www-form-urlencoded']);
  } else {
    $url = $cfg['server'] . '/infer/workflows/' . rawurlencode($cfg['workspace']) . '/' . rawurlencode($cfg['workflow_id']);
    [$code, $body, $errno] = inference_http('POST', $url, $cfg['timeout'], [
      'api_key' => $cfg['api_key'],
      'inputs'  => [$cfg['wf_input'] => ['type' => 'base64', 'value' => base64_encode($bin)]],
    ]);
  }
  $ms = (int)round((microtime(true) - $t0) * 1000);

  if ($errno === 28) return $fail('unavailable', 'The inference server took too long to respond.');
  if ($errno || $code === 0) return $fail('unavailable', 'The inference server is not reachable. Make sure the Roboflow Docker container is running.');
  if ($code === 401 || $code === 403) return $fail('error', 'The inference server rejected the API key. Check ROBOFLOW_API_KEY in .env.');
  if ($code === 404) return $fail('error', 'Model or workflow not found. Check the model/workflow settings in .env.');
  if ($code >= 400) return $fail('error', 'The inference server returned an error (HTTP ' . $code . ').');

  $res = json_decode((string)$body, true);
  if (!is_array($res)) return $fail('error', 'The inference server returned an unreadable response.');
  if ($cfg['mode'] === 'workflow') {
    $o = $res['outputs'][0] ?? null;
    if (!is_array($o)) return $fail('error', 'The workflow returned no outputs.');
    $node = $o[$cfg['wf_output']] ?? null;
    if ($node === null) return $fail('error', 'Workflow output "' . $cfg['wf_output'] . '" not found. Check ROBOFLOW_WORKFLOW_OUTPUT in .env.');
    $preds = (is_array($node) && (!$node || isset($node[0]))) ? $node : inference_find_predictions($node);
    $resImg = is_array($node) ? ($node['image'] ?? null) : null;
  } else {
    $preds = $res['predictions'] ?? null;
    $resImg = $res['image'] ?? null;
  }
  if (!is_array($preds)) return $fail('error', 'The response did not contain predictions.');

  /* coordinates are in the pixel space of the image the server saw (the workflow sends width/height null when nothing is found) */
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
  return ['ok' => true, 'image' => ['width' => $w, 'height' => $h], 'detections' => $dets, 'ms' => $ms];
}
