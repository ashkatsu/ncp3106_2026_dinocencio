#!/usr/bin/env bash
# Phase 4 acceptance tests: ultrasonic monitoring, full-bin reports, administrator review and the false-report penalty.
# Real HTTP requests (HMAC-signed device requests built by openssl like the firmware will, logged-in browser forms with CSRF)
# against THROW-AWAY containers and a SCRATCH database. The live database is only read (final check). No physical sensor.
#     bash tests/phase4.sh run | teardown
# Ports: 8111 development, 8112 production. Needs docker, curl, openssl. Same harness as tests/phase3.sh.
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=segbin-web; DBC=ncp3106_2026_dinocencio-db-1
DB=segbin_p4_t; DEV=http://localhost:8111; PROD=http://localhost:8112
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"
CONTAINERS="segbin-p4-dev segbin-p4-prod"
KEY=$(openssl rand -hex 32)   # DEVICE_CRED_KEY of the test installation (never the live one)
ADM='Adm1n-Passw0rd'; STU='Stud3nt-Passw0rd'
dbpass() { docker exec $DBC printenv MARIADB_ROOT_PASSWORD; }
sqlx() { docker exec $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1 -e \"$2\""; }
sqlin() { docker exec -i $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1"; }
sqlq() { sqlx $DB "$1"; }
runweb() { local name=$1 port=$2; shift 2; docker run -d --rm --name "$name" --network $NET -p "$port:80" -v "$ROOT:/var/www/html" -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production -e DEVICE_CRED_KEY=$KEY -e DEVICE_RATE_PER_MINUTE=6000 "$@" $IMG >/dev/null; }
waitweb() { for i in $(seq 1 40); do [ "$(curl -s -o /dev/null -w '%{http_code}' -m 2 "$1/login.html")" = 200 ] && return 0; sleep 0.5; done; echo "container at $1 did not start"; }
teardown() { docker stop $CONTAINERS >/dev/null 2>&1; sqlx "" "DROP DATABASE IF EXISTS $DB"; true; }
if [ "${1:-}" = teardown ]; then teardown; echo "torn down"; exit 0; fi
[ "${1:-}" = run ] || { echo "usage: bash tests/phase4.sh run|teardown"; exit 1; }
[ -f "$BACKUP_SQL" ] || { echo "no pre-migration backup found (BACKUP_SQL)"; exit 1; }
teardown
P=0; F=0
chk()  { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has()  { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.300s]\n' "$1" "$2" "$4" "$3";; esac; }
hasnt(){ case "$3" in *"$4"*) F=$((F+1)); printf 'FAIL %-5s %s [unexpectedly found: %s | in: %.200s]\n' "$1" "$2" "$4" "$3";; *) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; esac; }
JD=$(cygpath -m "$(mktemp -d)" 2>/dev/null || mktemp -d)
LIVE0=$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger),' ',(SELECT COUNT(*) FROM alerts))")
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
comps(){ sqlq "SELECT GROUP_CONCAT(CONCAT(category,':',availability,':',IFNULL(fill_pct,'-'),IF(sensor_error='','',CONCAT(':',sensor_error))) ORDER BY id SEPARATOR ' ') FROM compartments WHERE station_id=(SELECT id FROM stations WHERE code='$1')"; }
# reading <uid> <secret> <source> <compartments-json> [base]
reading(){ sreq "$1" "$2" "{\"op\":\"reading\",\"event_id\":\"$(eid)\",\"source\":\"$3\",\"compartments\":$4}" "${5:-$DEV}"; }
# simulated station SIM-01 (simulator calibration 100 / 10 cm): fill p% -> distance 100 - 0.9 p
simfill(){ local o='{' first=1 k p d; for kv in "$@"; do k=${kv%%=*}; p=${kv#*=}; [ $first = 1 ] || o="$o,"; first=0
  if [ "$p" = err ]; then o="$o\"$k\":{\"error\":\"echo_timeout\"}"; else d=$(awk "BEGIN{printf \"%.1f\", 100-0.9*$p}"); o="$o\"$k\":{\"distance_cm\":[$d,$d,$d]}"; fi; done; echo "$o}"; }
tap(){ sreq "$1" "$2" "{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"$3\"}" "${4:-$DEV}"; }
classify(){ sreq "$1" "$2" "{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$3\",\"label\":\"$4\",\"confidence\":0.93,\"source\":\"simulated\"}" "${5:-$DEV}"; }
poll(){ sreq "$1" "$2" '{"op":"poll"}' "${3:-$DEV}"; }
ack(){ sreq "$1" "$2" "{\"op\":\"ack\",\"command_id\":\"$3\",\"result\":\"done\",\"position\":\"$4\",\"position_source\":\"simulated\"}"; }
verify(){ sreq "$1" "$2" "{\"op\":\"verify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$3\",\"compartment\":\"$4\",\"source\":\"simulated\"}"; }
cmd_of(){ printf '%s' "$1" | grep -o '"command_id":"C[0-9a-f]*"' | head -1 | sed 's/.*:"//;s/"//'; }
rid(){ sqlq "SELECT id FROM alerts WHERE reference='$1'"; }
lastref(){ sqlq "SELECT reference FROM alerts WHERE user_id=$1 ORDER BY id DESC LIMIT 1"; }
# a fresh, valid ST-01 reading: every compartment 60 cm = 29 % Available (readings expire after 300 s)
fresh1(){ reading esp32-st01 $B1 ultrasonic '{"bio":{"distance_cm":60},"non":{"distance_cm":60},"rec":{"distance_cm":60}}' >/dev/null; }

# ------------------------------------------------------------------------------------------------------------------
echo "=== 0. Setup: scratch database (real pre-Phase-1 data), migrations to 003, an old-style alert, then 004"
sqlx "" "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sed "s/\`segbin_db\`/\`$DB\`/g" "$BACKUP_SQL" | sqlin ""
MIG(){ docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php "$@" 2>&1; }
o=$(MIG --to=003); has S0 "migrated to 003 (Phase 3 state)" "$o" "003 applied"
HASH=$(docker run --rm $IMG php -r "echo password_hash('$STU', PASSWORD_DEFAULT);"); AHASH=$(docker run --rm $IMG php -r "echo password_hash('$ADM', PASSWORD_DEFAULT);")
sqlin $DB <<SQL
INSERT INTO users (id, full_name, rfid, email, password_hash, role, status, points, is_simulated) VALUES
 (501,'Ana Real','P4REAL01','ana@p4.local','$HASH','student','active',0,0),
 (502,'Ben Low','P4REAL02','ben@p4.local','$HASH','student','active',0,0),
 (503,'Cora Zero','P4REAL03','cora@p4.local','$HASH','student','active',0,0),
 (504,'Dan Prod','P4REAL04','dan@p4.local','$HASH','student','active',0,0),
 (505,'Eve Sensor','P4REAL05','eve@p4.local','$HASH','student','active',0,0),
 (509,'Ada Admin','P4ADMIN1','admin@p4.local','$AHASH','admin','active',0,0),
 (511,'Sam Sim','9000000401','sam@p4.local','$HASH','student','active',0,1);
INSERT INTO cards (rfid, label, role, status, is_simulated) VALUES ('P4REAL01','Ana','student','active',0),('9000000401','s','student','active',1);
INSERT INTO alerts (user_id, user_name, bin, status) VALUES (503,'Cora Zero','non','open'),(503,'Cora Zero','rec','emptied');
SQL
o=$(MIG); has S1 "migration 004 applied on top of 003" "$o" "004 applied"
chk S1b "old open alert became a pending report (reference, pending key); history kept" "FR-L 503:0:non open 2" "$(sqlq "SELECT CONCAT(LEFT(reference,4),' ',pending_key,' ',status) FROM alerts WHERE bin='non'") $(sqlq "SELECT COUNT(*) FROM alerts WHERE user_id=503")"
o=$(MIG); has S1c "running the migration again changes nothing" "$o" "004 already applied"
o=$(MIG --status); has S1d "schema status shows 004 applied" "$o" "004  004_phase4_ultrasonic_reports.sql"
# opening balances through the ledger (the only way a balance changes): Ana 50, Ben 4, Cora 0, Dan 30, Eve 20, Sam 30
docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=development $IMG php -r 'define("NO_SESSION",1); require "config.php";
  foreach ([501 => 50, 502 => 4, 504 => 30, 505 => 20, 511 => 30] as $id => $p) tx(function ($pdo) use ($id, $p) { $u = lock_user($pdo, $id); ledger_post($pdo, $u, "adjustment", $p, "test:p4:seed:$id", ["reason" => "test opening balance"]); });' >/dev/null
chk S2 "test balances" "50 4 0 30 20 30" "$(pts 501) $(pts 502) $(pts 503) $(pts 504) $(pts 505) $(pts 511)"
runweb segbin-p4-dev 8111 -e APP_ENV=development; runweb segbin-p4-prod 8112
waitweb $DEV; waitweb $PROD
D(){ docker exec segbin-p4-dev php tools/device.php "$@" 2>&1; }
D seed-sim >/dev/null; D station-add ST-01 "Lobby bin" >/dev/null; D station-add ST-02 "Uncalibrated bin" >/dev/null
D add ST-01 bin_controller "Lobby ESP32" --uid=esp32-st01 >/dev/null; D add ST-01 camera_kiosk "Lobby kiosk" --uid=kiosk-st01 >/dev/null; D add ST-02 bin_controller "ESP32 2" --uid=esp32-st02 >/dev/null
B1=$(D issue esp32-st01 | secret_of); K1=$(D issue kiosk-st01 | secret_of); B2=$(D issue esp32-st02 | secret_of); SB=$(D rotate sim-esp32-01 | secret_of); SK=$(D rotate sim-kiosk-01 | secret_of)
for u in esp32-st01 kiosk-st01 esp32-st02 sim-esp32-01 sim-kiosk-01; do D enable $u >/dev/null; done
chk S3 "physical stations start uncalibrated; the simulated one has the simulator's values" "0 3" "$(sqlq "SELECT COUNT(*) FROM compartments m JOIN stations s ON s.id=m.station_id WHERE s.is_simulated=0 AND m.empty_distance_cm IS NOT NULL") $(sqlq "SELECT COUNT(*) FROM compartments m JOIN stations s ON s.id=m.station_id WHERE s.code='SIM-01' AND m.empty_distance_cm=100 AND m.full_distance_cm=10")"
ST1=$(sqlq "SELECT id FROM stations WHERE code='ST-01'"); SIM1=$(sqlq "SELECT id FROM stations WHERE code='SIM-01'")
thr_clear; login $DEV $JD/adm.jar admin@p4.local "$ADM" >/dev/null; TA=$(csrf_of $DEV $JD/adm.jar stations.php)
for c in bio non rec; do post $DEV $JD/adm.jar "$TA" station_action.php "act=calibrate&code=ST-01&cat=$c&empty=80&full=10" >/dev/null; done
r=$(post $DEV $JD/adm.jar "$TA" station_action.php "act=calibrate&code=ST-01&cat=bio&empty=30&full=28"); has S4 "calibration needs at least 5 cm between empty and full" "$r" "err="
chk S4b "admin calibrated ST-01 from the Stations page (test values 80 / 10 cm), audited" "3 3" "$(sqlq "SELECT COUNT(*) FROM compartments WHERE station_id=$ST1 AND empty_distance_cm=80 AND full_distance_cm=10") $(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='compartment_calibrated'")"

echo "=== 1. Valid ultrasonic readings update the correct compartment"
r=$(reading esp32-st01 $B1 ultrasonic '{"bio":{"distance_cm":[60,60.2,59.8]},"non":{"distance_cm":15}}'); has U1 "signed reading accepted" "$r" '"code":"reading_recorded"'
chk U2 "bio 60 cm -> 29% Available, non 15 cm -> 93% Full, rec untouched (no reading)" "bio:available:29 non:full:93 rec:unknown:-" "$(comps ST-01)"
chk U3 "one history row per reported compartment" 2 "$(sqlq "SELECT COUNT(*) FROM bin_readings WHERE station_id=$ST1")"
reading esp32-st01 $B1 ultrasonic '{"rec":{"distance_cm":[60,60,6]}}' >/dev/null; chk U4 "stabilisation: one spike among 3 samples is ignored (median)" "rec:available:29" "$(comps ST-01 | awk '{print $3}')"
reading esp32-st01 $B1 ultrasonic '{"rec":{"distance_cm":[60,-1,999]}}' >/dev/null; chk U5 "most samples invalid -> Sensor error (unstable readings)" "rec:fault:-:unstable_readings" "$(comps ST-01 | awk '{print $3}')"
reading esp32-st01 $B1 ultrasonic '{"rec":{"error":"timeout"}}' >/dev/null; chk U6 "firmware-reported sensor error -> Sensor error" "rec:fault:-:sensor:timeout" "$(comps ST-01 | awk '{print $3}')"
reading esp32-st01 $B1 ultrasonic '{"rec":{"distance_cm":500}}' >/dev/null; chk U7 "distance far beyond the calibrated depth -> Sensor error (out of range)" "rec:fault:-:out_of_range" "$(comps ST-01 | awk '{print $3}')"
reading esp32-st02 $B2 ultrasonic '{"bio":{"distance_cm":40}}' >/dev/null; chk U8 "uncalibrated compartment never guesses: Sensor error (not calibrated)" "bio:fault:-:not_calibrated" "$(comps ST-02 | awk '{print $1}')"
B0=$(sqlq "SELECT COUNT(*) FROM bin_readings")
r=$(curl -s -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"op":"reading","event_id":"ev-unsigned-01","source":"ultrasonic","compartments":{"bio":{"distance_cm":79}}}' $DEV/device_api.php); has U9 "unsigned reading: 401" "$r" '|401'
r=$(reading esp32-st01 $(openssl rand -hex 32) ultrasonic '{"bio":{"distance_cm":79}}'); has U9b "wrong secret: 401" "$r" '|401'
r=$(reading esp32-st01 $B1 simulated '{"bio":{"distance_cm":79}}'); has U10 "physical device claiming a simulated source: refused" "$r" '"code":"unknown_source"'
r=$(reading kiosk-st01 $K1 ultrasonic '{"bio":{"distance_cm":79}}'); has U11 "camera kiosk cannot send readings" "$r" '"code":"wrong_device_type"'
r=$(sreq esp32-st01 $B1 "{\"op\":\"availability\",\"event_id\":\"$(eid)\",\"source\":\"ultrasonic\",\"compartments\":{\"bio\":\"available\"}}"); has U12 "physical device cannot assert a status itself (server computes it)" "$r" '"code":"use_reading"'
chk U13 "...none of the refused requests changed anything" "$B0 bio:available:29" "$(sqlq "SELECT COUNT(*) FROM bin_readings") $(comps ST-01 | awk '{print $1}')"
E=$(eid); b="{\"op\":\"reading\",\"event_id\":\"$E\",\"source\":\"ultrasonic\",\"compartments\":{\"bio\":{\"distance_cm\":61}}}"; sreq esp32-st01 $B1 "$b" >/dev/null; r=$(sreq esp32-st01 $B1 "$b")
has U14 "a retried reading (same event_id) is answered from the store, recorded once" "$r" '"replayed_event":true'; chk U14b "...one history row" $((B0+1)) "$(sqlq "SELECT COUNT(*) FROM bin_readings")"

echo "=== 2/3. Full, invalid, missing and stale readings prevent opening"
reading sim-esp32-01 $SB simulated "$(simfill bio=30 non=30 rec=95)" >/dev/null
chk V0 "SIM-01 readings: rec 95% Full" "bio:available:30 non:available:30 rec:full:95" "$(comps SIM-01)"
r=$(tap sim-esp32-01 $SB 9000000401); REF=$(jget "$r" session_ref); r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle')
has V1 "Full compartment: refused (compartment_unavailable)" "$r" '"code":"compartment_unavailable"'; has V1b "...basis availability_full" "$r" 'availability_full'
chk V1c "...session REJECTED and NO open command queued" "REJECTED 0" "$(st $REF) $(sqlq "SELECT COUNT(*) FROM device_commands c JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$REF'")"
r=$(tap esp32-st01 $B1 P4REAL01); REFP=$(jget "$r" session_ref); reading esp32-st01 $B1 ultrasonic '{"rec":{"distance_cm":12}}' >/dev/null
o=$(docker exec segbin-p4-dev php -r 'define("NO_SESSION",1); require "config.php"; try { echo json_encode(disposal_classify_backend((int)$argv[1], $argv[2], "Plastic bottle", 0.95)); } catch (DeviceError $e) { echo $e->codeName, " ", json_encode($e->extra); }' $ST1 $REFP 2>&1)
has V2 "physical station, real ultrasonic path: Full compartment refused too" "$o" "availability_full"
reading sim-esp32-01 $SB simulated "$(simfill rec=err)" >/dev/null
r=$(tap sim-esp32-01 $SB 9000000401); REF=$(jget "$r" session_ref); r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle'); has V3 "Sensor error: refused" "$r" 'availability_fault'
reading sim-esp32-01 $SB simulated "$(simfill rec=30)" >/dev/null; sqlq "UPDATE compartments SET availability_at = NOW() - INTERVAL 301 SECOND WHERE station_id=$SIM1 AND category='rec'" >/dev/null
r=$(tap sim-esp32-01 $SB 9000000401); REF=$(jget "$r" session_ref); r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle'); has V4 "stale reading (older than 300 s = Offline): refused" "$r" 'availability_stale'
sqlq "UPDATE compartments SET availability='unknown', availability_at=NULL, fill_pct=NULL WHERE station_id=$SIM1 AND category='rec'" >/dev/null
r=$(tap sim-esp32-01 $SB 9000000401); REF=$(jget "$r" session_ref); r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle'); has V5 "missing reading (never reported): refused" "$r" 'availability_unknown'
pg=$(curl -s -b $JD/adm.jar $DEV/admin.php); has V6 "admin dashboard shows the four statuses with fill level and last reading" "$pg" "93% full, last reading"; has V6b "...Sensor error shown" "$pg" "Sensor error"; has V6c "...Offline shown" "$pg" ">Offline<"

echo "=== 4. Emptying restores availability only after valid readings"
reading sim-esp32-01 $SB simulated "$(simfill rec=95)" >/dev/null
TD=$(csrf_of $DEV $JD/adm.jar admin.php); post $DEV $JD/adm.jar "$TD" admin_action.php "act=empty&bin=rec&station=SIM-01" >/dev/null
chk E1 "admin 'Done emptying' alone does not reopen it (the sensor still says Full)" "rec:full:95" "$(comps SIM-01 | awk '{print $3}')"
reading sim-esp32-01 $SB simulated "$(simfill rec=85)" >/dev/null; chk E2 "85% (below Full, above the release level): stays Full (hysteresis)" "rec:full:85" "$(comps SIM-01 | awk '{print $3}')"
reading sim-esp32-01 $SB simulated "$(simfill rec=5)" >/dev/null; chk E3 "5% after emptying: Available again" "rec:available:5" "$(comps SIM-01 | awk '{print $3}')"
r=$(tap sim-esp32-01 $SB 9000000401); REF=$(jget "$r" session_ref); r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle'); has E4 "...and the compartment opens normally again" "$r" '"code":"open_requested"'
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c open >/dev/null; verify sim-esp32-01 $SB $REF rec >/dev/null; c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c closed >/dev/null
chk E5 "complete disposal after emptying: COMPLETED, points through the ledger (14: existing workflow)" "COMPLETED 40" "$(st $REF) $(pts 511)"
reading sim-esp32-01 $SB simulated "$(simfill rec=85)" >/dev/null; chk E6 "rising to 85% from Available stays Available (below the 90% Full level)" "rec:available:85" "$(comps SIM-01 | awk '{print $3}')"
o=$(docker exec segbin-p4-dev php -r 'define("NO_SESSION",1); require "config.php"; try { settings_save(["fill_full_percent" => "70", "fill_release_percent" => "75"]); echo "saved"; } catch (LedgerError $e) { echo $e->getMessage(); }' 2>&1); has E7 "thresholds configurable, but release must stay below Full" "$o" "must be lower"

echo "=== 5/6. Students submit full-bin reports; duplicate pending reports are prevented"
fresh1; thr_clear; login $DEV $JD/ana.jar ana@p4.local "$STU" >/dev/null; TS=$(csrf_of $DEV $JD/ana.jar user.php)
pg=$(curl -s -b $JD/ana.jar $DEV/user.php); has R0 "student sees the sensor status of the physical bin" "$pg" "29% full"; hasnt R0b "...and not the simulated station" "$pg" "SIM-01"
r=$(post $DEV $JD/ana.jar "$TS" user_action.php "act=send_alert&station=$ST1&bin=bio"); has R1 "student reports the Biodegradable compartment of ST-01" "$r" "msg=Report+FR-"
REP1=$(lastref 501)
chk R2 "report records student, compartment, station, time and the reading at that moment" "501 bio $ST1 open available 29 1" "$(sqlq "SELECT CONCAT_WS(' ', user_id, bin, station_id, status, sensor_status, sensor_fill_pct, created_at IS NOT NULL AND sensor_reading_at IS NOT NULL) FROM alerts WHERE reference='$REP1'")"
chk R3 "a report does NOT change the sensor status" "bio:available:29" "$(comps ST-01 | awk '{print $1}')"
r=$(post $DEV $JD/ana.jar "$TS" user_action.php "act=send_alert&station=$ST1&bin=bio"); has R4 "second pending report for the same compartment: refused" "$r" "already+have+a+pending+report"
for i in 1 2 3 4; do thr_clear; login $DEV $JD/ana$i.jar ana@p4.local "$STU" >/dev/null; T[$i]=$(csrf_of $DEV $JD/ana$i.jar user.php); done
for i in 1 2 3 4; do curl -s -o /dev/null -b $JD/ana$i.jar -d "csrf=${T[$i]}&act=send_alert&station=$ST1&bin=non" $DEV/user_action.php & done; wait
chk R5 "4 simultaneous reports for another compartment from 4 sessions: exactly 1 pending" 1 "$(sqlq "SELECT COUNT(*) FROM alerts WHERE user_id=501 AND bin='non' AND status='open'")"
r=$(post $DEV $JD/ana.jar "$TS" user_action.php "act=send_alert&station=$ST1&bin=xyz"); has R6 "unknown compartment refused" "$r" "err="
r=$(post $DEV $JD/ana.jar "$TS" user_action.php "act=send_alert&station=$SIM1&bin=rec"); has R7 "a real student cannot report on a simulated station" "$r" "err=Choose+a+bin+station"
pg=$(curl -s -b $JD/ana.jar $DEV/user.php); has R8 "student sees report status and history" "$pg" "$REP1"; has R8b "...with the pending status" "$pg" "Pending review"
REPN=$(sqlq "SELECT reference FROM alerts WHERE user_id=501 AND bin='non' AND status='open'")
r=$(post $DEV $JD/ana.jar "$TS" user_action.php "act=cancel_alert&id=$(rid $REPN)"); has R9 "student cancels a pending report" "$r" "msg=Report+cancelled"
r=$(post $DEV $JD/ana.jar "$TS" user_action.php "act=send_alert&station=$ST1&bin=non"); has R9b "...and may report that compartment again afterwards" "$r" "msg=Report+FR-"

echo "=== 7. Valid reports: no deduction"
REPV=$(lastref 501); B=$(pts 501)
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=confirm&id=$(rid $REPV)"); has P1 "admin confirms a valid report" "$r" "Confirmed+full"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=resolve&id=$(rid $REPV)&note=bin+emptied"); has P2 "...and resolves it after emptying" "$r" "Resolved"
chk P3 "valid report: no points deducted, no penalty row, audited" "$B 0 1 1" "$(pts 501) $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty'") $(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='report_confirmed' AND target_id='$REPV'") $(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='report_emptied' AND target_id='$REPV'")"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$(rid $REPV)&evidence=checked+the+bin+at+10am&note=not+full&checked=1&confirmed=1"); has P4 "a resolved (valid) report can no longer be turned into a penalty" "$r" "not+possible+any+more"

echo "=== 8/9/10. Confirmed deliberate false report: correct deduction, once, never negative"
ID1=$(rid $REP1)
for q in "evidence=checked+the+bin+at+10am&note=not+full&confirmed=1" "evidence=checked+the+bin+at+10am&note=not+full&checked=1" "note=not+full&checked=1&confirmed=1&evidence=short" "evidence=checked+the+bin+at+10am&checked=1&confirmed=1"; do
  r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$ID1&$q"); has P5 "missing confirmation / in-person check / evidence / reason: refused" "$r" "err="; done
chk P5b "...nothing deducted by the refused attempts" "50 0" "$(pts 501) $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty'")"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$ID1&evidence=Checked+ST-01+at+10%3A05%2C+bio+half+empty%3B+sensor+30%25&note=Reported+a+half-empty+bin+three+times+as+a+prank&checked=1&confirmed=1")
has P6 "confirmed deliberate false report with evidence and reason: penalty applied" "$r" "deducted+10"
chk P7 "50 points - 10 (development default) = 40" 40 "$(pts 501)"
chk P8 "ledger penalty row: -10, requested 10, reason names the report" "-10 10 1" "$(sqlq "SELECT CONCAT_WS(' ', delta, requested, reason LIKE '%$REP1%') FROM points_ledger WHERE kind='penalty' AND user_id=501")"
chk P9 "report marked false_report with evidence and the ledger row; audited (decision + penalty)" "false_report 1 1 1" "$(sqlq "SELECT CONCAT_WS(' ', status, evidence <> '', penalty_ledger_id = (SELECT id FROM points_ledger WHERE kind='penalty' AND user_id=501)) FROM alerts WHERE id=$ID1") $(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='penalty_applied' AND detail LIKE '%$REP1%' AND detail LIKE '%evidence%'")"
pg=$(curl -s -b $JD/ana.jar $DEV/user.php); has P10 "student's points history shows the deduction and the reason" "$pg" "three times as a prank"; has P10b "...and the report status" "$pg" "Confirmed false report"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$ID1&evidence=Checked+ST-01+again+later&note=second+try&checked=1&confirmed=1"); has P11 "second penalty for the same report: refused" "$r" "err="
TP=$(csrf_of $DEV $JD/adm.jar points.php)
r=$(post $DEV $JD/adm.jar "$TP" points.php "act=penalty&user_id=501&type=false_report&incident=$REP1&reason=manual+duplicate+attempt&confirmed=1"); has P12 "...also through the manual penalty form (same report reference)" "$r" "already+recorded"
# 3 administrator sessions decide the same report at the same moment
fresh1; thr_clear; login $DEV $JD/ben.jar ben@p4.local "$STU" >/dev/null; post $DEV $JD/ben.jar "$(csrf_of $DEV $JD/ben.jar user.php)" user_action.php "act=send_alert&station=$ST1&bin=rec" >/dev/null
REPB=$(lastref 502); IDB=$(rid $REPB)
chk P13 "Ben's report was taken while the sensor showed Available" "available" "$(sqlq "SELECT sensor_status FROM alerts WHERE id=$IDB")"
for i in 1 2 3; do thr_clear; login $DEV $JD/adm$i.jar admin@p4.local "$ADM" >/dev/null; AT[$i]=$(csrf_of $DEV $JD/adm$i.jar admin.php); done
for i in 1 2 3; do curl -s -o /dev/null -b $JD/adm$i.jar -d "csrf=${AT[$i]}&act=report&decision=false_report&id=$IDB&evidence=Checked+the+bin+in+person&note=deliberate+false+report&checked=1&confirmed=1" $DEV/admin_action.php & done; wait
chk P14 "3 simultaneous penalty decisions: exactly one penalty row" 1 "$(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty' AND user_id=502")"
chk P15 "Ben had 4 points: 10 requested, 4 deducted, balance 0 (never negative)" "-4 10 0" "$(sqlq "SELECT CONCAT_WS(' ', delta, requested) FROM points_ledger WHERE kind='penalty' AND user_id=502") $(pts 502)"
thr_clear; login $DEV $JD/cora.jar cora@p4.local "$STU" >/dev/null; post $DEV $JD/cora.jar "$(csrf_of $DEV $JD/cora.jar user.php)" user_action.php "act=send_alert&station=$ST1&bin=bio" >/dev/null
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$(rid $(lastref 503))&evidence=Checked+the+bin+in+person&note=deliberate+false+report&checked=1&confirmed=1"); has P16 "student with 0 points: penalty recorded as 0 deducted" "$r" "deducted+0"
chk P17 "...balance stays 0; no negative balance anywhere" "0 0" "$(pts 503) $(sqlq "SELECT COUNT(*) FROM users WHERE points < 0")"

echo "=== 11. Sensor faults and missing evidence never penalise"
fresh1; reading esp32-st01 $B1 ultrasonic '{"rec":{"error":"timeout"}}' >/dev/null
thr_clear; login $DEV $JD/eve.jar eve@p4.local "$STU" >/dev/null; TE=$(csrf_of $DEV $JD/eve.jar user.php)
post $DEV $JD/eve.jar "$TE" user_action.php "act=send_alert&station=$ST1&bin=rec" >/dev/null; REPF=$(lastref 505)
chk N1 "report taken while the sensor had an error records 'fault'" fault "$(sqlq "SELECT sensor_status FROM alerts WHERE reference='$REPF'")"
pg=$(curl -s -b $JD/adm.jar $DEV/admin.php); has N2 "admin page offers no penalty for it" "$pg" "No penalty possible: the sensor showed Sensor error"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$(rid $REPF)&evidence=Checked+the+bin+in+person&note=deliberate&checked=1&confirmed=1"); has N3 "...and a direct POST is refused (sensor malfunction: no deduction)" "$r" "err=No+penalty"
sqlq "UPDATE compartments SET availability_at = NOW() - INTERVAL 1 HOUR WHERE station_id=$ST1 AND category='non'" >/dev/null
post $DEV $JD/eve.jar "$TE" user_action.php "act=send_alert&station=$ST1&bin=non" >/dev/null; REPO=$(lastref 505)
chk N4 "report while the sensor was offline records 'offline' and no fill level" "offline NULL" "$(sqlq "SELECT CONCAT_WS(' ', sensor_status, IFNULL(sensor_fill_pct,'NULL')) FROM alerts WHERE reference='$REPO'")"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$(rid $REPO)&evidence=Checked+the+bin+in+person&note=deliberate&checked=1&confirmed=1"); has N5 "offline sensor (insufficient evidence): penalty refused" "$r" "err=No+penalty"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=dismiss&id=$(rid $REPF)&reason_code=sensor_fault"); has N6 "dismissed as sensor fault" "$r" "Dismissed"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=dismiss&id=$(rid $REPO)&reason_code=insufficient_evidence&note=sensor+offline"); has N6b "dismissed for insufficient evidence" "$r" "No+points+were+deducted"
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=dismiss&id=$(rid $REPO)"); has N6c "dismiss needs a reason" "$r" "err="
chk N7 "Eve keeps all 20 points; still exactly 3 penalties in total (all three administrator-confirmed)" "20 3" "$(pts 505) $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty'")"
chk N8 "no penalty without an administrator actor (nothing automatic)" 0 "$(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty' AND actor_user_id IS NULL")"

echo "=== 12. Unauthorized users cannot manage reports or issue penalties"
fresh1; thr_clear; login $DEV $JD/dan.jar dan@p4.local "$STU" >/dev/null; post $DEV $JD/dan.jar "$(csrf_of $DEV $JD/dan.jar user.php)" user_action.php "act=send_alert&station=$ST1&bin=bio" >/dev/null; IDD=$(rid $(lastref 504))
TU=$(csrf_of $DEV $JD/ana.jar user.php)
chk A1 "student: confirm a report -> 403" 403 "$(post $DEV $JD/ana.jar "$TU" admin_action.php "act=report&decision=confirm&id=$IDD" | cut -d' ' -f1)"
chk A2 "student: confirm a false report (penalty) -> 403" 403 "$(post $DEV $JD/ana.jar "$TU" admin_action.php "act=report&decision=false_report&id=$IDD&evidence=xxxxxxxxxxxx&note=xxxxxx&checked=1&confirmed=1" | cut -d' ' -f1)"
chk A3 "student: Done emptying -> 403" 403 "$(post $DEV $JD/ana.jar "$TU" admin_action.php "act=empty&bin=bio&station=ST-01" | cut -d' ' -f1)"
chk A4 "student: calibrate a compartment -> 403" 403 "$(post $DEV $JD/ana.jar "$TU" station_action.php "act=calibrate&code=ST-01&cat=bio&empty=50&full=5" | cut -d' ' -f1)"
chk A5 "student: manual penalty form -> 403" 403 "$(post $DEV $JD/ana.jar "$TU" points.php "act=penalty&user_id=504&type=false_report&incident=X1234&reason=xxxxxx&confirmed=1" | cut -d' ' -f1)"
r=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -d "act=report&decision=confirm&id=$IDD" $DEV/admin_action.php); has A6 "anonymous: sent to the login page" "$r" "login.html"
chk A7 "admin without the CSRF token -> 403" 403 "$(post $DEV $JD/adm.jar "bad" admin_action.php "act=report&decision=confirm&id=$IDD" | cut -d' ' -f1)"
r=$(post $DEV $JD/dan.jar "$(csrf_of $DEV $JD/dan.jar user.php)" user_action.php "act=cancel_alert&id=$ID1"); has A8 "a student cannot cancel someone else's report" "$r" "err="
chk A9 "...nothing changed: Dan's report pending, Dan 30 points, calibration intact" "open 30 80.0" "$(sqlq "SELECT status FROM alerts WHERE id=$IDD") $(pts 504) $(sqlq "SELECT empty_distance_cm FROM compartments WHERE station_id=$ST1 AND category='bio'")"

echo "=== Production: administrator-configured penalty amount"
thr_clear; login $PROD $JD/padm.jar admin@p4.local "$ADM" >/dev/null; TPA=$(csrf_of $PROD $JD/padm.jar admin.php)
r=$(post $PROD $JD/padm.jar "$TPA" admin_action.php "act=report&decision=false_report&id=$IDD&evidence=Checked+the+bin+in+person&note=deliberate+false+report&checked=1&confirmed=1"); has Q1 "production, amount not configured: refused (no development default)" "$r" "not+configured"
r=$(post $PROD $JD/padm.jar "$(csrf_of $PROD $JD/padm.jar points.php)" points.php "act=settings&penalty_false_report=15"); has Q2 "administrator sets the production penalty to 15" "$r" "msg=Settings+saved"
r=$(post $PROD $JD/padm.jar "$TPA" admin_action.php "act=report&decision=false_report&id=$IDD&evidence=Checked+the+bin+in+person&note=deliberate+false+report&checked=1&confirmed=1"); has Q3 "...applied: 30 - 15" "$r" "deducted+15"
chk Q4 "Dan's balance 15" 15 "$(pts 504)"

echo "=== 13. Simulated activity stays isolated"
thr_clear; login $DEV $JD/sam.jar sam@p4.local "$STU" >/dev/null; TSm=$(csrf_of $DEV $JD/sam.jar user.php)
pg=$(curl -s -b $JD/sam.jar $DEV/user.php); has I1 "simulated student sees the simulated station" "$pg" "SIM-01"
r=$(post $DEV $JD/sam.jar "$TSm" user_action.php "act=send_alert&station=$ST1&bin=bio"); has I2 "simulated student cannot report a physical station" "$r" "err=Choose+a+bin+station"
reading sim-esp32-01 $SB simulated "$(simfill bio=30 non=30 rec=30)" >/dev/null
post $DEV $JD/sam.jar "$TSm" user_action.php "act=send_alert&station=$SIM1&bin=bio" >/dev/null; REPS=$(lastref 511)
chk I3 "simulated report flagged simulated, on SIM-01" "1 $SIM1" "$(sqlq "SELECT CONCAT_WS(' ', is_simulated, station_id) FROM alerts WHERE reference='$REPS'")"
pg=$(curl -s -b $JD/padm.jar "$PROD/admin.php?ar=all"); hasnt I4 "production admin page does not list simulated reports" "$pg" "$REPS"; hasnt I4b "...nor the simulated station" "$pg" "SIM-01"; has I4c "...but lists real ones" "$pg" "$REP1"
r=$(post $PROD $JD/padm.jar "$TPA" admin_action.php "act=report&decision=confirm&id=$(rid $REPS)"); has I5 "production refuses to act on a simulated report" "$r" "Report+not+found"
r=$(reading sim-esp32-01 $SB simulated "$(simfill bio=50)" $PROD); has I6 "production refuses simulated sensor readings" "$r" '"code":"simulated_device_disabled"'
ps=$(curl -s $PROD/bin_api.php?status=1); hasnt I7 "production public status excludes the simulated station" "$ps" "SIM-01"; has I7b "...shows the physical one" "$ps" '"station":"ST-01"'; hasnt I7c "...no personal data" "$ps" "full_name"
DT=$(curl -s -b $JD/adm.jar $DEV/bin.php | grep -o 'csrf: "[a-f0-9]*"' | sed 's/csrf: "//;s/"//')
simx(){ curl -s -m 20 -b $JD/adm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $DT" -d "$1" $DEV/bin_api.php; }
r=$(simx '{"action":"sim","station":"SIM-01","op":"reading","event_id":"sim-4-aaaaaaa","compartments":{"bio":{"distance_cm":[14.5,14.5,14.5]}}}'); has I8 "simulator sends readings through the same backend (95% -> full)" "$r" '"status":"full"'
r=$(simx '{"action":"sim","station":"ST-01","op":"reading","event_id":"sim-4-bbbbbbb","compartments":{"bio":{"distance_cm":79}}}'); has I9 "simulator cannot send readings for a physical station" "$r" '"code":"no_sim_station"'
r=$(simx '{"action":"sim_offline","station":"SIM-01"}'); has I10 "simulator: sensor goes offline" "$r" '"code":"offline_applied"'
st_=$(curl -s -b $JD/adm.jar "$DEV/bin_api.php?sim_state=SIM-01"); has I10b "...compartments now Offline" "$st_" '"state":"offline"'
r=$(tap sim-esp32-01 $SB 9000000401); REF=$(jget "$r" session_ref); r=$(classify sim-kiosk-01 $SK $REF 'Banana peel'); has I10c "...and cannot be opened" "$r" '"code":"compartment_unavailable"'
r=$(simx '{"action":"sim","station":"SIM-01","op":"reading","event_id":"sim-4-ccccccc","compartments":{"bio":{"distance_cm":[95.5,95.5,95.5]},"non":{"distance_cm":73},"rec":{"distance_cm":73}}}'); has I11 "simulator: bin emptied -> available again" "$r" '"status":"available"'
r=$(post $DEV $JD/adm.jar "$TD" admin_action.php "act=report&decision=false_report&id=$(rid $REPS)&evidence=Checked+the+simulated+bin&note=simulated+false+report&checked=1&confirmed=1"); has I12 "development: simulated report can be reviewed (penalty on the simulated account; the configured 15 now applies)" "$r" "deducted+15"
chk I13 "simulated penalty flagged simulated; real accounts' penalties unchanged" "1 1 4" "$(sqlq "SELECT is_simulated FROM points_ledger WHERE kind='penalty' AND user_id=511") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty' AND user_id=511") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty' AND is_simulated=0")"
chk I14 "simulator page works (admin, development) and is absent in production" "200 404" "$(code -b $JD/adm.jar $DEV/bin.php) $(code -b $JD/padm.jar $PROD/bin.php)"

echo "=== 14. Existing pages and workflows"
for pgn in admin.php stations.php points.php audit.php rewards.php index.php; do chk W1 "admin page $pgn (dev + prod)" "200 200" "$(code -b $JD/adm.jar $DEV/$pgn) $(code -b $JD/padm.jar $PROD/$pgn)"; done
chk W2 "student dashboard" 200 "$(code -b $JD/ana.jar $DEV/user.php)"
r=$(post $DEV $JD/sam.jar "$TSm" user_action.php "act=redeem&reward=nonexistent&rk=$(openssl rand -hex 16)"); has W3 "reward request path still answers (unknown reward refused)" "$r" "err="
has W4 "public statistics still work" "$(curl -s $PROD/public_stats.php)" '"items"'
o=$(docker exec segbin-p4-dev php tools/reconcile.php 2>&1; echo "exit=$?"); has W5 "ledger reconciliation: consistent" "$o" "exit=0"
o=$(docker exec segbin-p4-dev php tools/housekeeping.php 2>&1; echo "exit=$?"); has W6 "housekeeping (incl. reading pruning) runs" "$o" "exit=0"
chk W7 "teammate public-home files byte-identical to origin/WebApp" "" "$(git diff origin/WebApp -- index.html app.css app.js home.js intro.js intro.css style.css catalog.js guide.js)"
chk W8 "live database unchanged" "$LIVE0" "$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger),' ',(SELECT COUNT(*) FROM alerts))")"
teardown
echo; echo "RESULT: $P passed, $F failed"
