#!/usr/bin/env bash
# Phase 3 acceptance tests: smart-bin backend (device authentication, disposal sessions, command queue, verification, earning,
# recovery, simulator, production isolation). Real HTTP requests with HMAC-signed headers built by openssl, exactly like the
# firmware will sign them, against THROW-AWAY containers and a SCRATCH database. The live database is only read (final check).
#     bash tests/phase3.sh run | teardown
# Ports: 8101 development, 8102 production, 8103 low rate limit. Needs docker, curl (--parallel), openssl.
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=segbin-web; DBC=ncp3106_2026_dinocencio-db-1
DB=segbin_p3_t; DEV=http://localhost:8101; PROD=http://localhost:8102; RATE=http://localhost:8103
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"
CONTAINERS="segbin-p3-dev segbin-p3-prod segbin-p3-rate"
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
[ "${1:-}" = run ] || { echo "usage: bash tests/phase3.sh run|teardown"; exit 1; }
[ -f "$BACKUP_SQL" ] || { echo "no pre-migration backup found (BACKUP_SQL)"; exit 1; }
teardown
P=0; F=0
chk()  { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has()  { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.260s]\n' "$1" "$2" "$4" "$3";; esac; }
hasnt(){ case "$3" in *"$4"*) F=$((F+1)); printf 'FAIL %-5s %s [unexpectedly found: %s | in: %.200s]\n' "$1" "$2" "$4" "$3";; *) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; esac; }
JD=$(cygpath -m "$(mktemp -d)" 2>/dev/null || mktemp -d)
LIVE0=$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger))")
jget(){ printf '%s' "$1" | grep -o "\"$2\":\"[^\"]*\"" | head -1 | sed "s/\"$2\":\"//;s/\"$//"; }   # string field
eid(){ echo "ev-$(openssl rand -hex 8)"; }
sha(){ printf '%s' "$1" | openssl dgst -sha256 -r | cut -d' ' -f1; }
# signed device request: sreq <device_uid> <secret> <json> [base] [timestamp] [nonce]  -> "<body>|<http status>"
sreq(){ local uid=$1 sec=$2 body=$3 base=${4:-$DEV} ts=${5:-$(date +%s)} n=${6:-$(openssl rand -hex 16)}
  local sig=$(printf 'SEGBIN-HMAC-SHA256\n%s\n%s\n%s\n%s' "$uid" "$ts" "$n" "$(sha "$body")" | openssl dgst -sha256 -hmac "$sec" -r | cut -d' ' -f1)
  curl -s -m 20 -w '|%{http_code}' -H 'Content-Type: application/json' -H "X-Segbin-Device: $uid" -H "X-Segbin-Timestamp: $ts" -H "X-Segbin-Nonce: $n" -H "X-Segbin-Signature: $sig" --data-binary "$body" "$base/device_api.php"; }
# N signed requests fired at the same moment (one curl process, --parallel). Each spec "uid|secret|json". Bodies -> $JD/par_<i>
psreq(){ local base=$1; shift; local a=(--parallel --parallel-immediate --parallel-max 64) i=0 first=1 uid sec body ts n sig
  for s in "$@"; do IFS='|' read -r uid sec body <<<"$s"; ts=$(date +%s); n=$(openssl rand -hex 16)
    sig=$(printf 'SEGBIN-HMAC-SHA256\n%s\n%s\n%s\n%s' "$uid" "$ts" "$n" "$(sha "$body")" | openssl dgst -sha256 -hmac "$sec" -r | cut -d' ' -f1)
    [ $first = 1 ] || a+=(--next); first=0
    a+=(-s -m 60 -o "$JD/par_$i" -H 'Content-Type: application/json' -H "X-Segbin-Device: $uid" -H "X-Segbin-Timestamp: $ts" -H "X-Segbin-Nonce: $n" -H "X-Segbin-Signature: $sig" --data-binary "$body" "$base/device_api.php"); i=$((i+1)); done
  rm -f $JD/par_*; curl "${a[@]}"; cat $JD/par_* 2>/dev/null; }
