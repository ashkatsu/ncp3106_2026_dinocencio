#!/usr/bin/env bash
# Phase 5 acceptance tests: camera kiosk + trusted server-side Roboflow inference driving the Phase 3 disposal session.
# Real HTTP requests against THROW-AWAY containers and a SCRATCH database; the REAL inference server (compose service
# "inference-gpu"/"inference-cpu") runs the REAL model on real photos (taken at run time from images shipped inside the inference
# image: no binary is stored in the repository). The live database is only read (final check). No webcam: a browser is needed
# for the live Iriun feed, so frames are posted exactly as kiosk.js posts them.
#     bash tests/phase5.sh run | teardown
# Ports: 8121 development, 8122 production, 8123 development with an unreachable inference server.
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=segbin-web; DBC=ncp3106_2026_dinocencio-db-1
DB=segbin_p5_t; DEV=http://localhost:8121; PROD=http://localhost:8122; NOINF=http://localhost:8123
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"
CONTAINERS="segbin-p5-dev segbin-p5-prod segbin-p5-noinf"
KEY=$(openssl rand -hex 32)
ADM='Adm1n-Passw0rd'; STU='Stud3nt-Passw0rd'
dbpass() { docker exec $DBC printenv MARIADB_ROOT_PASSWORD; }
sqlx() { docker exec $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1 -e \"$2\""; }
sqlin() { docker exec -i $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1"; }
sqlq() { sqlx $DB "$1"; }
runweb() { local name=$1 port=$2; shift 2; docker run -d --rm --name "$name" --network $NET -p "$port:80" -v "$ROOT:/var/www/html" -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production -e DEVICE_CRED_KEY=$KEY -e DEVICE_RATE_PER_MINUTE=6000 -e ROBOFLOW_SERVER_URL=http://inference:9001 "$@" $IMG >/dev/null; }
waitweb() { for i in $(seq 1 40); do [ "$(curl -s -o /dev/null -w '%{http_code}' -m 2 "$1/login.html")" = 200 ] && return 0; sleep 0.5; done; echo "container at $1 did not start"; }
teardown() { docker stop $CONTAINERS >/dev/null 2>&1; sqlx "" "DROP DATABASE IF EXISTS $DB"; true; }
if [ "${1:-}" = teardown ]; then teardown; echo "torn down"; exit 0; fi
[ "${1:-}" = run ] || { echo "usage: bash tests/phase5.sh run|teardown"; exit 1; }
[ -f "$BACKUP_SQL" ] || { echo "no pre-migration backup found (BACKUP_SQL)"; exit 1; }
INF=$(docker ps --format '{{.Names}}' | grep -E 'inference-(gpu|cpu)' | head -1)
[ -n "$INF" ] || { echo "BLOCKER: the Roboflow inference container is not running (docker compose --profile inference-gpu up -d)"; exit 2; }
teardown
P=0; F=0
chk()  { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has()  { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.300s]\n' "$1" "$2" "$4" "$3";; esac; }
hasnt(){ case "$3" in *"$4"*) F=$((F+1)); printf 'FAIL %-5s %s [unexpectedly found: %s | in: %.200s]\n' "$1" "$2" "$4" "$3";; *) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; esac; }
JD=$(cygpath -m "$(mktemp -d)" 2>/dev/null || mktemp -d)
LIVE0=$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger),' ',(SELECT COUNT(*) FROM disposal_sessions))")
jget(){ printf '%s' "$1" | grep -o "\"$2\":\"[^\"]*\"" | head -1 | sed "s/\"$2\":\"//;s/\"$//"; }
eid(){ echo "ev-$(openssl rand -hex 8)"; }
sha(){ printf '%s' "$1" | openssl dgst -sha256 -r | cut -d' ' -f1; }
sreq(){ local uid=$1 sec=$2 body=$3 base=${4:-$DEV} ts=$(date +%s) n=$(openssl rand -hex 16)
  local sig=$(printf 'SEGBIN-HMAC-SHA256\n%s\n%s\n%s\n%s' "$uid" "$ts" "$n" "$(sha "$body")" | openssl dgst -sha256 -hmac "$sec" -r | cut -d' ' -f1)
  curl -s -m 20 -w '|%{http_code}' -H 'Content-Type: application/json' -H "X-Segbin-Device: $uid" -H "X-Segbin-Timestamp: $ts" -H "X-Segbin-Nonce: $n" -H "X-Segbin-Signature: $sig" --data-binary "$body" "$base/device_api.php"; }
