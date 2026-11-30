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
