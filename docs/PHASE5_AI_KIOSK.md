# Phase 5: AI detection and camera kiosk

Branch `phase-5-ai-kiosk` (from the Phase 4 checkpoint `c580762`). Status and evidence: `docs/IMPLEMENTATION_PROGRESS.md`.
No retraining, no new migration, no new image, no new framework. Points rules unchanged: **classification never pays points.**

## What it does
1. A student taps a card on the bin (ESP32 `tap`, Phase 3): the session enters `AWAITING_DETECTION`.
2. The kiosk screen (`kiosk.php`) polls `kiosk_api.php` once per second; when the server says the session is waiting it
   starts sending camera frames (Iriun webcam, chosen automatically and remembered) by itself.
3. The **server** runs the Roboflow model on each frame (`inference_run()`, the same code the admin Camera page uses) and
   judges it: nothing in view, several items, not confident enough, or one confident item.
4. Only after **3 consecutive frames** each showing exactly one item of the same class with confidence >= the existing
   `classify_min_confidence` setting (60 %) does it call `disposal_classify_backend()` (Phase 3). That function maps the
   label, checks the compartment (fail closed, Phase 4 ultrasonic status) and queues the open command for the right servo.
5. The kiosk stops detecting and shows the compartment, its light colour and what to do. Opening, deposit verification,
   closing and points stay exactly as in Phase 3. After the outcome has been shown for 10 s the screen resets for the next card.

## Verified model output (real workflow `coe-clhwk / ...-logic`, model `trash-classifications-an86b-1-yolo26n-t1`)
Object detection, three classes in `class_names.txt`: `biodegradable`, `non-biodegradable`, `recyclable`. Response shape:
`outputs[0].predictions.predictions[] = {class, class_id, confidence, x, y, width, height, detection_id}` (box centre in
pixels); with no detection `image.width/height` are `null`. Mapping (already in `CLASS_LABELS`, `lib/disposal.php`):
`biodegradable -> bio`, `non-biodegradable -> non`, `recyclable -> rec`; any other label is unknown and refused.
Observed on real photos: a can alone -> 1 x recyclable 0.93; a desk with a can and a mug -> 2 x recyclable (0.93, 0.86);
a street scene -> nothing. Warm GPU inference about 80-140 ms per frame; the very first call after a restart took 11.5 s.

## Trust model
- The kiosk browser holds **no device credential and no login**. An administrator logs in on the kiosk PC, opens
  `kiosk.php` and pairs the screen with an active `camera_kiosk` device (audited `kiosk_paired`). The admin login on that
  browser ends; the remaining kiosk session opens no portal page. Every request re-reads the device: **Disable / Revoke** on
  Stations and devices stops the kiosk immediately. Simulated kiosks only in development. Pairing lasts `SESSION_MAX_HOURS`.
- The browser sends only JPEG frames. A label, category or confidence in the request is never read. The stability window is
  kept server-side.
- Camera faults (`camera_disconnected`, `camera_error`, `no_camera`) and `inference_unavailable` are sent through the
  Phase 3 heartbeat: `devices.fault_status` + `faults_reported` / `faults_cleared` events.

## Failure handling
| Situation | Result |
|---|---|
| Nothing in view / not confident / several items | message on the kiosk, keeps trying; no attempt used, nothing opens |
| Stable but unknown, low-confidence or ambiguous (backend refusal) | counts as one of the 3 `classify_max_attempts`; REJECTED after 3 |
| Compartment full / offline / sensor error | REJECTED `compartment_unavailable`, "do not deposit", nothing opens |
| Camera disconnected | kiosk shows it and reconnects every 5 s; fault reported; session times out, nothing opens |
| Inference server down / slow | 503 `inference_unavailable`, fault reported; session times out, nothing opens |
| No stable item within `disposal_detect_seconds` (60 s) | EXPIRED `classification_timeout` (scheduler) |
| Kiosk device disabled / revoked | "out of service" page; API 403 `kiosk_disabled` |

## Use it
```powershell
docker compose --profile inference-gpu up -d            # web + scheduler + db + inference (already running here)
docker compose exec web php tools/device.php list       # a camera_kiosk device must be active for the station
```
On the kiosk PC: start Iriun on phone and PC, log in as administrator, open `http://localhost:8080/kiosk.php`, pick the
device, allow camera access once. Admin diagnostics stay on `camera.php` (link "Camera kiosk" there).
`getUserMedia` needs `localhost` or HTTPS: a kiosk on another PC needs HTTPS (or a browser exception) to use its camera.

## Files
`kiosk.php`, `kiosk.js`, `kiosk_api.php`, `lib/kiosk.php` (new); `inference_config.php` (inference call moved here from
`infer_api.php`, unchanged behaviour); `camera.php` (nav link); `tests/phase5.sh`.
Rollback: code only (no schema change): check out `c580762`.

## Tests
`bash tests/phase5.sh run`: real inference server, real photos, throw-away containers, scratch DB. Needs the inference
container running, otherwise it stops with `BLOCKER`.
