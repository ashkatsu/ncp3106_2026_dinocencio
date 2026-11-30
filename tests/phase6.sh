#!/usr/bin/env bash
# Phase 6 end-to-end test: RFID -> AI detection -> availability -> servo command -> verified deposit -> closure -> points,
# then rewards, full-bin reports and the false-report penalty, plus the essential failure paths. Same harness as tests/phase5.sh:
# THROW-AWAY container, SCRATCH database, real HMAC-signed device requests, REAL Roboflow model on real photos.
# Not covered here (no hardware attached): physical ESP32, servo, lid sensor, ultrasonic sensor, RFID reader and the live webcam;
# the bin side is the signed simulated ESP32 (sim-esp32-01), frames are posted exactly as kiosk.js posts them.
#     bash tests/phase6.sh run | teardown        Port: 8131 (development)
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=segbin-web; DBC=ncp3106_2026_dinocencio-db-1
DB=segbin_p6_t; DEV=http://localhost:8131
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"
CONTAINERS="segbin-p6-dev"
KEY=$(openssl rand -hex 32)
ADM='Adm1n-Passw0rd'; STU='Stud3nt-Passw0rd'
dbpass() { docker exec $DBC printenv MARIADB_ROOT_PASSWORD; }
sqlx() { docker exec $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1 -e \"$2\""; }
sqlin() { docker exec -i $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1"; }
sqlq() { sqlx $DB "$1"; }
runweb() { local name=$1 port=$2; shift 2; docker run -d --rm --name "$name" --network $NET -p "$port:80" -v "$ROOT:/var/www/html" -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=development -e DEVICE_CRED_KEY=$KEY -e DEVICE_RATE_PER_MINUTE=6000 -e ROBOFLOW_SERVER_URL=http://inference:9001 "$@" $IMG >/dev/null; }
waitweb() { for i in $(seq 1 40); do [ "$(curl -s -o /dev/null -w '%{http_code}' -m 2 "$1/login.html")" = 200 ] && return 0; sleep 0.5; done; echo "container at $1 did not start"; }
teardown() { docker stop $CONTAINERS >/dev/null 2>&1; sqlx "" "DROP DATABASE IF EXISTS $DB"; true; }
if [ "${1:-}" = teardown ]; then teardown; echo "torn down"; exit 0; fi
[ "${1:-}" = run ] || { echo "usage: bash tests/phase6.sh run|teardown"; exit 1; }
[ -f "$BACKUP_SQL" ] || { echo "no pre-migration backup found (BACKUP_SQL)"; exit 1; }
INF=$(docker ps --format '{{.Names}}' | grep -E 'inference-(gpu|cpu)' | head -1)
[ -n "$INF" ] || { echo "BLOCKER: the Roboflow inference container is not running (docker compose --profile inference-gpu up -d)"; exit 2; }
teardown
P=0; F=0
chk()  { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has()  { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.300s]\n' "$1" "$2" "$4" "$3";; esac; }
JD=$(cygpath -m "$(mktemp -d)" 2>/dev/null || mktemp -d)
LIVE0=$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger),' ',(SELECT COUNT(*) FROM disposal_sessions),' ',(SELECT COUNT(*) FROM alerts),' ',(SELECT COUNT(*) FROM redeems))")
jget(){ printf '%s' "$1" | grep -o "\"$2\":\"[^\"]*\"" | head -1 | sed "s/\"$2\":\"//;s/\"$//"; }
eid(){ echo "ev-$(openssl rand -hex 8)"; }
sha(){ printf '%s' "$1" | openssl dgst -sha256 -r | cut -d' ' -f1; }
sreq(){ local uid=$1 sec=$2 body=$3 ts=$(date +%s) n=$(openssl rand -hex 16)
  local sig=$(printf 'SEGBIN-HMAC-SHA256\n%s\n%s\n%s\n%s' "$uid" "$ts" "$n" "$(sha "$body")" | openssl dgst -sha256 -hmac "$sec" -r | cut -d' ' -f1)
  curl -s -m 20 -w '|%{http_code}' -H 'Content-Type: application/json' -H "X-Segbin-Device: $uid" -H "X-Segbin-Timestamp: $ts" -H "X-Segbin-Nonce: $n" -H "X-Segbin-Signature: $sig" --data-binary "$body" "$DEV/device_api.php"; }
jpost(){ curl -s -m 20 -b "$2" -c "$2" -H 'Content-Type: application/json' -d "$3" "$1"; }
login(){ jpost "$DEV/auth.php" "$1" "{\"action\":\"login\",\"id\":\"$2\",\"password\":\"$3\"}"; }
csrf_of(){ curl -s -m 20 -b "$1" -c "$1" "$DEV/$2" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
post(){ curl -s -o /dev/null -m 30 -b "$1" -c "$1" -w '%{http_code} %{redirect_url}' -d "csrf=$2&$4" "$DEV/$3"; }
st(){ sqlq "SELECT state FROM disposal_sessions WHERE reference='$1'"; }
secret_of(){ grep 'Credential' | awk '{print $3}'; }
thr_clear(){ sqlq "DELETE FROM login_attempts" >/dev/null; }
pts(){ sqlq "SELECT points FROM users WHERE id=$1"; }
SAM=611
tap(){ sreq sim-esp32-01 $SB "{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"$1\"}"; }
poll(){ sreq sim-esp32-01 $SB '{"op":"poll"}'; }
cmd_of(){ printf '%s' "$1" | grep -o '"command_id":"C[0-9a-f]*"' | head -1 | sed 's/.*:"//;s/"//'; }
ack(){ sreq sim-esp32-01 $SB "{\"op\":\"ack\",\"command_id\":\"$1\",\"result\":\"done\",\"position\":\"$2\",\"position_source\":\"simulated\"}"; }
verify(){ sreq sim-esp32-01 $SB "{\"op\":\"verify\",\"event_id\":\"${3:-$(eid)}\",\"session_ref\":\"$1\",\"compartment\":\"$2\",\"source\":\"simulated\"}"; }
cancel(){ sreq sim-esp32-01 $SB "{\"op\":\"cancel\",\"event_id\":\"$(eid)\",\"session_ref\":\"$1\"}" >/dev/null; }
simfill(){ local o='{' first=1 k p d; for kv in "$@"; do k=${kv%%=*}; p=${kv#*=}; [ $first = 1 ] || o="$o,"; first=0
  d=$(awk "BEGIN{printf \"%.1f\", 100-0.9*$p}"); o="$o\"$k\":{\"distance_cm\":[$d,$d,$d]}"; done; echo "$o}"; }
simread(){ sreq sim-esp32-01 $SB "{\"op\":\"reading\",\"event_id\":\"$(eid)\",\"source\":\"simulated\",\"compartments\":$(simfill "$@")}" >/dev/null; }
kcsrf(){ curl -s -m 20 -b $JD/k.jar -c $JD/k.jar "$DEV/kiosk.php" | grep -o '"csrf":"[a-f0-9]*"' | head -1 | sed 's/.*:"//;s/"//'; }
kstate(){ curl -s -m 20 -b $JD/k.jar -c $JD/k.jar "$DEV/kiosk_api.php?state=1&cam=live"; }
frame(){ sleep 0.2; curl -s -m 40 -w '|%{http_code}' -b $JD/k.jar -c $JD/k.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $KT" --data-binary "@$JD/$1.json" "$DEV/kiosk_api.php"; }
fcode(){ jget "$1" code; }
nopen(){ sqlq "SELECT COUNT(*) FROM device_commands c JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$1' AND c.action='open'"; }
opencat(){ sqlq "SELECT m.category FROM device_commands c JOIN compartments m ON m.id=c.compartment_id JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$1' AND c.action='open'"; }
earned(){ sqlq "SELECT COUNT(*) FROM points_ledger WHERE ref='earn:session:$1'"; }
# backend classification: the call kiosk_frame() makes once a model label is stable (no real photo of bio / non items available)
bclass(){ docker exec segbin-p6-dev php -r 'define("NO_SESSION",1); require "config.php"; try { echo disposal_classify_backend((int)$argv[1], $argv[2], $argv[3], (float)$argv[4])["code"]; } catch (DeviceError $e) { echo $e->codeName; }' $SIM1 "$1" "$2" "${3:-0.90}" 2>&1; }
# servo + bin side after an accepted item: open ack, verified deposit in <cat>, close ack
deposit(){ local c; c=$(cmd_of "$(poll)"); ack $c open >/dev/null; verify $1 $2 >/dev/null; c=$(cmd_of "$(poll)"); ack $c closed >/dev/null; }

# ------------------------------------------------------------------------------------------------------------------
echo "=== 0. Setup: real frames, scratch DB (real pre-Phase-1 data) migrated, simulated station + kiosk, rewards"
docker exec $INF sh -c 'mkdir -p /tmp/p6f && cd /tmp/p6f && python3 -c "
import cv2
im = cv2.imread(\"/app/inference/models/sam3_3d/demo-data/train/IMG_6860_jpeg.rf.9fceef9265cef07f0cd4b339527a6756.jpg\")
c = im[1445:3250, 2580:3664]; cv2.imwrite(\"can.jpg\", cv2.resize(c, (0, 0), fx=0.5, fy=0.5))
cv2.imwrite(\"street.jpg\", cv2.imread(\"/opt/venv/lib/python3.12/site-packages/ultralytics/assets/bus.jpg\"))
"' 2>&1
for f in can street; do docker cp $INF:/tmp/p6f/$f.jpg $JD/$f.jpg >/dev/null; printf '{"image":"%s"}' "$(base64 -w0 $JD/$f.jpg)" > $JD/$f.json; done
sqlx "" "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sed "s/\`segbin_db\`/\`$DB\`/g" "$BACKUP_SQL" | sqlin ""
o=$(docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php 2>&1); has S0 "scratch DB migrated to 004" "$o" "004"
HASH=$(docker run --rm $IMG php -r "echo password_hash('$STU', PASSWORD_DEFAULT);"); AHASH=$(docker run --rm $IMG php -r "echo password_hash('$ADM', PASSWORD_DEFAULT);")
sqlin $DB <<SQL
INSERT INTO users (id, full_name, rfid, email, password_hash, role, status, points, is_simulated) VALUES
 (609,'Ada Admin','P6ADMIN1','admin@p6.local','$AHASH','admin','active',0,0),
 (611,'Sam Sim','9000000601','sam@p6.local','$HASH','student','active',0,1),
 (612,'Dee Disabled','9000000602','dee@p6.local','$HASH','student','disabled',0,1),
 (613,'Ian Inactivecard','9000000603','ian@p6.local','$HASH','student','active',0,1);
INSERT INTO cards (rfid, label, role, status, is_simulated) VALUES ('9000000601','s','student','active',1),('9000000602','d','student','active',1),('9000000603','i','student','inactive',1);
SQL
runweb segbin-p6-dev 8131; waitweb $DEV
D(){ docker exec segbin-p6-dev php tools/device.php "$@" 2>&1; }
D seed-sim >/dev/null; SB=$(D rotate sim-esp32-01 | secret_of); D rotate sim-kiosk-01 >/dev/null
for u in sim-esp32-01 sim-kiosk-01; do D enable $u >/dev/null; done
SIM1=$(sqlq "SELECT id FROM stations WHERE code='SIM-01'")
docker exec segbin-p6-dev php tools/seed_dev_rewards.php >/dev/null
# opening balance 50 through the ledger (the only way a balance changes)
docker exec segbin-p6-dev php -r 'define("NO_SESSION",1); require "config.php"; tx(function ($pdo) { $u = lock_user($pdo, 611); ledger_post($pdo, $u, "adjustment", 50, "test:p6:seed", ["reason" => "test opening balance"]); });' >/dev/null
chk S1 "Sam starts with 50 points; dev reward Ballpen (50) seeded" "50 50" "$(pts $SAM) $(sqlq "SELECT cost FROM rewards WHERE code='dev_ballpen'")"
simread bio=30 non=30 rec=30
thr_clear; login $JD/adm.jar admin@p6.local "$ADM" >/dev/null; login $JD/sam.jar sam@p6.local "$STU" >/dev/null
login $JD/k.jar admin@p6.local "$ADM" >/dev/null; TK=$(csrf_of $JD/k.jar kiosk.php); post $JD/k.jar "$TK" kiosk.php "device=sim-kiosk-01" >/dev/null; KT=$(kcsrf)
has S2 "kiosk paired, inference server ready" "$(kstate)" '"state":"ready"'

echo "=== 1. Recyclable, full loop with the REAL model: RFID -> detection -> availability -> servo -> verified deposit -> closure -> points"
P0=$(pts $SAM)
r=$(tap 9000000601); REF=$(jget "$r" session_ref); has E1 "valid RFID tap starts a session" "$r" '"code":"session_started"'
has E2 "kiosk is told to detect" "$(kstate)" '"detect":true'
frame can >/dev/null; frame can >/dev/null; r=$(frame can); chk E3 "3 stable frames of a can: accepted" accepted "$(fcode "$r")"
chk E4 "label from the model, source backend_inference, availability from the bin reading" "OPEN_REQUESTED recyclable rec backend_inference reported:simulated" "$(sqlq "SELECT CONCAT_WS(' ',state,label,category,classification_source,availability_basis) FROM disposal_sessions WHERE reference='$REF'")"
chk E5 "exactly one servo open command, for the Recyclable compartment" "1 rec" "$(nopen $REF) $(opencat $REF)"
chk E6 "no points before the deposit" "$P0 0" "$(pts $SAM) $(earned $REF)"
c=$(cmd_of "$(poll)"); r=$(ack $c open); chk E7 "servo open acknowledged: AWAITING_DEPOSIT" AWAITING_DEPOSIT "$(st $REF)"
r=$(verify $REF bio); has E8 "deposit reported in the WRONG compartment: refused" "$r" '"code":"wrong_compartment"'
VE=$(eid); r=$(verify $REF rec $VE); has E9 "deposit verified in the opened compartment" "$r" '"code":"deposit_verified"'
c=$(cmd_of "$(poll)"); chk E10 "server queued the servo close command" "1" "$(sqlq "SELECT COUNT(*) FROM device_commands WHERE command_id='$c' AND action='close'")"
r=$(ack $c closed); chk E11 "lid closed: COMPLETED, +10 through the ledger, one deposit row" "COMPLETED $((P0+10)) 1 1" "$(st $REF) $(pts $SAM) $(earned $REF) $(sqlq "SELECT COUNT(*) FROM deposits WHERE session_id=(SELECT id FROM disposal_sessions WHERE reference='$REF')")"
has E12 "kiosk shows the outcome" "$(kstate)" '"state":"COMPLETED"'
P1=$(pts $SAM)
echo "--- duplicate points"
r=$(verify $REF rec $VE); r2=$(verify $REF rec); r3=$(ack $c closed)
has D1 "verify retried with the same event_id: answered from the store" "$r" '"replayed_event":true'
has D2 "new verify after completion: session_ended" "$r2" '"code":"session_ended"'; has D3 "close ack repeated: duplicate_ack" "$r3" '"code":"duplicate_ack"'
o=$(docker exec segbin-p6-dev php -r 'define("NO_SESSION",1); require "config.php"; try { disposal_classify_backend((int)$argv[1], $argv[2], "recyclable", 0.95); } catch (DeviceError $e) { echo $e->codeName; }' $SIM1 $REF)
chk D4 "re-classifying a finished session: session_ended" session_ended "$o"
chk D5 "...balance and ledger unchanged (paid exactly once)" "$P1 1" "$(pts $SAM) $(earned $REF)"
sqlq "UPDATE disposal_sessions SET ended_at = ended_at - INTERVAL 30 SECOND WHERE reference='$REF'" >/dev/null

echo "=== 2. Biodegradable and Non-biodegradable (backend entry point used by the kiosk after a stable detection)"
o=$(docker exec segbin-p6-dev php -r 'define("NO_SESSION",1); require "config.php"; require "lib/kiosk.php"; $b=["x"=>100,"y"=>100,"width"=>50,"height"=>80];
  foreach (["biodegradable","non-biodegradable"] as $l) { $j = kiosk_judge([["label"=>$l,"confidence"=>0.9]+$b], 0.6); echo $j["verdict"], ":", $j["category"], " "; }')
chk B0 "kiosk judge maps a single model detection of each class to its compartment" "candidate:bio candidate:non " "$o"
for pair in "biodegradable bio 5" "non-biodegradable non 3"; do set -- $pair; P0=$(pts $SAM)
  r=$(tap 9000000601); REF=$(jget "$r" session_ref)
  chk B1 "$1: accepted, one open command for $2" "open_requested 1 $2" "$(bclass $REF $1) $(nopen $REF) $(opencat $REF)"
  deposit $REF $2
  chk B2 "$1: verified deposit + closure -> COMPLETED, +$3 once" "COMPLETED $((P0+$3)) 1" "$(st $REF) $(pts $SAM) $(earned $REF)"
  sqlq "UPDATE disposal_sessions SET ended_at = ended_at - INTERVAL 30 SECOND WHERE reference='$REF'" >/dev/null
done
chk B3 "Sam's deposits: one per category, ledger = balance" "bio:1 non:1 rec:1 68" "$(sqlq "SELECT GROUP_CONCAT(CONCAT(actual,':',n) ORDER BY actual SEPARATOR ' ') FROM (SELECT actual, COUNT(*) n FROM deposits WHERE user_id=$SAM GROUP BY actual) x") $(sqlq "SELECT SUM(delta) FROM points_ledger WHERE user_id=$SAM")"

echo "=== 3. Invalid RFID"
for c in "9000000999 card_not_registered" "9000000602 account_disabled" "9000000603 card_inactive" "P6ADMIN1 card_not_allowed_here" "ab invalid_uid"; do set -- $c
  chk R1 "card $1 refused" "$2" "$(jget "$(tap $1)" code)"; done
chk R2 "...no session opened by any invalid card" 0 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE user_id IN (609,612,613)")"
has R3 "...kiosk still idle" "$(kstate)" '"session":null'
r=$(frame can); chk R4 "frame without a valid tap is not run through the model" not_detecting "$(fcode "$r")"

echo "=== 4. Full bin"
simread rec=95; P0=$(pts $SAM)
r=$(tap 9000000601); REF=$(jget "$r" session_ref)
frame can >/dev/null; frame can >/dev/null; r=$(frame can)
chk F1 "Recyclable 95% full: compartment_unavailable (real model detection)" compartment_unavailable "$(fcode "$r")"
chk F2 "...REJECTED, no servo command, no points" "REJECTED 0 $P0" "$(st $REF) $(nopen $REF) $(pts $SAM)"
simread rec=5

echo "=== 5. Failed detection"
r=$(tap 9000000601); REF=$(jget "$r" session_ref)
r=$(frame street); chk X1 "nothing recognisable in view: 'none', no attempt used" "none 0" "$(fcode "$r") $(sqlq "SELECT classify_attempts FROM disposal_sessions WHERE reference='$REF'")"
o="$(bclass $REF glass) $(bclass $REF glass) $(bclass $REF glass)"
chk X2 "unknown label 3 times: refused each time" "unknown_label unknown_label unknown_label" "$o"
chk X3 "...session REJECTED (classification_failed), nothing opened, no points" "REJECTED classification_failed 0 $P0" "$(sqlq "SELECT CONCAT(state,' ',end_reason) FROM disposal_sessions WHERE reference='$REF'") $(nopen $REF) $(pts $SAM)"
r=$(tap 9000000601); REF=$(jget "$r" session_ref)
sqlq "UPDATE disposal_sessions SET deadline_at = NOW() - INTERVAL 1 SECOND WHERE reference='$REF'" >/dev/null; docker exec segbin-p6-dev php tools/housekeeping.php >/dev/null 2>&1
chk X4 "no item shown before the deadline: EXPIRED (classification_timeout)" "EXPIRED classification_timeout 0" "$(sqlq "SELECT CONCAT(state,' ',end_reason) FROM disposal_sessions WHERE reference='$REF'") $(nopen $REF)"

echo "=== 6. Missing deposit"
r=$(tap 9000000601); REF=$(jget "$r" session_ref); bclass $REF recyclable >/dev/null
c=$(cmd_of "$(poll)"); ack $c open >/dev/null
sqlq "UPDATE disposal_sessions SET deadline_at = NOW() - INTERVAL 1 SECOND WHERE reference='$REF'" >/dev/null; docker exec segbin-p6-dev php tools/housekeeping.php >/dev/null 2>&1
chk M1 "deposit window passed: server asks the servo to close" "CLOSE_REQUESTED deposit_timeout" "$(sqlq "SELECT CONCAT(state,' ',close_reason) FROM disposal_sessions WHERE reference='$REF'")"
c=$(cmd_of "$(poll)"); ack $c closed >/dev/null
chk M2 "closed with no verified deposit: EXPIRED, 0 points, no deposit, no ledger row" "EXPIRED deposit_not_verified $P0 0 0" "$(sqlq "SELECT CONCAT(state,' ',end_reason) FROM disposal_sessions WHERE reference='$REF'") $(pts $SAM) $(sqlq "SELECT COUNT(*) FROM deposits WHERE session_id=(SELECT id FROM disposal_sessions WHERE reference='$REF')") $(earned $REF)"
chk M3 "station released for the next student" 0 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE active_station=$SIM1")"

echo "=== 7. Full-bin reports and the false-report penalty"
simread bio=30 non=30 rec=30; TS=$(csrf_of $JD/sam.jar user.php); TD=$(csrf_of $JD/adm.jar admin.php)
r=$(post $JD/sam.jar "$TS" user_action.php "act=send_alert&station=$SIM1&bin=bio"); has G1 "student reports the Biodegradable compartment" "$r" "msg=Report+FR-"
RV=$(sqlq "SELECT id FROM alerts WHERE user_id=$SAM AND bin='bio' ORDER BY id DESC LIMIT 1")
r=$(post $JD/sam.jar "$TS" user_action.php "act=send_alert&station=$SIM1&bin=bio"); has G2 "duplicate pending report refused" "$r" "already+have+a+pending+report"
P0=$(pts $SAM)
post $JD/adm.jar "$TD" admin_action.php "act=report&decision=confirm&id=$RV" >/dev/null; r=$(post $JD/adm.jar "$TD" admin_action.php "act=report&decision=resolve&id=$RV&note=bin+emptied")
has G3 "admin confirms and resolves a valid report" "$r" "Resolved"; chk G4 "...no deduction" "$P0 0" "$(pts $SAM) $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty'")"
post $JD/sam.jar "$TS" user_action.php "act=send_alert&station=$SIM1&bin=non" >/dev/null
RF=$(sqlq "SELECT id FROM alerts WHERE user_id=$SAM AND bin='non' ORDER BY id DESC LIMIT 1")
r=$(post $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$RF&evidence=Checked+SIM-01+in+person%2C+non+30%25&note=deliberate+false+report&checked=1&confirmed=1")
has G5 "confirmed deliberate false report: penalty applied (dev default 10)" "$r" "deducted+10"
r=$(post $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$RF&evidence=Checked+again+later&note=second+try&checked=1&confirmed=1"); has G6 "second penalty for the same report refused" "$r" "err="
chk G7 "balance -10 exactly once" "$((P0-10)) 1" "$(pts $SAM) $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty' AND user_id=$SAM")"

echo "=== 8. Rewards with the earned points"
P0=$(pts $SAM); TS=$(csrf_of $JD/sam.jar user.php)
r=$(post $JD/sam.jar "$TS" user_action.php "act=redeem&reward=dev_ballpen&rk=$(openssl rand -hex 16)"); has W1 "student redeems Ballpen (50)" "$r" "msg="
RD=$(sqlq "SELECT id FROM redeems WHERE user_id=$SAM ORDER BY id DESC LIMIT 1")
chk W2 "points reserved through the ledger, request pending" "$((P0-50)) pending" "$(pts $SAM) $(sqlq "SELECT status FROM redeems WHERE id=$RD")"
r=$(post $JD/sam.jar "$TS" user_action.php "act=redeem&reward=dev_ballpen&rk=$(openssl rand -hex 16)"); has W3 "second Ballpen with $((P0-50)) points: refused" "$r" "enough+available+points"
post $JD/adm.jar "$TD" admin_action.php "act=approve&id=$RD" >/dev/null; r=$(post $JD/adm.jar "$TD" admin_action.php "act=claim&id=$RD"); has W4 "admin approves and marks it claimed" "$r" "msg="
chk W5 "...claimed, balance unchanged by approval/claim" "claimed $((P0-50))" "$(sqlq "SELECT status FROM redeems WHERE id=$RD") $(pts $SAM)"

echo "=== Z. Final"
chk Z1 "Sam's balance = sum of ledger rows: 50 + 10 + 5 + 3 - 10 - 50 = 8" "8 8" "$(pts $SAM) $(sqlq "SELECT SUM(delta) FROM points_ledger WHERE user_id=$SAM")"
r=$(docker exec segbin-p6-dev php tools/reconcile.php 2>&1); has Z2 "scratch DB reconciliation consistent" "$r" "consistent"
chk Z3 "no negative balances" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE points < 0")"
chk Z4 "live database unchanged" "$LIVE0" "$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger),' ',(SELECT COUNT(*) FROM disposal_sessions),' ',(SELECT COUNT(*) FROM alerts),' ',(SELECT COUNT(*) FROM redeems))")"
teardown >/dev/null
echo "----"; echo "Phase 6: $P passed, $F failed"
[ $F = 0 ]