cnt(){ grep -o "$1" | wc -l | tr -d ' '; }
jpost(){ curl -s -m 20 -b "$2" -c "$2" -H 'Content-Type: application/json' -d "$3" "$1"; }
login(){ jpost "$1/auth.php" "$2" "{\"action\":\"login\",\"id\":\"$3\",\"password\":\"$4\"}"; }
csrf_of(){ curl -s -m 20 -b "$2" -c "$2" "$1/$3" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
post(){ curl -s -o /dev/null -m 30 -b "$2" -c "$2" -w '%{http_code} %{redirect_url}' -d "csrf=$3&$5" "$1/$4"; }
code(){ curl -s -o /dev/null -m 20 -w '%{http_code}' "$@"; }
st(){ sqlq "SELECT state FROM disposal_sessions WHERE reference='$1'"; }
due(){ sqlq "UPDATE disposal_sessions SET deadline_at = NOW() - INTERVAL 1 SECOND WHERE reference='$1'" >/dev/null; }   # time travel: the deadline has passed
hk(){ docker exec segbin-p3-dev php tools/housekeeping.php 2>&1; }
secret_of(){ grep 'Credential' | awk '{print $3}'; }
thr_clear(){ sqlq "DELETE FROM login_attempts" >/dev/null; }

# ------------------------------------------------------------------------------------------------------------------
echo "=== 0. Setup: scratch database (real pre-Phase-1 data), migrations 001-003, fixtures, stations and devices"
sqlx "" "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sed "s/\`segbin_db\`/\`$DB\`/g" "$BACKUP_SQL" | sqlin ""
o=$(docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php 2>&1); has S0 "migrations 001, 002 and 003 applied" "$o" "003 applied"
chk S0b "evidence trail is append-only (2 triggers)" 2 "$(sqlq "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$DB' AND EVENT_OBJECT_TABLE='disposal_events'")"
HASH=$(docker run --rm $IMG php -r "echo password_hash('$STU', PASSWORD_DEFAULT);"); AHASH=$(docker run --rm $IMG php -r "echo password_hash('$ADM', PASSWORD_DEFAULT);")
sqlin $DB <<SQL
INSERT INTO users (id, full_name, rfid, email, password_hash, role, status, points, is_simulated) VALUES
 (401,'Alice Real','P3REAL01','alice@p3.local','$HASH','student','active',0,0),
 (402,'Bob Real','P3REAL02','bob@p3.local','$HASH','student','active',0,0),
 (403,'Dora Disabled','P3DIS001','dora@p3.local','$HASH','student','disabled',0,0),
 (404,'Ines Inactivecard','P3INACT1','ines@p3.local','$HASH','student','active',0,0),
 (409,'Ada Admin','P3ADMIN1','admin@p3.local','$AHASH','admin','active',0,0),
 (411,'Sam Sim','9000000301','sam@p3.local','$HASH','student','active',0,1),
 (412,'Sue Sim','9000000302','sue@p3.local','$HASH','student','active',0,1),
 (413,'Sid Sim','9000000303','sid@p3.local','$HASH','student','active',0,1),
 (414,'Sal Sim','9000000304','sal@p3.local','$HASH','student','active',0,1),
 (415,'Sol Sim','9000000305','sol@p3.local','$HASH','student','active',0,1),
 (416,'Sky Sim','9000000306','sky@p3.local','$HASH','student','active',0,1),
 (417,'Syd Sim','9000000307','syd@p3.local','$HASH','student','active',0,1),
 (418,'Sev Sim','9000000308','sev@p3.local','$HASH','student','active',0,1),
 (419,'Sim Disabled','9000000309','sdis@p3.local','$HASH','student','disabled',0,1);
INSERT INTO cards (rfid, label, role, status, is_simulated) VALUES ('P3REAL01','Alice','student','active',0),('P3REAL02','Bob','student','active',0),('P3DIS001','Dora','student','active',0),
 ('P3INACT1','Ines','student','disabled',0),('P3NOACC1','No account yet','student','active',0),('P3ADMIN1','Admin','admin','active',0),
 ('9000000301','s','student','active',1),('9000000302','s','student','active',1),('9000000303','s','student','active',1),('9000000304','s','student','active',1),
 ('9000000305','s','student','active',1),('9000000306','s','student','active',1),('9000000307','s','student','active',1),('9000000308','s','student','active',1),('9000000309','s','student','active',1);
SQL
runweb segbin-p3-dev 8101 -e APP_ENV=development; runweb segbin-p3-prod 8102; runweb segbin-p3-rate 8103 -e APP_ENV=development -e DEVICE_RATE_PER_MINUTE=30
waitweb $DEV; waitweb $PROD; waitweb $RATE
D(){ docker exec segbin-p3-dev php tools/device.php "$@" 2>&1; }
o=$(docker exec segbin-p3-prod php tools/device.php seed-sim 2>&1); has S1 "simulated station refused in production" "$o" "Refused"
o=$(D seed-sim); has S2 "simulated station SIM-01 + simulated devices created in development" "$o" "SIM-01"
hasnt S2b "seed-sim prints no credential" "$o" "Credential"
docker exec segbin-p3-dev php -r 'define("NO_SESSION",1); require "config.php"; station_create("SIM-02","Second simulated bin","",true,"cli"); device_create("SIM-02","bin_controller","Sim ESP32 2","sim-esp32-02","cli");' >/dev/null 2>&1
o=$(D station-add ST-01 "Lobby bin"); has S3 "physical station created (compartments, servo mapping NOT assumed)" "$o" "servo mapping NOT set"
D station-add ST-02 "Second bin" >/dev/null
o=$(D add ST-01 bin_controller "Lobby ESP32" --uid=esp32-st01); has S4 "physical device registered disabled" "$o" "registered (disabled)"
D add ST-01 camera_kiosk "Lobby kiosk" --uid=kiosk-st01 >/dev/null; D add ST-02 bin_controller "Second ESP32" --uid=esp32-st02 >/dev/null
o=$(D add ST-01 bin_controller "Bad" --uid=sim-esp32-99); has S4b "a physical station cannot get a 'sim-' (simulated) device id" "$o" "Refused"
o=$(D enable esp32-st01); has S5 "a device without a credential cannot be enabled" "$o" "Issue a credential first"
B1=$(D issue esp32-st01 | secret_of); K1=$(D issue kiosk-st01 | secret_of); B2=$(D issue esp32-st02 | secret_of)
SB=$(D rotate sim-esp32-01 | secret_of); SK=$(D rotate sim-kiosk-01 | secret_of); SB2=$(D issue sim-esp32-02 | secret_of)
for u in esp32-st01 kiosk-st01 esp32-st02 sim-esp32-01 sim-kiosk-01 sim-esp32-02; do D enable $u >/dev/null; done
chk S6 "six credentials issued, 64 hex characters each, all different" "6 6" "$(printf '%s\n' $B1 $K1 $B2 $SB $SK $SB2 | grep -cE '^[0-9a-f]{64}$') $(printf '%s\n' $B1 $K1 $B2 $SB $SK $SB2 | sort -u | wc -l | tr -d ' ')"
chk S6b "the database stores no credential (fingerprint only)" 0 "$(docker exec $DBC sh -c "mariadb-dump -uroot -p\"\$MARIADB_ROOT_PASSWORD\" $DB" | grep -c -e "$B1" -e "$SB")"
avail(){ sreq "$1" "$2" "{\"op\":\"availability\",\"event_id\":\"$(eid)\",\"source\":\"${3:-simulated}\",\"compartments\":{\"bio\":\"available\",\"non\":\"available\",\"rec\":\"available\"}}" "${4:-$DEV}"; }
tap(){ sreq "$1" "$2" "{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"$3\"}" "${4:-$DEV}"; }
classify(){ sreq "$1" "$2" "{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$3\",\"label\":\"$4\",\"confidence\":${5:-0.93},\"source\":\"${6:-simulated}\"}" "${7:-$DEV}"; }
poll(){ sreq "$1" "$2" '{"op":"poll"}' "${3:-$DEV}"; }
ack(){ sreq "$1" "$2" "{\"op\":\"ack\",\"command_id\":\"$3\",\"result\":\"$4\",\"position\":\"$5\",\"position_source\":\"${6:-simulated}\"}" "${7:-$DEV}"; }
verify(){ sreq "$1" "$2" "{\"op\":\"verify\",\"event_id\":\"${6:-$(eid)}\",\"session_ref\":\"$3\",\"compartment\":\"$4\",\"source\":\"${5:-simulated}\"}" "${7:-$DEV}"; }
cmd_of(){ printf '%s' "$1" | grep -o '"command_id":"C[0-9a-f]*"' | head -1 | sed 's/.*:"//;s/"//'; }
# one complete simulated disposal at SIM-01. Prints the final response.
flow(){ local uid=$1 label=${2:-Plastic bottle} r ref c
  r=$(tap sim-esp32-01 $SB $uid); ref=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null
  classify sim-kiosk-01 $SK $ref "$label" >/dev/null; c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done open >/dev/null
  verify sim-esp32-01 $SB $ref $(sqlq "SELECT category FROM disposal_sessions WHERE reference='$ref'") >/dev/null; c=$(cmd_of "$(poll sim-esp32-01 $SB)")
  ack sim-esp32-01 $SB $c done closed; echo " REF=$ref"; }

echo "=== 1. Unauthorized device requests"
r=$(curl -s -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"op":"tap","uid":"P3REAL01","event_id":"ev-unsigned-1"}' $DEV/device_api.php); has U1 "no authentication headers: 401" "$r" '"code":"auth_failed"'; has U1b "...HTTP 401" "$r" '|401'
r=$(sreq nosuch-device $B1 '{"op":"heartbeat"}'); has U2 "unknown device: 401" "$r" '|401'
r=$(sreq esp32-st01 $(openssl rand -hex 32) '{"op":"heartbeat"}'); has U3 "wrong secret: 401" "$r" '"code":"auth_failed"'
r=$(sreq esp32-st01 $B2 '{"op":"heartbeat"}'); has U4 "another device's secret: 401" "$r" '|401'
ts=$(date +%s); n=$(openssl rand -hex 16); body='{"op":"tap","event_id":"ev-tamper-001","uid":"P3REAL01"}'
sig=$(printf 'SEGBIN-HMAC-SHA256\n%s\n%s\n%s\n%s' esp32-st01 $ts $n "$(sha "$body")" | openssl dgst -sha256 -hmac $B1 -r | cut -d' ' -f1)
r=$(curl -s -w '|%{http_code}' -H "X-Segbin-Device: esp32-st01" -H "X-Segbin-Timestamp: $ts" -H "X-Segbin-Nonce: $n" -H "X-Segbin-Signature: $sig" --data-binary '{"op":"tap","event_id":"ev-tamper-001","uid":"P3REAL02"}' $DEV/device_api.php); has U5 "body changed after signing (other card): 401" "$r" '|401'
chk U5b "...and no session was created by any of these" 0 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions")"
r=$(curl -s -w '|%{http_code}' $DEV/device_api.php); has U6 "GET is not accepted (405)" "$r" '|405'
r=$(sreq kiosk-st01 $K1 "{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"P3REAL01\"}"); has U7 "camera kiosk may not send RFID taps (wrong device type)" "$r" '"code":"wrong_device_type"'
r=$(sreq esp32-st01 $B1 "{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"DS-X\",\"label\":\"Banana peel\",\"confidence\":0.9,\"source\":\"simulated\"}"); has U8 "bin controller may not classify" "$r" '"code":"wrong_device_type"'
r=$(sreq esp32-st01 $B1 '{"op":"nonsense"}'); has U9 "unknown op refused" "$r" '"code":"unknown_op"'
r=$(sreq esp32-st01 $B1 '{"op":"tap","uid":"P3REAL01"}'); has U10 "event_id is required for events" "$r" '"code":"bad_request"'
thr_clear
for i in $(seq 1 31); do r=$(sreq esp32-st01 deadbeef '{"op":"heartbeat"}' $PROD); done
has U11 "31 failed authentications from one address: 429 (throttled)" "$r" '|429'
r=$(sreq esp32-st01 $B1 '{"op":"heartbeat"}' $PROD); has U12 "a correctly signed device is NOT locked out by someone else's failures" "$r" '|200'
thr_clear

echo "=== 2. Disabled, revoked and rotated credentials"
D disable esp32-st02 --reason="maintenance test" >/dev/null; r=$(sreq esp32-st02 $B2 '{"op":"heartbeat"}'); has V1 "disabled device: 403 device_disabled" "$r" '"code":"device_disabled"'
D enable esp32-st02 >/dev/null; r=$(sreq esp32-st02 $B2 '{"op":"heartbeat"}'); has V2 "enabled again: works" "$r" '|200'
D revoke esp32-st02 --reason="lost device test" >/dev/null; r=$(sreq esp32-st02 $B2 '{"op":"heartbeat"}'); has V3 "revoked: 403 device_revoked" "$r" '"code":"device_revoked"'
o=$(D enable esp32-st02); has V4 "a revoked credential cannot be re-enabled" "$o" "cannot be re-enabled"
B2N=$(D rotate esp32-st02 | secret_of)
r=$(sreq esp32-st02 $B2 '{"op":"heartbeat"}'); has V5 "after rotation the OLD secret fails (401)" "$r" '|401'
r=$(sreq esp32-st02 $B2N '{"op":"heartbeat"}'); has V6 "new secret, but disabled until an administrator enables it" "$r" '"code":"device_disabled"'
D enable esp32-st02 >/dev/null; B2=$B2N; r=$(sreq esp32-st02 $B2 '{"op":"heartbeat","firmware":"1.0.3","boot_id":"b1"}'); has V7 "enabled: new secret works" "$r" '"code":"heartbeat_ok"'
chk V8 "status changes and rotation audited" "1 1 1 1" "$(sqlq "SELECT CONCAT_WS(' ', SUM(action='device_disabled'), SUM(action='device_revoked'), SUM(action='device_credential_rotated' AND target_id='esp32-st02'), SUM(action='device_active' AND target_id='esp32-st02') >= 1) FROM audit_log")"

echo "=== 3. Replay protection"
ts=$(date +%s); n=$(openssl rand -hex 16); body='{"op":"heartbeat"}'
r1=$(sreq esp32-st01 $B1 "$body" $DEV $ts $n); r2=$(sreq esp32-st01 $B1 "$body" $DEV $ts $n)
has R1 "first request accepted" "$r1" '|200'; has R2 "the identical request again (same nonce): 409 replayed" "$r2" '"code":"replayed"'
r=$(sreq esp32-st01 $B1 '{"op":"heartbeat"}' $DEV $(( $(date +%s) - 300 ))); has R3 "timestamp 5 minutes old: 401 stale_timestamp" "$r" '"code":"stale_timestamp"'; has R3b "...with server_time so the device can resynchronise" "$r" '"server_time":'
r=$(sreq esp32-st01 $B1 '{"op":"heartbeat"}' $DEV $(( $(date +%s) + 300 ))); has R4 "timestamp 5 minutes in the future: refused" "$r" '"code":"stale_timestamp"'
E=$(eid); b="{\"op\":\"tap\",\"event_id\":\"$E\",\"uid\":\"9000000301\"}"
r1=$(sreq sim-esp32-01 $SB "$b"); r2=$(sreq sim-esp32-01 $SB "$b")
has R5 "an event retried with a NEW nonce returns the stored answer (duplicate)" "$r2" '"replayed_event":true'
chk R5b "...and was processed once (one session)" 1 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE user_id=411")"
r=$(sreq sim-esp32-01 $SB "{\"op\":\"tap\",\"event_id\":\"$E\",\"uid\":\"9000000302\"}"); has R6 "same event_id with a different body: 409 event_id_reused" "$r" '"code":"event_id_reused"'
REF0=$(jget "$r1" session_ref); sreq sim-esp32-01 $SB "{\"op\":\"cancel\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF0\"}" >/dev/null
chk R7 "cancelled before classification" CANCELLED "$(st $REF0)"

echo "=== 4/5. RFID validation"
r=$(tap esp32-st01 $B1 'bad uid!'); has F1 "malformed UID: 422 invalid_uid" "$r" '"code":"invalid_uid"'
r=$(tap esp32-st01 $B1 'P3UNKNOWN9'); has F2 "unknown card: 404 card_not_registered" "$r" '"code":"card_not_registered"'
r=$(tap esp32-st01 $B1 'P3NOACC1'); has F3 "card without an account: refused" "$r" '"code":"card_not_registered"'
r=$(tap esp32-st01 $B1 'P3INACT1'); has F4 "inactive card: 403 card_inactive" "$r" '"code":"card_inactive"'
r=$(tap esp32-st01 $B1 'P3ADMIN1'); has F5 "admin card cannot dispose: not_a_student" "$r" '"code":"not_a_student"'
r=$(tap esp32-st01 $B1 '9000000301'); has F6 "simulated card at a physical station: refused" "$r" '"code":"card_not_allowed_here"'
r=$(tap sim-esp32-01 $SB 'P3REAL01'); has F7 "real card at a simulated station: refused" "$r" '"code":"card_not_allowed_here"'
r=$(tap esp32-st01 $B1 'P3DIS001'); has F8 "disabled student: 403 account_disabled" "$r" '"code":"account_disabled"'
r=$(tap sim-esp32-01 $SB '9000000309'); has F9 "disabled simulated student: refused" "$r" '"code":"account_disabled"'
r=$(tap esp32-st01 $B1 'p3-re:al 01'); has F10 "UID normalisation: case, ':', '-' and spaces ignored -> P3REAL01" "$r" '"code":"session_started"'
REFA=$(jget "$r" session_ref)
chk F11 "no session for any refused card; refused taps logged without raw unknown UIDs" "1 0" "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE station_id=(SELECT id FROM stations WHERE code='ST-01')") $(sqlq "SELECT COUNT(*) FROM disposal_events WHERE detail LIKE '%P3UNKNOWN9%'")"
chk F12 "the RFID tap alone opened nothing and paid nothing (0 commands, 0 earnings)" "0 0" "$(sqlq "SELECT COUNT(*) FROM device_commands WHERE station_id=(SELECT id FROM stations WHERE code='ST-01')") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='earn'")"
hasnt F13 "the device API never creates a website session (no Set-Cookie)" "$(curl -s -D - -o /dev/null -d '{}' $DEV/device_api.php)" "Set-Cookie"

echo "=== 6/7. Busy station, repeated taps, concurrency"
r=$(tap esp32-st01 $B1 'P3REAL02'); has B1 "second student at a busy station: 409 busy" "$r" '"code":"busy"'
r=$(tap esp32-st01 $B1 'P3REAL01'); has B2 "same student taps again: same session, nothing new" "$r" '"code":"session_active"'; has B2b "...same reference" "$r" "$REFA"
chk B3 "one session row for Alice" 1 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE user_id=401")"
specs=(); for u in 9000000302 9000000303 9000000304 9000000305 9000000306 9000000307 9000000308 9000000301; do specs+=("sim-esp32-01|$SB|{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"$u\"}"); done
out=$(psreq $DEV "${specs[@]}")
chk B4 "8 different students tap SIM-01 at the same moment: exactly 1 session, 7 busy" "1 7" "$(printf '%s' "$out" | cnt '"code":"session_started"') $(printf '%s' "$out" | cnt '"code":"busy"')"
chk B5 "database: one active session at SIM-01" 1 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE active_station=(SELECT id FROM stations WHERE code='SIM-01')")"
W=$(sqlq "SELECT reference FROM disposal_sessions WHERE active_station=(SELECT id FROM stations WHERE code='SIM-01')"); sreq sim-esp32-01 $SB "{\"op\":\"cancel\",\"event_id\":\"$(eid)\",\"session_ref\":\"$W\"}" >/dev/null
specs=(); for i in 1 2 3 4; do specs+=("sim-esp32-01|$SB|{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"9000000308\"}" "sim-esp32-02|$SB2|{\"op\":\"tap\",\"event_id\":\"$(eid)\",\"uid\":\"9000000308\"}"); done
out=$(psreq $DEV "${specs[@]}")
chk B6 "one student taps two stations 8x at once: exactly one active session for that student" 1 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE active_user=418")"
has B6b "...the other station answered session_active_elsewhere" "$out" '"code":"session_active_elsewhere"'
for r in $(sqlq "SELECT reference FROM disposal_sessions WHERE active_user=418"); do sreq sim-esp32-01 $SB "{\"op\":\"cancel\",\"event_id\":\"$(eid)\",\"session_ref\":\"$r\"}" >/dev/null; sreq sim-esp32-02 $SB2 "{\"op\":\"cancel\",\"event_id\":\"$(eid)\",\"session_ref\":\"$r\"}" >/dev/null; done
chk B7 "stations free again" 0 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE active_station IS NOT NULL AND is_simulated=1")"

echo "=== 8/9/10. Classification rules and invalid transitions"
r=$(tap sim-esp32-01 $SB 9000000301); REF=$(jget "$r" session_ref)
r=$(verify sim-esp32-01 $SB $REF rec); has C1 "deposit verification before anything was opened: 409 invalid_state" "$r" '"code":"invalid_state"'
r=$(classify sim-kiosk-01 $SK DS-NOPE000 'Plastic bottle'); has C2 "classification without a session: 404 unknown_session" "$r" '"code":"unknown_session"'
r=$(classify sim-kiosk-01 $SK $REF0 'Plastic bottle'); has C3 "classification of an ended session: 409 session_ended" "$r" '"code":"session_ended"'
r=$(classify kiosk-st01 $K1 $REF 'Plastic bottle'); has C4 "a kiosk of another station cannot classify this session" "$r" '"code":"wrong_station"'
r=$(classify sim-kiosk-01 $SK $REF 'mystery gadget'); has C5 "unknown label: 422 unknown_label (backend mapping)" "$r" '"code":"unknown_label"'
r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle' 0.31); has C6 "low confidence: 422 low_confidence" "$r" '"code":"low_confidence"'
r=$(sreq sim-kiosk-01 $SK "{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"Plastic bottle\",\"confidence\":0.8,\"source\":\"simulated\",\"candidates\":[{\"label\":\"Banana peel\",\"confidence\":0.75}]}")
has C7 "ambiguous (second candidate of another category close behind): 422 ambiguous" "$r" '"code":"ambiguous"'; has C7b "...third failure ends the session" "$r" '"final":true'
chk C8 "session REJECTED after 3 failed classifications, no command" "REJECTED classification_failed 0" "$(sqlq "SELECT CONCAT(state,' ',end_reason,' ',(SELECT COUNT(*) FROM device_commands c WHERE c.session_id=s.id)) FROM disposal_sessions s WHERE reference='$REF'")"
r=$(tap sim-esp32-01 $SB 9000000301); REF=$(jget "$r" session_ref)
r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle'); has C9 "no availability reported yet: 409 compartment_unavailable (fails closed)" "$r" '"code":"compartment_unavailable"'; has C9b "...basis: availability unknown" "$r" 'availability_unknown'
r=$(tap sim-esp32-01 $SB 9000000301); REF=$(jget "$r" session_ref)
sreq sim-esp32-01 $SB "{\"op\":\"availability\",\"event_id\":\"$(eid)\",\"source\":\"simulated\",\"compartments\":{\"bio\":\"available\",\"non\":\"available\",\"rec\":\"full\"}}" >/dev/null
r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle'); has C10 "compartment reported full: refused, session REJECTED" "$r" 'availability_full'
r=$(tap sim-esp32-01 $SB 9000000301); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; sqlq "UPDATE compartments SET availability_at = NOW() - INTERVAL 1 HOUR WHERE category='rec'" >/dev/null
r=$(classify sim-kiosk-01 $SK $REF 'Plastic bottle'); has C11 "availability older than the allowed age: refused (stale)" "$r" 'availability_stale'
avail sim-esp32-01 $SB >/dev/null
sqlq "INSERT INTO alerts (user_id, user_name, bin, status, reference) VALUES (402,'Bob Real','rec','open','FR-P3TEST01')" >/dev/null
# Phase 4 changed this rule on purpose: a student report alone never blocks a compartment; only the sensor status does
o=$(docker exec segbin-p3-dev php -r 'define("NO_SESSION",1); require "config.php"; echo json_encode(tx(fn($pdo) => ds_availability($pdo, ds_lock_station($pdo, (int)$argv[1]), "rec"))[1]);' "$(sqlq "SELECT id FROM stations WHERE code='SIM-01'")" 2>&1)
has C12 "an open student report alone does NOT block the compartment (Phase 4: the sensor decides)" "$o" 'reported:simulated'
sqlq "UPDATE alerts SET status='emptied' WHERE status='open'" >/dev/null
r=$(sreq esp32-st01 $B1 "{\"op\":\"availability\",\"event_id\":\"$(eid)\",\"source\":\"simulated\",\"compartments\":{\"rec\":\"available\"}}"); has C13 "a physical device cannot report 'simulated' availability" "$r" '"code":"unknown_source"'
r=$(tap sim-esp32-01 $SB 9000000301); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null
out=$(psreq $DEV "sim-kiosk-01|$SK|{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"Plastic bottle\",\"confidence\":0.93,\"source\":\"simulated\"}" \
  "sim-kiosk-01|$SK|{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"Plastic bottle\",\"confidence\":0.93,\"source\":\"simulated\"}" \
  "sim-kiosk-01|$SK|{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"Plastic bottle\",\"confidence\":0.93,\"source\":\"simulated\"}" \
  "sim-kiosk-01|$SK|{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"Plastic bottle\",\"confidence\":0.93,\"source\":\"simulated\"}" \
  "sim-kiosk-01|$SK|{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"Plastic bottle\",\"confidence\":0.93,\"source\":\"simulated\"}" \
  "sim-kiosk-01|$SK|{\"op\":\"classify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"label\":\"Plastic bottle\",\"confidence\":0.93,\"source\":\"simulated\"}")
chk C14 "6 identical classifications at the same moment: 1 accepted, 5 duplicates" "1 5" "$(printf '%s' "$out" | cnt '"code":"open_requested"') $(printf '%s' "$out" | cnt '"code":"duplicate_classification"')"
chk C15 "...exactly ONE open command" 1 "$(sqlq "SELECT COUNT(*) FROM device_commands c JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$REF' AND c.action='open'")"
r=$(classify sim-kiosk-01 $SK $REF 'Banana peel'); has C16 "a second, different item in one session: 409 already_classified" "$r" '"code":"already_classified"'
chk C17 "...flagged as suspicious (repeated classification), not penalised" "1 0" "$(sqlq "SELECT flags LIKE '%repeated_classification%' FROM disposal_sessions WHERE reference='$REF'") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty'")"
chk C18 "database refuses a second open command for the session (UNIQUE once_key)" "refused" "$(sqlq "INSERT INTO device_commands (command_id, station_id, session_id, action, once_key, expires_at) SELECT 'Cdup', station_id, id, 'open', CONCAT('S',id,':open'), NOW() FROM disposal_sessions WHERE reference='$REF'" 2>&1 | grep -q 'Duplicate' && echo refused)"
o=$(docker exec segbin-p3-dev php -r 'define("NO_SESSION",1); require "config.php"; try { tx(function($pdo){ $s = ds_by_ref($pdo, $GLOBALS["argv"][1]); ds_move($pdo, $s, "COMPLETED", "skip"); }); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(); }' $REF 2>&1); has C19 "server-side transition table refuses OPEN_REQUESTED -> COMPLETED" "$o" "invalid disposal transition OPEN_REQUESTED -> COMPLETED"
chk C19b "...and nothing changed" OPEN_REQUESTED "$(st $REF)"

echo "=== 12/13/14/15. Command queue: delivery, duplicates, acknowledgements, wrong station"
r=$(ack sim-esp32-01 $SB $(sqlq "SELECT open_command_id FROM disposal_sessions WHERE reference='$REF'") done open); has Q1 "acknowledging before the command was fetched: 409 not_delivered" "$r" '"code":"not_delivered"'
p1=$(poll sim-esp32-01 $SB); p2=$(poll sim-esp32-01 $SB); CMD=$(cmd_of "$p1")
has Q2 "poll delivers the open command (compartment, session, expiry)" "$p1" '"action":"open","compartment":"rec"'
chk Q3 "a second poll re-delivers the SAME command (no new command, delivery 2)" "$CMD 2 1" "$(cmd_of "$p2") $(sqlq "SELECT delivery_count FROM device_commands WHERE command_id='$CMD'") $(sqlq "SELECT COUNT(*) FROM device_commands c JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$REF'")"
r=$(poll esp32-st01 $B1); hasnt Q4 "another station's poll never receives this command" "$r" "$CMD"
r=$(ack esp32-st02 $B2 $CMD done open limit_switch); has Q5 "acknowledgement from another station: 403 wrong_station" "$r" '"code":"wrong_station"'
out=$(psreq $DEV "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CMD\",\"result\":\"done\",\"position\":\"open\",\"position_source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CMD\",\"result\":\"done\",\"position\":\"open\",\"position_source\":\"simulated\"}" \
  "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CMD\",\"result\":\"done\",\"position\":\"open\",\"position_source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CMD\",\"result\":\"done\",\"position\":\"open\",\"position_source\":\"simulated\"}")
chk Q6 "4 identical acknowledgements at once: 1 recorded, 3 duplicates" "1 3" "$(printf '%s' "$out" | cnt '"code":"ack_recorded"') $(printf '%s' "$out" | cnt '"code":"duplicate_ack"')"
chk Q7 "...state moved once: AWAITING_DEPOSIT (one 'opened' transition)" "AWAITING_DEPOSIT 1" "$(st $REF) $(sqlq "SELECT COUNT(*) FROM disposal_events e JOIN disposal_sessions s ON s.id=e.session_id WHERE s.reference='$REF' AND e.code='opened'")"
r=$(verify sim-esp32-01 $SB $REF bio); has Q8 "deposit reported in another compartment: 422 wrong_compartment" "$r" '"code":"wrong_compartment"'
r=$(verify esp32-st02 $B2 $REF rec ir_break_beam); has Q9 "verification from another station: 403 wrong_station" "$r" '"code":"wrong_station"'
chk Q10 "both flagged on the session" "1 1" "$(sqlq "SELECT CONCAT(flags LIKE '%verification_wrong_compartment%',' ',flags LIKE '%wrong_station_event%') FROM disposal_sessions WHERE reference='$REF'")"

echo "=== 17/19/20/21. Verification, completion, exactly-once earning"
out=$(psreq $DEV "sim-esp32-01|$SB|{\"op\":\"verify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"compartment\":\"rec\",\"source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"verify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"compartment\":\"rec\",\"source\":\"simulated\"}" \
  "sim-esp32-01|$SB|{\"op\":\"verify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"compartment\":\"rec\",\"source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"verify\",\"event_id\":\"$(eid)\",\"session_ref\":\"$REF\",\"compartment\":\"rec\",\"source\":\"simulated\"}")
chk E1 "4 deposit events at once: 1 verified, 3 already_verified (one item per session)" "1 3" "$(printf '%s' "$out" | cnt '"code":"deposit_verified"') $(printf '%s' "$out" | cnt '"code":"already_verified"')"
chk E2 "...one close command, state CLOSE_REQUESTED, extra events flagged" "1 CLOSE_REQUESTED 1" "$(sqlq "SELECT COUNT(*) FROM device_commands c JOIN disposal_sessions s ON s.id=c.session_id WHERE s.reference='$REF' AND c.action='close'") $(st $REF) $(sqlq "SELECT flags LIKE '%extra_deposit_event%' FROM disposal_sessions WHERE reference='$REF'")"
CL=$(cmd_of "$(poll sim-esp32-01 $SB)"); P0=$(sqlq "SELECT points FROM users WHERE id=411")
out=$(psreq $DEV "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}" \
  "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}" \
  "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}" \
  "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}" "sim-esp32-01|$SB|{\"op\":\"ack\",\"command_id\":\"$CL\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}")
has E3 "close confirmed with lid evidence: COMPLETED" "$out" '"state":"COMPLETED"'
chk E4 "8 simultaneous finalisations: points paid exactly once (+10, one earn row, one deposit)" "$((P0+10)) 1 1" "$(sqlq "SELECT points FROM users WHERE id=411") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE ref='earn:session:$REF'") $(sqlq "SELECT COUNT(*) FROM deposits WHERE session_id=(SELECT id FROM disposal_sessions WHERE reference='$REF')")"
chk E5 "earning linked: session -> ledger -> deposit, simulated flag, server-side category and points" "10 1 rec accepted" "$(sqlq "SELECT CONCAT(s.points_awarded,' ',l.is_simulated,' ',d.actual,' ',d.status) FROM disposal_sessions s JOIN points_ledger l ON l.id=s.ledger_id JOIN deposits d ON d.id=s.deposit_id WHERE s.reference='$REF'")"
r=$(ack sim-esp32-01 $SB $CL done closed); has E6 "a late repeat of the close acknowledgement changes nothing" "$r" '"code":"duplicate_ack"'
chk E7 "station released after completion" 0 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE active_station=(SELECT id FROM stations WHERE code='SIM-01')")"
r=$(flow 9000000302 'Banana peel'); has E8 "a second complete simulated disposal (Biodegradable) completes with +5" "$r" '"points":5'
chk E9 "all evidence recorded for the session (tap, classification, availability, commands, acks, verification, transitions)" "yes" "$(sqlq "SELECT IF(SUM(kind='transition')>=8 AND SUM(kind='command')>=4 AND SUM(kind='ack')>=2 AND SUM(kind='verification')>=1, 'yes','no') FROM disposal_events e JOIN disposal_sessions s ON s.id=e.session_id WHERE s.reference='$REF'")"
chk E10 "evidence trail cannot be altered" "refused" "$(sqlq "DELETE FROM disposal_events LIMIT 1" 2>&1 | grep -q 'append-only' && echo refused)"

echo "=== 16. Missing deposit verification"
r=$(tap sim-esp32-01 $SB 9000000303); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Old newspaper' >/dev/null
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done open >/dev/null; due $REF; hk >/dev/null
chk M1 "deposit window passed: the server asks to close (CLOSE_REQUESTED, deposit_timeout)" "CLOSE_REQUESTED deposit_timeout" "$(sqlq "SELECT CONCAT(state,' ',close_reason) FROM disposal_sessions WHERE reference='$REF'")"
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done closed >/dev/null
chk M2 "closed without a verified deposit: EXPIRED, 0 points, no deposit row, no penalty" "EXPIRED deposit_not_verified 0 0 0" "$(sqlq "SELECT CONCAT(state,' ',end_reason,' ',points_awarded,' ',(SELECT COUNT(*) FROM deposits WHERE user_id=413),' ',(SELECT COUNT(*) FROM points_ledger WHERE user_id=413)) FROM disposal_sessions WHERE reference='$REF'")"

echo "=== 18. Physical session: simulated verification refused, physical sensor recorded but not trusted"
sqlq "UPDATE disposal_sessions SET deadline_at = NOW() - INTERVAL 1 SECOND WHERE active_user=401 AND state='AWAITING_DETECTION'" >/dev/null; hk >/dev/null   # start group H with a fresh session (no leftover from earlier groups)
STID=$(sqlq "SELECT id FROM stations WHERE code='ST-01'"); r=$(tap esp32-st01 $B1 P3REAL01); REFA=$(jget "$r" session_ref)
r=$(classify kiosk-st01 $K1 $REFA 'Plastic bottle' 0.95 simulated); has H1 "physical kiosk sending a simulated label: refused" "$r" '"code":"simulated_not_allowed"'
r=$(classify kiosk-st01 $K1 $REFA 'Plastic bottle' 0.95 model); has H2 "physical kiosk sending its own label: 501 backend_inference_required (labels come from the server's inference)" "$r" '"code":"backend_inference_required"'
# Phase 4: physical stations send ultrasonic distances (op reading); the test calibration of ST-01 is made up (80 / 10 cm)
docker exec segbin-p3-dev php -r 'define("NO_SESSION",1); require "config.php"; foreach (["bio","non","rec"] as $c) bin_calibrate("ST-01", $c, 80, 10);' >/dev/null 2>&1
rdg(){ sreq "$1" "$2" "{\"op\":\"reading\",\"event_id\":\"$(eid)\",\"source\":\"ultrasonic\",\"compartments\":{\"bio\":{\"distance_cm\":[60,60.2,59.9]},\"non\":{\"distance_cm\":[60,60,60]},\"rec\":{\"distance_cm\":[60,60,60]}}}"; }
r=$(avail esp32-st01 $B1 ultrasonic); has H2b "Phase 4: a physical device can no longer assert a status itself (use_reading)" "$r" '"code":"use_reading"'
rdg esp32-st01 $B1 >/dev/null
o=$(docker exec segbin-p3-dev php -r 'define("NO_SESSION",1); require "config.php"; echo json_encode(disposal_classify_backend((int)$argv[1], $argv[2], "Plastic bottle", 0.95));' $STID $REFA 2>&1); has H3 "server-side (backend) inference result accepted for the physical session" "$o" '"code":"open_requested"'
c=$(cmd_of "$(poll esp32-st01 $B1)"); ack esp32-st01 $B1 $c done open limit_switch >/dev/null
r=$(verify esp32-st01 $B1 $REFA rec simulated); has H4 "simulated verification against a PHYSICAL session: 403 simulated_not_allowed" "$r" '"code":"simulated_not_allowed"'
r=$(verify esp32-st01 $B1 $REFA rec ir_break_beam); has H5 "physical sensor event recorded, but not an accepted proof yet (202)" "$r" '"code":"verification_not_trusted"'
due $REFA; hk >/dev/null; c=$(cmd_of "$(poll esp32-st01 $B1)"); ack esp32-st01 $B1 $c done closed limit_switch >/dev/null
chk H6 "physical session ends EXPIRED (verification not trusted), no points for the real student" "EXPIRED verification_not_trusted 0 0" "$(sqlq "SELECT CONCAT(state,' ',end_reason,' ',points_awarded,' ',(SELECT points FROM users WHERE id=401)) FROM disposal_sessions WHERE reference='$REFA'")"
chk H7 "flag recorded for the simulated attempt; no real account has any earning" "1 0" "$(sqlq "SELECT flags LIKE '%simulated_source_on_physical%' FROM disposal_sessions WHERE reference='$REFA'") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='earn' AND is_simulated=0")"
r=$(tap esp32-st01 $B1 P3REAL01); REFB=$(jget "$r" session_ref); rdg esp32-st01 $B1 >/dev/null
docker exec segbin-p3-dev php -r 'define("NO_SESSION",1); require "config.php"; disposal_classify_backend((int)$argv[1], $argv[2], "Plastic bottle", 0.95);' $STID $REFB >/dev/null 2>&1
c=$(cmd_of "$(poll esp32-st01 $B1)"); ack esp32-st01 $B1 $c done open limit_switch >/dev/null; due $REFB; hk >/dev/null
c=$(cmd_of "$(poll esp32-st01 $B1)"); r=$(ack esp32-st01 $B1 $c done unknown); has H8 "physical close acknowledged WITHOUT lid sensor evidence: not treated as closed" "$r" '"state":"NEEDS_REVIEW"'
chk H9 "station blocked and marked faulty" "close_not_verified 1" "$(sqlq "SELECT CONCAT(end_reason,' ',(SELECT fault <> '' FROM stations WHERE code='ST-01')) FROM disposal_sessions WHERE reference='$REFB'")"

echo "=== 24. Closing failure and administrator review"
thr_clear; login $DEV $JD/p3_adm.jar admin@p3.local "$ADM" >/dev/null; TA=$(csrf_of $DEV $JD/p3_adm.jar stations.php)
r=$(tap esp32-st01 $B1 P3REAL02); has N1 "station in NEEDS_REVIEW is not released to another student" "$r" '"code":"busy"'
pg=$(curl -s -b $JD/p3_adm.jar $DEV/stations.php); has N2 "admin page lists the session under Needs review" "$pg" "$REFB"; hasnt N2b "no 'award' button without a trusted verification" "$(printf '%s' "$pg" | grep -A20 "$REFB" | head -30)" 'value="award"'
r=$(post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=review&ref=$REFB&outcome=no_award&note=checked+the+lid"); has N3 "review without confirming the physical inspection: refused" "$r" "Inspect+the+bin+first"
r=$(post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=review&ref=$REFB&outcome=award&closed=1&note=checked+the+lid"); has N4 "awarding without trusted verification: refused" "$r" "cannot+earn+points"
r=$(post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=review&ref=$REFB&outcome=no_award&closed=1&note=lid+was+closed%2C+nothing+stuck"); has N5 "review with inspection: released without points" "$r" "msg="
chk N6 "FAILED, station free, fault cleared, audited, no penalty" "FAILED 0 1 0" "$(sqlq "SELECT CONCAT(state,' ',(SELECT COUNT(*) FROM stations WHERE code='ST-01' AND fault<>''),' ',(SELECT COUNT(*) FROM audit_log WHERE action='disposal_reviewed' AND target_id='$REFB'),' ',(SELECT COUNT(*) FROM points_ledger WHERE kind='penalty')) FROM disposal_sessions WHERE reference='$REFB'")"
r=$(tap sim-esp32-01 $SB 9000000304); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Aluminum can' >/dev/null
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done open >/dev/null; verify sim-esp32-01 $SB $REF rec >/dev/null
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); r=$(ack sim-esp32-01 $SB $c failed unknown "" ); has N7 "servo close FAILED (possible obstruction): NEEDS_REVIEW, no points yet" "$r" '"state":"NEEDS_REVIEW"'
chk N8 "no points while under review" 0 "$(sqlq "SELECT points FROM users WHERE id=414")"
TA=$(csrf_of $DEV $JD/p3_adm.jar stations.php)
r=$(post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=review&ref=$REF&outcome=award&closed=1&note=removed+a+stuck+can%2C+lid+closed"); has N9 "verified deposit + inspected and closed: administrator may award" "$r" "points+awarded"
chk N10 "awarded once (+10), COMPLETED, reviewer recorded" "10 COMPLETED 1" "$(sqlq "SELECT CONCAT((SELECT points FROM users WHERE id=414),' ',state,' ',reviewed_by IS NOT NULL) FROM disposal_sessions WHERE reference='$REF'")"
r=$(post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=review&ref=$REF&outcome=award&closed=1&note=second+try+again"); has N11 "a second review of the same session: refused (no double award)" "$r" "not+waiting+for+review"

echo "=== 22. Timeouts and recovery"
r=$(tap sim-esp32-01 $SB 9000000305); REF=$(jget "$r" session_ref); due $REF
r=$(tap sim-esp32-01 $SB 9000000306); has T1 "detection timeout enforced on the next device request (no scheduler needed); next student can start" "$r" '"code":"session_started"'
chk T2 "previous session EXPIRED (classification_timeout)" "EXPIRED classification_timeout" "$(sqlq "SELECT CONCAT(state,' ',end_reason) FROM disposal_sessions WHERE reference='$REF'")"
REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Banana peel' >/dev/null; due $REF; o=$(hk)
chk T3 "open command never fetched before its deadline: FAILED (safe: nothing opened), station free" "FAILED open_not_delivered expired" "$(sqlq "SELECT CONCAT(s.state,' ',s.end_reason,' ',c.status) FROM disposal_sessions s JOIN device_commands c ON c.command_id=s.open_command_id WHERE s.reference='$REF'")"
r=$(tap sim-esp32-01 $SB 9000000306); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Banana peel' >/dev/null
CMD=$(cmd_of "$(poll sim-esp32-01 $SB)"); due $REF; sqlq "UPDATE device_commands SET expires_at = NOW() - INTERVAL 1 SECOND WHERE command_id='$CMD'" >/dev/null; hk >/dev/null
chk T4 "open command fetched but never confirmed: NEEDS_REVIEW + a safe-close request queued" "NEEDS_REVIEW open_ack_timeout 1" "$(sqlq "SELECT CONCAT(state,' ',end_reason,' ',(SELECT COUNT(*) FROM device_commands c WHERE c.session_id=s.id AND c.action='close' AND c.status='queued')) FROM disposal_sessions s WHERE reference='$REF'")"
p=$(poll sim-esp32-01 $SB); hasnt T5 "the expired open command is never delivered again" "$p" "$CMD"
r=$(ack sim-esp32-01 $SB $CMD done open); has T6 "a late acknowledgement of the expired command: 410 command_expired (close locally)" "$r" '"code":"command_expired"'; has T6b "...tells the firmware to close locally" "$r" '"close_locally":true'
TA=$(csrf_of $DEV $JD/p3_adm.jar stations.php); post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=review&ref=$REF&outcome=no_award&closed=1&note=lid+found+open%2C+closed+by+hand" >/dev/null
chk T7 "resolved by review (no points)" "FAILED 0" "$(sqlq "SELECT CONCAT(state,' ',points_awarded) FROM disposal_sessions WHERE reference='$REF'")"

echo "=== 23. Device restart and server restart"
r=$(tap sim-esp32-01 $SB 9000000307); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Cardboard box' >/dev/null
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done open >/dev/null
sreq sim-esp32-01 $SB '{"op":"heartbeat","firmware":"sim-1","boot_id":"bootA"}' >/dev/null
r=$(sreq sim-esp32-01 $SB '{"op":"heartbeat","firmware":"sim-1","boot_id":"bootB","compartments":{"bio":{"position":"closed","position_source":"simulated"},"non":{"position":"closed","position_source":"simulated"},"rec":{"position":"closed","position_source":"simulated"}}}')
has D1 "ESP32 restart detected from a new boot_id" "$r" '"restart_detected":true'
chk D2 "restart while waiting for the deposit, lids confirmed closed: FAILED (device_restart), no points, no penalty" "FAILED device_restart 0" "$(sqlq "SELECT CONCAT(state,' ',end_reason,' ',points_awarded) FROM disposal_sessions WHERE reference='$REF'")"
r=$(tap sim-esp32-01 $SB 9000000307); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Cardboard box' >/dev/null
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done open >/dev/null
r=$(sreq sim-esp32-01 $SB '{"op":"heartbeat","firmware":"sim-1","boot_id":"bootC"}')
chk D3 "restart with UNKNOWN lid position: NEEDS_REVIEW (station stays blocked)" "NEEDS_REVIEW device_restart_position_unknown" "$(sqlq "SELECT CONCAT(state,' ',end_reason) FROM disposal_sessions WHERE reference='$REF'")"
TA=$(csrf_of $DEV $JD/p3_adm.jar stations.php); post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=review&ref=$REF&outcome=no_award&closed=1&note=after+restart+lids+closed" >/dev/null
r=$(tap sim-esp32-01 $SB 9000000307); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Cardboard box' >/dev/null
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done open >/dev/null; verify sim-esp32-01 $SB $REF rec >/dev/null; CL=$(cmd_of "$(poll sim-esp32-01 $SB)")
P0=$(sqlq "SELECT points FROM users WHERE id=417")
r=$(sreq sim-esp32-01 $SB '{"op":"heartbeat","firmware":"sim-1","boot_id":"bootD","compartments":{"rec":{"position":"closed","position_source":"simulated"}}}')
chk D4 "restart after a VERIFIED deposit, lid confirmed closed: COMPLETED, paid once" "COMPLETED $((P0+10)) 1" "$(sqlq "SELECT CONCAT(state,' ',(SELECT points FROM users WHERE id=417),' ',(SELECT COUNT(*) FROM points_ledger WHERE ref=CONCAT('earn:session:',reference))) FROM disposal_sessions WHERE reference='$REF'")"
chk D5 "commands pending at the restart are superseded (never executed later)" superseded "$(sqlq "SELECT status FROM device_commands WHERE command_id='$CL'")"
r=$(ack sim-esp32-01 $SB $CL done closed); has D6 "an acknowledgement of a superseded command is refused" "$r" '"code":"command_expired"'
r=$(tap sim-esp32-01 $SB 9000000307); REF=$(jget "$r" session_ref); avail sim-esp32-01 $SB >/dev/null; classify sim-kiosk-01 $SK $REF 'Cardboard box' >/dev/null
c=$(cmd_of "$(poll sim-esp32-01 $SB)"); ack sim-esp32-01 $SB $c done open >/dev/null
docker restart segbin-p3-dev >/dev/null; waitweb $DEV
chk D7 "server restarted during the session: state kept in the database" AWAITING_DEPOSIT "$(st $REF)"
verify sim-esp32-01 $SB $REF rec >/dev/null; c=$(cmd_of "$(poll sim-esp32-01 $SB)"); r=$(ack sim-esp32-01 $SB $c done closed)
has D8 "...and the session completes normally after the restart" "$r" '"state":"COMPLETED"'

echo "=== Heartbeat, status, rate limit, simulator, administrator pages, credentials never shown"
r=$(sreq esp32-st01 $B1 '{"op":"heartbeat","firmware":"esp32-0.9.1","boot_id":"x1","faults":["ultrasonic_bio_timeout"]}'); has W1 "authenticated heartbeat" "$r" '"code":"heartbeat_ok"'
chk W2 "heartbeat stored: time, firmware, faults; fault event logged" "1 esp32-0.9.1 ultrasonic_bio_timeout 1" "$(sqlq "SELECT CONCAT(last_heartbeat_at IS NOT NULL,' ',firmware_version,' ',fault_status,' ',(SELECT COUNT(*) FROM disposal_events WHERE kind='fault' AND device_id=d.id)) FROM devices d WHERE device_uid='esp32-st01'")"
pg=$(curl -s -b $JD/p3_adm.jar $DEV/stations.php); has W3 "admin device list shows online status, firmware and fault" "$pg" "ultrasonic_bio_timeout"
n=0; for s in $B1 $K1 $B2 $SB $SK $SB2; do n=$((n+$(printf '%s' "$pg$(curl -s -b $JD/p3_adm.jar $DEV/bin.php)$(curl -s -b $JD/p3_adm.jar "$DEV/bin_api.php?sim_state=SIM-01")$(curl -s -b $JD/p3_adm.jar $DEV/audit.php)" | grep -c "$s"))); done
chk W4 "no device credential appears in any admin page, the simulator page or its API" 0 "$n"
chk W4b "...nor in the database or the audit log" 0 "$(docker exec $DBC sh -c "mariadb-dump -uroot -p\"\$MARIADB_ROOT_PASSWORD\" $DB" | grep -c -e "$B1" -e "$K1" -e "$SB" -e "$SK")"
TA=$(csrf_of $DEV $JD/p3_adm.jar stations.php); post $DEV $JD/p3_adm.jar "$TA" station_action.php "act=device&uid=esp32-st02&to=revoked&reason=lost" >/dev/null
r=$(sreq esp32-st02 $B2 '{"op":"heartbeat"}'); has W5 "revoked from the admin page: the device stops working immediately" "$r" '"code":"device_revoked"'
ER=$(docker exec segbin-p3-rate php tools/device.php add ST-01 bin_controller "Rate" --uid=esp32-rate >/dev/null; docker exec segbin-p3-rate php tools/device.php issue esp32-rate | secret_of); docker exec segbin-p3-rate php tools/device.php enable esp32-rate >/dev/null
while [ "$(date +%S | sed 's/^0//')" -gt 35 ]; do sleep 1; done
rl=""; for i in $(seq 1 34); do rl="$rl $(sreq esp32-rate $ER '{"op":"heartbeat"}' $RATE | tail -c 4)"; done
has W6 "per-device rate limit (30/minute in this container): further requests get 429" "$rl" "|429"
DT=$(curl -s -b $JD/p3_adm.jar $DEV/bin.php | grep -o 'csrf: "[a-f0-9]*"' | sed 's/csrf: "//;s/"//')
simx(){ curl -s -m 20 -b $JD/p3_adm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: ${2:-$DT}" -d "$1" $DEV/bin_api.php; }
r=$(simx '{"action":"sim","station":"SIM-01","op":"tap","uid":"9000000301","event_id":"sim-1-aaaaaaa"}' wrong); has K1 "simulator without CSRF token: denied" "$r" '"code":"denied"'
r=$(simx '{"action":"sim","station":"ST-01","op":"tap","uid":"P3REAL01","event_id":"sim-1-bbbbbbb"}'); has K2 "simulator cannot drive a PHYSICAL station" "$r" '"code":"no_sim_station"'
r=$(simx '{"action":"sim","station":"SIM-01","op":"tap","uid":"P3REAL01","event_id":"sim-1-ccccccc"}'); has K3 "simulator cannot use a REAL card" "$r" '"code":"card_not_allowed_here"'
r=$(simx '{"action":"sim","station":"SIM-01","op":"tap","uid":"9000000301","event_id":"sim-1-ddddddd"}'); REF=$(jget "$r" session_ref); has K4 "simulator tap (acts as the simulated ESP32)" "$r" '"code":"session_started"'
simx '{"action":"sim","station":"SIM-01","op":"availability","compartments":{"rec":"full"},"event_id":"sim-1-e0e0e0e0"}' >/dev/null; r=$(simx '{"action":"sim","station":"SIM-01","op":"classify","session_ref":"'$REF'","label":"Plastic bottle","confidence":0.9,"event_id":"sim-1-eeeeeee"}'); has K5 "simulator obeys the same rules: compartment reported full -> refused" "$r" '"code":"compartment_unavailable"'
r=$(simx '{"action":"sim","station":"SIM-01","op":"tap","uid":"9000000301","event_id":"sim-1-fffffff"}'); REF=$(jget "$r" session_ref)
r=$(simx '{"action":"sim_timeout","station":"SIM-01"}'); has K6 "simulator 'deadline now' applies the real timeout logic" "$r" '"code":"timeout_applied"'; chk K6b "...session EXPIRED, logged" EXPIRED "$(st $REF)"
thr_clear; login $DEV $JD/p3_stu.jar sam@p3.local "$STU" >/dev/null
r=$(curl -s -b $JD/p3_stu.jar -H 'Content-Type: application/json' -d '{"action":"sim","station":"SIM-01","op":"tap","uid":"9000000301","event_id":"sim-1-ggggggg"}' $DEV/bin_api.php); has K7 "a student session cannot use the simulator" "$r" '"code":"denied"'
chk K8 "simulator page (admin, development)" 200 "$(code -b $JD/p3_adm.jar $DEV/bin.php)"

echo "=== Manual point adjustments: password re-authentication, confirmation, reason, audit"
TP=$(csrf_of $DEV $JD/p3_adm.jar points.php)
r=$(post $DEV $JD/p3_adm.jar "$TP" points.php "act=adjust&user_id=401&delta=7&reason=missing+password+test&confirm=1&rk=$(openssl rand -hex 16)"); has J1 "no password: refused" "$r" "password"
r=$(post $DEV $JD/p3_adm.jar "$TP" points.php "act=adjust&user_id=401&delta=7&reason=wrong+password+test&confirm=1&password=nope&rk=$(openssl rand -hex 16)"); has J2 "wrong password: refused" "$r" "password"
r=$(post $DEV $JD/p3_adm.jar "$TP" points.php "act=adjust&user_id=401&delta=7&reason=no+confirmation+test&password=$ADM&rk=$(openssl rand -hex 16)"); has J3 "no explicit confirmation: refused" "$r" "confirm"
chk J4 "nothing booked by the refused attempts" 0 "$(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='adjustment' AND user_id=401")"
r=$(post $DEV $JD/p3_adm.jar "$TP" points.php "act=adjust&user_id=401&delta=7&reason=correction+of+a+lost+deposit&confirm=1&password=$ADM&rk=$(openssl rand -hex 16)"); has J5 "password + confirmation + reason: recorded" "$r" "msg="
chk J6 "booked once in the ledger and audited (re-authenticated)" "1 1" "$(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='adjustment' AND user_id=401") $(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='points_adjusted' AND detail LIKE '%reauthenticated%'")"
for i in 1 2 3 4 5 6; do post $DEV $JD/p3_adm.jar "$TP" points.php "act=adjust&user_id=401&delta=1&reason=brute+force+test&confirm=1&password=guess$i&rk=$(openssl rand -hex 16)" >/dev/null; done
r=$(post $DEV $JD/p3_adm.jar "$TP" points.php "act=adjust&user_id=401&delta=1&reason=after+lockout+test&confirm=1&password=$ADM&rk=$(openssl rand -hex 16)"); has J7 "repeated wrong passwords: re-authentication throttled" "$r" "Too+many"
thr_clear

echo "=== 25/27. Production isolation and the legacy endpoint"
r=$(sreq sim-esp32-01 $SB '{"op":"heartbeat"}' $PROD); has Z1 "production: a simulated device is refused (simulated_device_disabled)" "$r" '"code":"simulated_device_disabled"'
r=$(tap sim-esp32-01 $SB 9000000301 $PROD); has Z1b "...also for taps" "$r" '|403'
r=$(sreq esp32-st01 $B1 '{"op":"heartbeat"}' $PROD); has Z2 "production: a physical device works" "$r" '"code":"heartbeat_ok"'
thr_clear; login $PROD $JD/p3_padm.jar admin@p3.local "$ADM" >/dev/null
chk Z3 "production: simulator page does not exist" 404 "$(code -b $JD/p3_padm.jar $PROD/bin.php)"
PT=$(csrf_of $PROD $JD/p3_padm.jar admin.php)
r=$(curl -s -b $JD/p3_padm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $PT" -d '{"action":"sim","station":"SIM-01","op":"tap","uid":"9000000301","event_id":"sim-1-hhhhhhh"}' $PROD/bin_api.php); has Z4 "production: simulator API refused even for an administrator" "$r" '"code":"denied"'
pg=$(curl -s -b $JD/p3_padm.jar $PROD/stations.php); hasnt Z5 "production admin page hides simulated stations and devices" "$pg" "SIM-01"; has Z5b "...but shows the physical ones" "$pg" "ST-01"
TPA=$(csrf_of $PROD $JD/p3_padm.jar stations.php); r=$(post $PROD $JD/p3_padm.jar "$TPA" station_action.php "act=bypass&code=SIM-01&on=1"); has Z6 "production: availability bypass refused" "$r" "development+mode"
r=$(post $DEV $JD/p3_adm.jar "$(csrf_of $DEV $JD/p3_adm.jar stations.php)" station_action.php "act=bypass&code=ST-01&on=1"); has Z7 "development: bypass refused for a PHYSICAL station" "$r" "simulated+stations"
ps=$(curl -s $PROD/public_stats.php); has Z8 "public statistics count no simulated disposals" "$ps" '"items":0'
for base in $DEV $PROD; do
  r=$(curl -s -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"key":"segbin-2026","action":"deposit","rfid":"P3REAL01","chosen":"rec","actual":"rec"}' $base/bin_api.php); has Z9 "legacy shared-key deposit endpoint: 410 replaced ($base)" "$r" '|410'
  r=$(curl -s -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"action":"tap","rfid":"P3REAL01"}' $base/bin_api.php); has Z10 "legacy anonymous tap: 410 replaced ($base)" "$r" '|410'
done
has Z11 "public bin status read still works" "$(curl -s $PROD/bin_api.php?status=1)" '"full"'

echo "=== 26. Final integrity"
o=$(docker exec segbin-p3-dev php tools/reconcile.php 2>&1; echo "exit=$?"); has Y1 "ledger reconciliation after all scenarios: consistent" "$o" "exit=0"
chk Y2 "no real account earned disposal points (no trusted physical verification exists)" 0 "$(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='earn' AND is_simulated=0")"
chk Y3 "every earning belongs to exactly one COMPLETED session" "0" "$(sqlq "SELECT COUNT(*) FROM points_ledger l LEFT JOIN disposal_sessions s ON l.ref = CONCAT('earn:session:', s.reference) WHERE l.kind='earn' AND (s.id IS NULL OR s.state <> 'COMPLETED')")"
chk Y4 "no session holds a station in a final state; active ones only in active states" 0 "$(sqlq "SELECT COUNT(*) FROM disposal_sessions WHERE (active_station IS NOT NULL) <> (state NOT IN ('COMPLETED','REJECTED','CANCELLED','EXPIRED','FAILED'))")"
chk Y5 "no negative balance" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE points < 0")"
chk Y6 "no automatic penalties" 0 "$(sqlq "SELECT COUNT(*) FROM points_ledger WHERE kind='penalty'")"
chk Y7 "teammate public-home files byte-identical to origin/WebApp" "" "$(git diff origin/WebApp -- index.html app.css app.js home.js intro.js intro.css style.css catalog.js guide.js)"
chk Y8 "live database unchanged" "$LIVE0" "$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM points_ledger))")"
teardown
echo; echo "RESULT: $P passed, $F failed"