jpost(){ curl -s -m 20 -b "$2" -c "$2" -H 'Content-Type: application/json' -d "$3" "$1"; }
login(){ jpost "$1/auth.php" "$2" "{\"action\":\"login\",\"id\":\"$3\",\"password\":\"$4\"}"; }
csrf_of(){ curl -s -m 20 -b "$2" -c "$2" "$1/$3" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
post(){ curl -s -o /dev/null -m 30 -b "$2" -c "$2" -w '%{http_code} %{redirect_url}' -d "csrf=$3&$5" "$1/$4"; }
code(){ curl -s -o /dev/null -m 20 -w '%{http_code}' "$@"; }
st(){ sqlq "SELECT state FROM disposal_sessions WHERE reference='$1'"; }
secret_of(){ grep 'Credential' | awk '{print $3}'; }
thr_clear(){ sqlq "DELETE FROM login_attempts" >/dev/null; }
pts(){ sqlq "SELECT points FROM users WHERE id=$1"; }
tap(){ sreq "$1" "$2" "{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"$3\"}" "${4:-$DEV}"; }
poll(){ sreq "$1" "$2" '{"op":"poll"}' "${3:-$DEV}"; }
ack(){ sreq "$1" "$2" "{\"op\":\"ack\",\"command_id\":\"$3\",\"result\":\"done\",\"position\":\"$4\",\"position_source\":\"simulated\"}"; }
verify(){ sreq "$1" "$2" "{\"op\":\"verify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$3\",\"compartment\":\"$4\",\"source\":\"simulated\"}"; }
cancel(){ sreq "$1" "$2" "{\"op\":\"cancel\",\"event_id\":\"$(eid)\",\"session_ref\":\"$3\"}" "${4:-$DEV}"; }
cmd_of(){ printf '%s' "$1" | grep -o '"command_id":"C[0-9a-f]*"' | head -1 | sed 's/.*:"//;s/"//'; }
simfill(){ local o='{' first=1 k p d; for kv in "$@"; do k=${kv%%=*}; p=${kv#*=}; [ $first = 1 ] || o="$o,"; first=0
  d=$(awk "BEGIN{printf \"%.1f\", 100-0.9*$p}"); o="$o\"$k\":{\"distance_cm\":[$d,$d,$d]}"; done; echo "$o}"; }
simread(){ sreq sim-esp32-01 $SB "{\"op\":\"reading\",\"event_id\":\"$(eid)\",\"source\":\"simulated\",\"compartments\":$(simfill "$@")}" >/dev/null; }
# kiosk "browser": cookie jar + the CSRF token kiosk.php hands to kiosk.js
kcsrf(){ curl -s -m 20 -b "$2" -c "$2" "$1/kiosk.php" | grep -o '"csrf":"[a-f0-9]*"' | head -1 | sed 's/.*:"//;s/"//'; }
kstate(){ curl -s -m 20 -b "$2" -c "$2" "$1/kiosk_api.php?state=1&cam=${3:-live}"; }
# frame <base> <jar> <csrf> <name> : posts the photo exactly like kiosk.js (JSON {"image": base64 JPEG}); -> body|http
frame(){ sleep 0.2; curl -s -m 40 -w '|%{http_code}' -b "$2" -c "$2" -H 'Content-Type: application/json' -H "X-CSRF-Token: $3" --data-binary "@$JD/$4.json" "$1/kiosk_api.php"; }
fcode(){ jget "$1" code; }
nopen(){ sqlq "SELECT COUNT(*) FROM device_commands c JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$1' AND c.action='open'"; }

# ------------------------------------------------------------------------------------------------------------------
echo "=== 0. Setup: real frames, scratch database (real pre-Phase-1 data) migrated to 004, devices"
docker exec $INF sh -c 'mkdir -p /tmp/p5f && cd /tmp/p5f && python3 -c "
import cv2
im = cv2.imread(\"/app/inference/models/sam3_3d/demo-data/train/IMG_6860_jpeg.rf.9fceef9265cef07f0cd4b339527a6756.jpg\")
cv2.imwrite(\"desk.jpg\", cv2.resize(im, (480, 640)))
c = im[1445:3250, 2580:3664]; cv2.imwrite(\"can.jpg\", cv2.resize(c, (0, 0), fx=0.5, fy=0.5))
cv2.imwrite(\"street.jpg\", cv2.imread(\"/opt/venv/lib/python3.12/site-packages/ultralytics/assets/bus.jpg\"))
"' 2>&1
for f in can desk street; do docker cp $INF:/tmp/p5f/$f.jpg $JD/$f.jpg >/dev/null; printf '{"image":"%s"}' "$(base64 -w0 $JD/$f.jpg)" > $JD/$f.json; done
printf '{"label":"recyclable","confidence":0.99,"category":"rec","image":"AAAA"}' > $JD/forged.json
chk S0 "test photos extracted from the inference image (can alone / desk with can + mug / street scene)" "3" "$(ls $JD/*.jpg | wc -l | tr -d ' ')"
sqlx "" "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sed "s/\`segbin_db\`/\`$DB\`/g" "$BACKUP_SQL" | sqlin ""
MIG(){ docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php "$@" 2>&1; }
o=$(MIG); has S1 "scratch DB migrated to 004 (no new migration in Phase 5)" "$o" "004"
HASH=$(docker run --rm $IMG php -r "echo password_hash('$STU', PASSWORD_DEFAULT);"); AHASH=$(docker run --rm $IMG php -r "echo password_hash('$ADM', PASSWORD_DEFAULT);")
sqlin $DB <<SQL
INSERT INTO users (id, full_name, rfid, email, password_hash, role, status, points, is_simulated) VALUES
 (601,'Ana Real','P5REAL01','ana@p5.local','$HASH','student','active',0,0),
 (609,'Ada Admin','P5ADMIN1','admin@p5.local','$AHASH','admin','active',0,0),
 (611,'Sam Sim','9000000501','sam@p5.local','$HASH','student','active',0,1);
INSERT INTO cards (rfid, label, role, status, is_simulated) VALUES ('P5REAL01','Ana','student','active',0),('9000000501','s','student','active',1);
SQL
runweb segbin-p5-dev 8121 -e APP_ENV=development; runweb segbin-p5-prod 8122; runweb segbin-p5-noinf 8123 -e APP_ENV=development -e ROBOFLOW_SERVER_URL=http://127.0.0.1:1
waitweb $DEV; waitweb $PROD; waitweb $NOINF
D(){ docker exec segbin-p5-dev php tools/device.php "$@" 2>&1; }
D seed-sim >/dev/null; D station-add ST-01 "Lobby bin" >/dev/null
D add ST-01 bin_controller "Lobby ESP32" --uid=esp32-st01 >/dev/null; D add ST-01 camera_kiosk "Lobby kiosk" --uid=kiosk-st01 >/dev/null
B1=$(D issue esp32-st01 | secret_of); D issue kiosk-st01 >/dev/null; SB=$(D rotate sim-esp32-01 | secret_of); D rotate sim-kiosk-01 >/dev/null
for u in esp32-st01 kiosk-st01 sim-esp32-01 sim-kiosk-01; do D enable $u >/dev/null; done
ST1=$(sqlq "SELECT id FROM stations WHERE code='ST-01'"); SIM1=$(sqlq "SELECT id FROM stations WHERE code='SIM-01'")
sqlq "UPDATE compartments SET empty_distance_cm=80, full_distance_cm=10 WHERE station_id=$ST1" >/dev/null
simread bio=30 non=30 rec=30
thr_clear; login $DEV $JD/adm.jar admin@p5.local "$ADM" >/dev/null; login $DEV $JD/stu.jar sam@p5.local "$STU" >/dev/null

echo "=== 1. Model output verified and mapped (real Roboflow workflow, real photos)"
TA=$(grep -o '"csrf":"[a-f0-9]*"' <(curl -s -b $JD/adm.jar $DEV/camera.php) | head -1 | sed 's/.*:"//;s/"//')
r=$(curl -s -m 40 -b $JD/adm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $TA" --data-binary @$JD/can.json $DEV/infer_api.php)
has M1 "admin Camera page (infer_api.php, refactored onto the shared inference_run): can -> recyclable" "$r" '"label":"recyclable"'
chk M1b "...exactly one detection" 1 "$(printf '%s' "$r" | grep -o '"label"' | wc -l | tr -d ' ')"
r=$(curl -s -m 40 -b $JD/adm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $TA" --data-binary @$JD/desk.json $DEV/infer_api.php)
chk M2 "desk photo: two items detected (can + mug)" 2 "$(printf '%s' "$r" | grep -o '"label"' | wc -l | tr -d ' ')"
r=$(curl -s -m 40 -b $JD/adm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $TA" --data-binary @$JD/street.json $DEV/infer_api.php)
has M3 "street scene (no waste): nothing detected" "$r" '"detections":[]'
o=$(docker exec segbin-p5-dev php -r 'define("NO_SESSION",1); require "config.php"; foreach (["biodegradable","non-biodegradable","recyclable","Biodegradable","glass"] as $l) echo $l, "=", classification_category($l) ?? "null", " ";')
chk M4 "the model's three classes map to the three compartments; anything else is unknown" "biodegradable=bio non-biodegradable=non recyclable=rec Biodegradable=bio glass=null " "$o"
chk M5 "student cannot use infer_api.php" 403 "$(code -b $JD/stu.jar -H 'Content-Type: application/json' -d '{"image":"AAAA"}' $DEV/infer_api.php)"

echo "=== 2. Pairing: no credential and no login in the kiosk browser"
r=$(curl -s -w '|%{http_code}' "$DEV/kiosk_api.php?state=1"); has P1 "unpaired browser: kiosk API refuses (401 not_paired)" "$r" '"code":"not_paired"'; has P1b "...401" "$r" '|401'
has P2 "unpaired kiosk.php asks for an administrator" "$(curl -s $DEV/kiosk.php)" "Kiosk not set up"
TS=$(csrf_of $DEV $JD/stu.jar user.php); chk P3 "student cannot pair a kiosk" 403 "$(code -b $JD/stu.jar -d "csrf=$TS&device=sim-kiosk-01" $DEV/kiosk.php)"
cp $JD/adm.jar $JD/k.jar; pg=$(curl -s -b $JD/k.jar -c $JD/k.jar $DEV/kiosk.php); has P4 "admin sees the pairing form with the active kiosk devices" "$pg" 'value="sim-kiosk-01"'
TK=$(printf '%s' "$pg" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
chk P5 "pairing without CSRF refused" 403 "$(code -b $JD/k.jar -c $JD/k.jar -d 'device=sim-kiosk-01' $DEV/kiosk.php)"
r=$(post $DEV $JD/k.jar "$TK" kiosk.php "device=sim-kiosk-01"); has P6 "pairing redirects to the kiosk" "$r" "302 "
chk P6b "...audited" 1 "$(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='kiosk_paired' AND target_id='sim-kiosk-01'")"
chk P7 "the kiosk browser is no longer logged in: admin pages redirect to login" 302 "$(code -b $JD/k.jar $DEV/admin.php)"
chk P7b "...and the Stations page too" 302 "$(code -b $JD/k.jar $DEV/stations.php)"
pg=$(curl -s -b $JD/k.jar -c $JD/k.jar $DEV/kiosk.php); has P8 "kiosk screen served" "$pg" 'window.KIOSK'; hasnt P8b "...no device credential or API key in the page" "$pg" 'api_key'
KT=$(kcsrf $DEV $JD/k.jar)
RFK=$(grep -E '^ROBOFLOW_API_KEY=' .env 2>/dev/null | cut -d= -f2-); [ -n "$RFK" ] && chk P8c "Roboflow API key never in kiosk page or API answers" 0 "$( (curl -s -b $JD/k.jar $DEV/kiosk.php; kstate $DEV $JD/k.jar) | grep -c -F "$RFK")"
r=$(curl -s -w '|%{http_code}' -b $JD/k.jar -H 'Content-Type: application/json' --data-binary @$JD/can.json $DEV/kiosk_api.php); has P9 "frame without the kiosk's CSRF token: 403" "$r" '|403'
r=$(curl -s -w '|%{http_code}' -b $JD/k.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $KT" --data-binary @$JD/can.json $PROD/kiosk_api.php); has P10 "the kiosk session is not valid on another server" "$r" '|401'

echo "=== 3. Idle: no detection without a valid RFID tap"
r=$(kstate $DEV $JD/k.jar); has I1 "state: station, inference ready, no session" "$r" '"session":null'; has I1b "...inference ready" "$r" '"state":"ready"'
r=$(frame $DEV $JD/k.jar $KT can); has I2 "frame while idle: not_detecting (the model is not even run)" "$r" '"code":"not_detecting"'; hasnt I2b "...no detections returned" "$r" '"detections"'
r=$(tap sim-esp32-01 $SB 9000000999); has I3 "unknown card refused by the bin -> still idle" "$(kstate $DEV $JD/k.jar)" '"session":null'

echo "=== 4. Essential workflow: tap -> automatic detection -> stable single item -> correct compartment -> verified deposit"
P0=$(pts 611)
r=$(tap sim-esp32-01 $SB 9000000501); REF=$(jget "$r" session_ref); has W1 "valid RFID tap starts a session" "$r" '"code":"session_started"'
r=$(kstate $DEV $JD/k.jar); has W2 "kiosk sees AWAITING_DETECTION and is told to detect (automatic start)" "$r" '"detect":true'; has W2b "...countdown" "$r" '"secs_left":'
r=$(frame $DEV $JD/k.jar $KT street); chk W3 "nothing in view: 'none', keeps detecting" none "$(fcode "$r")"
r=$(frame $DEV $JD/k.jar $KT desk); chk W4 "two items in view: 'multiple'" multiple "$(fcode "$r")"; has W4b "...student told one at a time" "$r" "One item at a time"
chk W5 "...neither used up a classification attempt; session still waiting" "AWAITING_DETECTION 0" "$(sqlq "SELECT CONCAT(state,' ',classify_attempts) FROM disposal_sessions WHERE reference='$REF'")"
r=$(frame $DEV $JD/k.jar $KT can); chk W6 "can, frame 1: stabilizing" stabilizing "$(fcode "$r")"; has W6b "...guess shown, 1/3" "$r" '"frames":1'
r=$(frame $DEV $JD/k.jar $KT can); has W7 "can, frame 2: stabilizing 2/3" "$r" '"frames":2'
r=$(frame $DEV $JD/k.jar $KT can); chk W8 "can, frame 3: accepted" accepted "$(fcode "$r")"; has W8b "...detection stops" "$r" '"detect":false'; has W8c "...instruction names the compartment" "$r" "Recyclable"
chk W9 "session: OPEN_REQUESTED, label from the model, category rec, source backend_inference" "OPEN_REQUESTED recyclable rec backend_inference" "$(sqlq "SELECT CONCAT_WS(' ',state,label,category,classification_source) FROM disposal_sessions WHERE reference='$REF'")"
chk W9b "...confidence is the lowest of the stable frames (>= 0.60)" 1 "$(sqlq "SELECT confidence >= 0.60 FROM disposal_sessions WHERE reference='$REF'")"
chk W10 "exactly one open command, for the Recyclable compartment (existing Phase 3 queue)" "1 rec" "$(nopen $REF) $(sqlq "SELECT m.category FROM device_commands c JOIN compartments m ON m.id=c.compartment_id JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$REF' AND c.action='open'")"
chk W11 "classification alone: no points, no deposit, no ledger row" "$P0 0 0" "$(pts 611) $(sqlq "SELECT COUNT(*) FROM deposits WHERE session_id=(SELECT id FROM disposal_sessions WHERE reference='$REF')") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE ref='earn:session:$REF'")"
r=$(frame $DEV $JD/k.jar $KT can); chk W12 "a further frame is not used (not_detecting)" not_detecting "$(fcode "$r")"
chk W12b "...still one open command, nothing re-classified" "1 OPEN_REQUESTED" "$(nopen $REF) $(st $REF)"
has W13 "kiosk state: OPEN_REQUESTED with the category" "$(kstate $DEV $JD/k.jar)" '"category_name":"Recyclable"'
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c open >/dev/null
has W14 "after the open ack: AWAITING_DEPOSIT shown, still no points" "$(kstate $DEV $JD/k.jar)" '"state":"AWAITING_DEPOSIT"'; chk W14b "...points unchanged" "$P0" "$(pts 611)"
verify sim-esp32-01 $SB $REF rec >/dev/null; c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c closed >/dev/null
chk W15 "verified deposit + lid closed: COMPLETED, points paid once through the ledger" "COMPLETED 1" "$(st $REF) $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE ref='earn:session:$REF'")"
chk W15b "...balance increased by the awarded points" "$(( P0 + $(sqlq "SELECT points_awarded FROM disposal_sessions WHERE reference='$REF'") ))" "$(pts 611)"
has W16 "kiosk shows the outcome with the points" "$(kstate $DEV $JD/k.jar)" '"state":"COMPLETED"'
sqlq "UPDATE disposal_sessions SET ended_at = ended_at - INTERVAL 30 SECOND WHERE reference='$REF'" >/dev/null
has W17 "a few seconds later the kiosk is reset for the next student" "$(kstate $DEV $JD/k.jar)" '"session":null'

echo "=== 5. Stability, confidence, unknown items"
r=$(tap sim-esp32-01 $SB 9000000501); REF=$(jget "$r" session_ref)
frame $DEV $JD/k.jar $KT can >/dev/null; frame $DEV $JD/k.jar $KT can >/dev/null; r=$(frame $DEV $JD/k.jar $KT desk); chk Q1 "2 stable frames then two items: multiple" multiple "$(fcode "$r")"
r=$(frame $DEV $JD/k.jar $KT can); has Q2 "...the stability count starts again (1/3)" "$r" '"frames":1'
r=$(frame $DEV $JD/k.jar $KT street); r=$(frame $DEV $JD/k.jar $KT can); has Q3 "an empty frame also restarts it" "$r" '"frames":1'
chk Q4 "...nothing accepted yet" "AWAITING_DETECTION 0" "$(st $REF) $(nopen $REF)"
cancel sim-esp32-01 $SB $REF >/dev/null; chk Q4b "(session cancelled by the bin)" CANCELLED "$(st $REF)"
sqlq "UPDATE settings SET v='95' WHERE k='classify_min_confidence'" >/dev/null
r=$(tap sim-esp32-01 $SB 9000000501); REF=$(jget "$r" session_ref)
for i in 1 2 3 4; do r=$(frame $DEV $JD/k.jar $KT can); done; chk Q5 "minimum confidence 95 %: the 93 % can is never accepted (low_confidence)" low_confidence "$(fcode "$r")"
chk Q5b "...no attempt used, nothing opened" "AWAITING_DETECTION 0 0" "$(st $REF) $(sqlq "SELECT classify_attempts FROM disposal_sessions WHERE reference='$REF'") $(nopen $REF)"
cancel sim-esp32-01 $SB $REF >/dev/null; sqlq "UPDATE settings SET v='60' WHERE k='classify_min_confidence'" >/dev/null
o=$(docker exec segbin-p5-dev php -r 'define("NO_SESSION",1); require "config.php"; require "lib/kiosk.php";
  $one = ["x"=>100,"y"=>100,"width"=>50,"height"=>80]; $j = kiosk_judge([["label"=>"glass","confidence"=>0.9]+$one], 0.6); echo $j["verdict"], ":", $j["category"] ?? "null", " ";
  $j = kiosk_judge([["label"=>"recyclable","confidence"=>0.9]+$one, ["label"=>"recyclable","confidence"=>0.7,"x"=>102,"y"=>101,"width"=>50,"height"=>80]], 0.6); echo $j["verdict"];')
chk Q6 "unit: unknown class is a candidate with no category (the backend refuses it); a duplicate box of one object is one item" "candidate:null candidate" "$o"
r=$(tap sim-esp32-01 $SB 9000000501); REF=$(jget "$r" session_ref)
o=$(docker exec segbin-p5-dev php -r 'define("NO_SESSION",1); require "config.php"; try { disposal_classify_backend((int)$argv[1], $argv[2], "glass", 0.95); } catch (DeviceError $e) { echo $e->codeName; }' $SIM1 $REF)
chk Q7 "stable unknown label reaching the backend: unknown_label, counts as an attempt, nothing opened" "unknown_label 1 0" "$o $(sqlq "SELECT classify_attempts FROM disposal_sessions WHERE reference='$REF'") $(nopen $REF)"
cancel sim-esp32-01 $SB $REF >/dev/null

echo "=== 6. Compartment availability (existing Phase 3/4 check)"
simread rec=95
r=$(tap sim-esp32-01 $SB 9000000501); REF=$(jget "$r" session_ref)
frame $DEV $JD/k.jar $KT can >/dev/null; frame $DEV $JD/k.jar $KT can >/dev/null; r=$(frame $DEV $JD/k.jar $KT can)
chk C1 "Recyclable full: compartment_unavailable, detection stops" "compartment_unavailable" "$(fcode "$r")"; has C1b "...detect false" "$r" '"detect":false'
chk C2 "...session REJECTED, no open command, no points" "REJECTED 0 $(pts 611)" "$(st $REF) $(nopen $REF) $(pts 611)"
has C3 "kiosk shows the refusal reason" "$(kstate $DEV $JD/k.jar)" '"end_reason":"compartment_unavailable"'
simread rec=5

echo "=== 7. Detection timeout"
r=$(tap sim-esp32-01 $SB 9000000501); REF=$(jget "$r" session_ref)
sqlq "UPDATE disposal_sessions SET deadline_at = NOW() - INTERVAL 1 SECOND WHERE reference='$REF'" >/dev/null; docker exec segbin-p5-dev php tools/housekeeping.php >/dev/null 2>&1
chk T1 "deadline passed: EXPIRED (classification_timeout) by the scheduler job" "EXPIRED classification_timeout" "$(sqlq "SELECT CONCAT(state,' ',end_reason) FROM disposal_sessions WHERE reference='$REF'")"
r=$(frame $DEV $JD/k.jar $KT can); chk T2 "...frames are no longer used" not_detecting "$(fcode "$r")"
has T3 "...kiosk shows the timeout" "$(kstate $DEV $JD/k.jar)" '"end_reason":"classification_timeout"'; chk T3b "...nothing opened" 0 "$(nopen $REF)"

echo "=== 8. Inference server unavailable, camera disconnected, forged input"
cp $JD/adm.jar $JD/n.jar; thr_clear; login $NOINF $JD/n.jar admin@p5.local "$ADM" >/dev/null; TN=$(csrf_of $NOINF $JD/n.jar kiosk.php); post $NOINF $JD/n.jar "$TN" kiosk.php "device=sim-kiosk-01" >/dev/null; NT=$(kcsrf $NOINF $JD/n.jar)
r=$(kstate $NOINF $JD/n.jar); has N1 "inference down: kiosk state says unavailable" "$r" '"state":"unavailable"'
r=$(tap sim-esp32-01 $SB 9000000501); REF=$(jget "$r" session_ref)
r=$(frame $NOINF $JD/n.jar $NT can); has N2 "frame: 503 inference_unavailable" "$r" '"code":"inference_unavailable"'; has N2b "...HTTP 503" "$r" '|503'
chk N3 "...session untouched (no attempt, nothing opened)" "AWAITING_DETECTION 0 0" "$(st $REF) $(sqlq "SELECT classify_attempts FROM disposal_sessions WHERE reference='$REF'") $(nopen $REF)"
chk N4 "...reported as a kiosk fault in the device registry + evidence trail" "inference_unavailable 1" "$(sqlq "SELECT fault_status FROM devices WHERE device_uid='sim-kiosk-01'") $(sqlq "SELECT COUNT(*) > 0 FROM disposal_events WHERE code='faults_reported' AND device_id=(SELECT id FROM devices WHERE device_uid='sim-kiosk-01')")"
kstate $DEV $JD/k.jar disconnected >/dev/null
chk N5 "camera disconnected: reported as a kiosk fault" camera_disconnected "$(sqlq "SELECT fault_status FROM devices WHERE device_uid='sim-kiosk-01'")"
chk N5b "...session not advanced (nothing can open without the camera)" "AWAITING_DETECTION 0" "$(st $REF) $(nopen $REF)"
kstate $DEV $JD/k.jar live >/dev/null; chk N6 "camera back: fault cleared" "" "$(sqlq "SELECT fault_status FROM devices WHERE device_uid='sim-kiosk-01'")"
r=$(frame $DEV $JD/k.jar $KT forged); has N7 "a browser-sent label/category is never used (forged body -> bad_frame 400)" "$r" '"code":"bad_frame"'; chk N7b "...session untouched" "AWAITING_DETECTION 0" "$(st $REF) $(nopen $REF)"
r=$(sreq kiosk-st01 "$(D rotate kiosk-st01 | secret_of)" "{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"recyclable\",\"confidence\":0.99,\"source\":\"camera\"}")
has N8 "device API still refuses labels from a physical kiosk (501 backend_inference_required)" "$r" '"code":"backend_inference_required"'
cancel sim-esp32-01 $SB $REF >/dev/null
D disable sim-kiosk-01 --reason="p5 test" >/dev/null
r=$(curl -s -w '|%{http_code}' -b $JD/k.jar "$DEV/kiosk_api.php?state=1"); has N9 "device disabled on Stations and devices: kiosk stops at once (403 kiosk_disabled)" "$r" '"code":"kiosk_disabled"'
has N9b "...kiosk.php shows out of service" "$(curl -s -b $JD/k.jar $DEV/kiosk.php)" "out of service"
D enable sim-kiosk-01 >/dev/null; has N10 "re-enabled: same screen works again" "$(kstate $DEV $JD/k.jar)" '"ok":true'

echo "=== 9. Production: physical station, real card, real model; real accounts still cannot earn"
thr_clear; login $PROD $JD/pa.jar admin@p5.local "$ADM" >/dev/null; pg=$(curl -s -b $JD/pa.jar -c $JD/pa.jar $PROD/kiosk.php)
hasnt X1 "production pairing list hides simulated kiosks" "$pg" 'sim-kiosk-01'; has X1b "...lists the physical one" "$pg" 'kiosk-st01'
TP=$(printf '%s' "$pg" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
r=$(post $PROD $JD/pa.jar "$TP" kiosk.php "device=sim-kiosk-01"); has X2 "pairing a simulated kiosk by direct POST: refused in production" "$r" "err="
thr_clear; login $PROD $JD/pa.jar admin@p5.local "$ADM" >/dev/null; TP=$(csrf_of $PROD $JD/pa.jar kiosk.php); post $PROD $JD/pa.jar "$TP" kiosk.php "device=kiosk-st01" >/dev/null; PT=$(kcsrf $PROD $JD/pa.jar)
sreq esp32-st01 $B1 "{\"op\":\"reading\",\"event_id\":\"$(eid)\",\"source\":\"ultrasonic\",\"compartments\":{\"bio\":{\"distance_cm\":60},\"non\":{\"distance_cm\":60},\"rec\":{\"distance_cm\":60}}}" $PROD >/dev/null
r=$(tap esp32-st01 $B1 P5REAL01 $PROD); REF=$(jget "$r" session_ref); has X3 "real card tapped at the physical bin" "$r" '"code":"session_started"'
frame $PROD $JD/pa.jar $PT can >/dev/null; frame $PROD $JD/pa.jar $PT can >/dev/null; r=$(frame $PROD $JD/pa.jar $PT can)
chk X4 "real model, 3 stable frames: accepted on the physical station" accepted "$(fcode "$r")"
chk X5 "...OPEN_REQUESTED for rec via backend_inference, availability from the ultrasonic reading" "OPEN_REQUESTED rec backend_inference reported:ultrasonic" "$(sqlq "SELECT CONCAT_WS(' ',state,category,classification_source,availability_basis) FROM disposal_sessions WHERE reference='$REF'")"
chk X6 "...no points and no deposit for the real student" "0 0" "$(pts 601) $(sqlq "SELECT COUNT(*) FROM deposits WHERE user_id=601")"
c=$(cmd_of "$(poll esp32-st01 $B1 $PROD)"); sreq esp32-st01 $B1 "{\"op\":\"ack\",\"command_id\":\"$c\",\"result\":\"done\",\"position\":\"open\",\"position_source\":\"lid_sensor\"}" $PROD >/dev/null
r=$(sreq esp32-st01 $B1 "{\"op\":\"verify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"compartment\":\"rec\",\"source\":\"camera\"}" $PROD)
chk X7 "camera as deposit 'verification' is not trusted: still no points" "0" "$(pts 601)"; hasnt X7b "...not recorded as trusted" "$(sqlq "SELECT verification_trusted FROM disposal_sessions WHERE reference='$REF'")" "1"

echo "=== Z. Final"
r=$(docker exec segbin-p5-dev php tools/reconcile.php 2>&1); has Z1 "scratch DB reconciliation consistent" "$r" "consistent"
chk Z2 "live database unchanged" "$LIVE0" "$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger),' ',(SELECT COUNT(*) FROM disposal_sessions))")"
for p in lib/kiosk.php inference_config.php; do chk Z3 "/$p not served" 403 "$(code $DEV/$p)"; done

teardown >/dev/null
echo "----"; echo "Phase 5: $P passed, $F failed"
[ $F = 0 ]
