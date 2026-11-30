#!/usr/bin/env bash
# Phase 1 acceptance tests. Real HTTP requests (curl), CLI tools and SQL against THROW-AWAY containers and scratch databases.
# The live database (segbin_db) is only READ at the end (integrity check). Run from the project folder, Docker stack up:
#     bash tests/phase1.sh setup      create scratch DB (copy of a backup) + 3 test web containers (8081 dev, 8082 prod, 8083 broken DB)
#     bash tests/phase1.sh run        run all tests
#     bash tests/phase1.sh teardown   remove the containers and scratch databases
# Needs: docker, curl, a backup .sql from tools/backup (path in BACKUP_SQL, default: newest ../segbin_backups/*.sql)
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=ncp3106_2026_dinocencio-web; DBC=ncp3106_2026_dinocencio-db-1
DBNAME=segbin_p1_existing
DEV=http://localhost:8081; PROD=http://localhost:8082; BAD=http://localhost:8083; LIVE=http://localhost:8080
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"   # must be a PRE-migration dump

dbpass() { docker exec $DBC printenv MARIADB_ROOT_PASSWORD; }
sqlx() { docker exec $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1 -e \"$2\""; }   # sqlx <db> <sql>
sqlq() { sqlx $DBNAME "$1"; }
runweb() { local name=$1 port=$2; shift 2; docker run -d --rm --name "$name" --network $NET -p "$port:80" -v "$ROOT:/var/www/html" -e DB_HOST=db -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production -e DEVICE_CRED_KEY=$(openssl rand -hex 32) "$@" $IMG >/dev/null; }

if [ "${1:-}" = "setup" ]; then
  [ -f "$BACKUP_SQL" ] || { echo "no backup file found"; exit 1; }
  sqlx "" "DROP DATABASE IF EXISTS $DBNAME"
  sed "s/\`segbin_db\`/\`$DBNAME\`/g" "$BACKUP_SQL" | docker exec -i $DBC sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"'
  docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DBNAME -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php | tail -2
  docker rm -f segbin-p1-dev segbin-p1-prod segbin-p1-bad >/dev/null 2>&1
  runweb segbin-p1-dev 8081 -e DB_NAME=$DBNAME -e APP_ENV=development
  runweb segbin-p1-prod 8082 -e DB_NAME=$DBNAME
  runweb segbin-p1-bad 8083 -e DB_NAME=segbin_does_not_exist -e DB_HOST=nonexistent-host
  sleep 3; echo "containers up"; exit 0
fi
if [ "${1:-}" = "teardown" ]; then
  docker rm -f segbin-p1-dev segbin-p1-prod segbin-p1-bad >/dev/null 2>&1
  for d in segbin_p1_existing segbin_p1_m_fresh segbin_p1_m_int segbin_p1_m_exist; do sqlx "" "DROP DATABASE IF EXISTS $d"; done
  echo "torn down"; exit 0
fi

P=0; F=0
LIVE_R5=$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM redeems))")   # live rows before the run (compared in R5)
chk()  { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has()  { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.140s]\n' "$1" "$2" "$4" "$3";; esac; }
hasnt(){ case "$3" in *"$4"*) F=$((F+1)); printf 'FAIL %-5s %s [unexpectedly found: %s]\n' "$1" "$2" "$4";; *) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; esac; }
code() { curl -s -o /dev/null -m 10 -w '%{http_code}' "$@"; }
jpost(){ curl -s -m 10 -b "$2" -c "$2" -H 'Content-Type: application/json' -d "$3" "$1"; }
login(){ jpost "$1/auth.php" "$2" "{\"action\":\"login\",\"id\":\"$3\",\"password\":\"$4\"}"; }
csrf_of(){ curl -s -m 10 -b "$2" -c "$2" "$1/$3" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
thr_clear(){ sqlq "DELETE FROM login_attempts" >/dev/null; }
codeof(){ grep -oE '[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}' | head -1; }
cli(){ docker exec segbin-p1-prod php "$@"; }
ADMPW='Adm1n-Passw0rd'; STUPW='Stud3nt-Passw0rd'
reg(){ jpost "$PROD/auth.php" $JD/p1_anon.jar "{\"action\":\"register\",\"name\":\"$1\",\"email\":\"$2\",\"password\":\"$3\",\"code\":\"$4\"}"; }
JD=$(cygpath -m "$(mktemp -d)" 2>/dev/null || mktemp -d)   # jar/output folder usable by both bash and native curl
rm -f $JD/p1_*.jar

echo "=== A. Web exposure: real HTTP requests against the production-mode container ($PROD)"
for p in .git/HEAD .git/config .git/ .git .env .env.example .vscode/launch.json Dockerfile docker-compose.yml .gitignore .dockerignore .htaccess \
         segbin_db.sql segbin_update.sql segbin_dev_cards.sql migrations/001_phase1_foundation.sql SETUP.md docs/DB_RECONSTRUCTION.md docs/ tools/card.php tools/migrate.php tools/ \
         lib/security.php lib/env.php lib/ tests/phase1.sh tests/ config.php layout.php inference_config.php items.php backups/ segbin_backups/ '%2egit/HEAD'; do
  chk A1 "403 for /$p" 403 "$(code "$PROD/$p")"
done
chk A1b "encoded slash path not served (404/403, never 200)" yes "$([ "$(code "$PROD/.git%2fHEAD")" != 200 ] && echo yes || echo no)"
for p in index.html login.html app.css style.css script.js assets/logo.png public_stats.php; do chk A2 "still served: /$p" 200 "$(code "$PROD/$p")"; done
chk A3 "directory listing off (/assets/)" 403 "$(code "$PROD/assets/")"
hdr=$(curl -sI -m 8 "$PROD/login.html"); has A4 "security header X-Content-Type-Options" "$hdr" "nosniff"

echo "=== B. Admin provisioning + activation-code registration (prod container)"
out=$(cli tools/provision_admin.php); ACODE=$(echo "$out" | codeof)
has B1 "provision_admin prints a one-time code, no password" "$out" "Activation"
hasnt B1b "no password / hardcoded credential in provisioning output" "$out" "password:"
r=$(reg "Test Admin" admin1@test.local "$ADMPW" "$ACODE"); has B2 "admin registers with the code" "$r" '"ok":true'
chk B3 "account created as admin" admin "$(sqlq "SELECT role FROM users WHERE email='admin1@test.local'")"
r=$(reg "Replay" replay@test.local "$ADMPW" "$ACODE"); has B4 "same code cannot be used twice" "$r" '"ok":false'
chk B4b "no second account from reused code" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE email='replay@test.local'")"
has B5 "public card list removed (action=cards)" "$(jpost $PROD/auth.php $JD/p1_anon.jar '{"action":"cards"}')" "Unknown request"
hasnt B5b "no card UIDs leaked by auth.php" "$(jpost $PROD/auth.php $JD/p1_anon.jar '{"action":"cards"}')" "9000000001"
r=$(jpost $PROD/auth.php $JD/p1_anon.jar '{"action":"register","name":"Old Way","rfid":"9000000001","email":"old@test.local","password":"Whatever123"}'); has B6 "old register (card number only, admin card) rejected" "$r" '"ok":false'
chk B6b "no account for the unregistered simulated admin card" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE rfid='9000000001'")"

echo "=== C. Login, session cookie, admin card/code issuing"
thr_clear
pre=$(curl -s -m 8 -D - -o /dev/null -c $JD/p1_adm.jar -H 'Content-Type: application/json' -d '{"action":"login","id":"nobody@x","password":"x"}' $PROD/auth.php | grep -i '^set-cookie' | head -1)
has C1 "cookie is HttpOnly" "$pre" "HttpOnly"; has C2 "cookie is SameSite=Lax" "$pre" "SameSite=Lax"
sid1=$(grep PHPSESSID $JD/p1_adm.jar | awk '{print $7}')
r=$(login $PROD $JD/p1_adm.jar admin1@test.local "$ADMPW"); has C3 "admin login works" "$r" 'admin.php'
sid2=$(grep PHPSESSID $JD/p1_adm.jar | awk '{print $7}')
[ -n "$sid1" ] && [ "$sid1" != "$sid2" ] && chk C4 "session id regenerated on login" yes yes || chk C4 "session id regenerated on login" yes "no ($sid1 / $sid2)"
chk C5 "admin dashboard loads" 200 "$(code -b $JD/p1_adm.jar $PROD/admin.php)"
chk C6 "codes page loads for admin" 200 "$(code -b $JD/p1_adm.jar $PROD/codes.php)"
T=$(csrf_of $PROD $JD/p1_adm.jar codes.php)
chk C7 "add_card without CSRF token is refused" 403 "$(code -b $JD/p1_adm.jar -d 'act=add_card&uid=T1ST0001&role=student' $PROD/codes.php)"
curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=t1:st-0001&role=student&label=Test+student+1" $PROD/codes.php
chk C8 "card added, UID normalised (t1:st-0001 -> T1ST0001)" 1 "$(sqlq "SELECT COUNT(*) FROM cards WHERE rfid='T1ST0001'")"
chk C8b "card add refused for reserved simulated range in production" 0 "$(curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=9000000077&role=student" $PROD/codes.php; sqlq "SELECT COUNT(*) FROM cards WHERE rfid='9000000077'")"
curl -s -o /dev/null -b $JD/p1_adm.jar -c $JD/p1_adm.jar -d "csrf=$T&act=issue&uid=T1ST0001" $PROD/codes.php
pg=$(curl -s -b $JD/p1_adm.jar -c $JD/p1_adm.jar $PROD/codes.php); SCODE=$(echo "$pg" | grep -o '<code>[^<]*</code>' | sed 's/<[^>]*>//g'); has C9 "code shown to admin once after issuing" "$pg" "Activation code for card T1ST0001"
pg2=$(curl -s -b $JD/p1_adm.jar $PROD/codes.php); hasnt C10 "code is NOT shown again on reload" "$pg2" "Activation code for card T1ST0001"
hasnt C11 "no code_hash / 64-hex value in the page" "$pg2" "$(sqlq "SELECT code_hash FROM activation_codes ORDER BY id DESC LIMIT 1")"
chk C12 "only a hash is stored (no plaintext code in DB)" 0 "$(sqlq "SELECT COUNT(*) FROM activation_codes WHERE code_hash='$SCODE' OR code_hash='${SCODE//-/}'")"
chk C12b "stored value is a 64-char hash" 64 "$(sqlq "SELECT LENGTH(code_hash) FROM activation_codes ORDER BY id DESC LIMIT 1")"
chk C13 "code is bound to the card + role" "T1ST0001 student" "$(sqlq "SELECT CONCAT(card_uid,' ',role) FROM activation_codes ORDER BY id DESC LIMIT 1")"
chk C14 "expiry is about 7 days" 7 "$(sqlq "SELECT DATEDIFF(expires_at, NOW()) FROM activation_codes ORDER BY id DESC LIMIT 1")"

echo "=== D. Student registration, role injection, bad codes"
thr_clear
r=$(reg "Student One" stud1@test.local "$STUPW" "$SCODE"); has D1 "student registers with admin-issued code" "$r" '"ok":true'
chk D2 "student account: right card, role student" "T1ST0001 student 0" "$(sqlq "SELECT CONCAT(rfid,' ',role,' ',is_simulated) FROM users WHERE email='stud1@test.local'")"
curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=T1ST0002&role=student" $PROD/codes.php
C2=$(cli tools/card.php code T1ST0002 | codeof)
r=$(jpost $PROD/auth.php $JD/p1_anon.jar "{\"action\":\"register\",\"name\":\"Sneaky\",\"role\":\"admin\",\"email\":\"sneaky@test.local\",\"password\":\"$STUPW\",\"code\":\"$C2\"}")
chk D3 "extra role=admin field cannot elevate (role stays student)" student "$(sqlq "SELECT role FROM users WHERE email='sneaky@test.local'")"
curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=T1ST0003&role=student" $PROD/codes.php
C3=$(cli tools/card.php code T1ST0003 | codeof); sqlq "UPDATE activation_codes SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE card_uid='T1ST0003'" >/dev/null
r=$(reg "Late" late@test.local "$STUPW" "$C3"); has D4 "expired code rejected" "$r" '"ok":false'; chk D4b "no account from expired code" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE email='late@test.local'")"
curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=T1ST0004&role=student" $PROD/codes.php
C4=$(cli tools/card.php code T1ST0004 | codeof); curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=revoke&uid=T1ST0004" $PROD/codes.php
r=$(reg "Revoked" revoked@test.local "$STUPW" "$C4"); has D5 "revoked code rejected" "$r" '"ok":false'
r=$(reg "Guess" guess@test.local "$STUPW" "AAAA-BBBB-CCCC"); has D6 "invented code rejected" "$r" '"ok":false'
r=$(reg "Short" short@test.local "short" "$C2"); has D7 "weak password (<8) rejected" "$r" '"ok":false'
curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=T1ST0008&role=student" $PROD/codes.php; C8=$(cli tools/card.php code T1ST0008 | codeof)
r=$(reg "Dup Email" stud1@test.local "$STUPW" "$C8"); has D8 "duplicate email rejected without consuming the code" "$r" '"ok":false'; chk D8b "code still unused after duplicate-email failure" 1 "$(sqlq "SELECT COUNT(*) FROM activation_codes WHERE card_uid='T1ST0008' AND used_at IS NULL AND revoked_at IS NULL")"
r=$(reg "Dev Card" dev@test.local "$STUPW" "$(sqlq "SELECT 1" >/dev/null; cli tools/card.php code 9000000003 | codeof)"); has D9 "simulated-card code unusable in production mode" "$r" '"ok":false'

echo "=== E. Atomic registration under concurrency (12 parallel requests per scenario)"
thr_clear
curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=T1ST0005&role=student" $PROD/codes.php
RC=$(cli tools/card.php code T1ST0005 | codeof)
seq 1 12 | xargs -P 12 -I{} sh -c "curl -s -m 25 -H 'Content-Type: application/json' -d '{\"action\":\"register\",\"name\":\"Race {}\",\"email\":\"race{}@test.local\",\"password\":\"RacePassw0rd\",\"code\":\"$RC\"}' $PROD/auth.php; echo" > $JD/p1_race.out
chk E1 "same code x12 parallel: exactly one success" 1 "$(grep -c '"ok":true' $JD/p1_race.out)"
chk E2 "exactly one account for the card" 1 "$(sqlq "SELECT COUNT(*) FROM users WHERE rfid='T1ST0005'")"
chk E3 "code marked used by that account" 1 "$(sqlq "SELECT COUNT(*) FROM activation_codes a JOIN users u ON u.id=a.used_by WHERE a.card_uid='T1ST0005' AND a.used_at IS NOT NULL")"
thr_clear
curl -s -o /dev/null -b $JD/p1_adm.jar -d "csrf=$T&act=add_card&uid=T1ST0006&role=student" $PROD/codes.php
CA=$(cli tools/card.php code T1ST0006 | codeof); CB=$(cli tools/card.php code T1ST0006 | codeof)
sqlq "UPDATE activation_codes SET revoked_at=NULL WHERE card_uid='T1ST0006'" >/dev/null   # force TWO simultaneously valid codes for one card
chk E4 "fixture: two valid codes for one card" 2 "$(sqlq "SELECT COUNT(*) FROM activation_codes WHERE card_uid='T1ST0006' AND used_at IS NULL AND revoked_at IS NULL")"
{ for i in 1 2 3 4 5 6; do echo "$CA a$i"; echo "$CB b$i"; done; } | xargs -P 12 -L1 sh -c "curl -s -m 25 -H 'Content-Type: application/json' -d '{\"action\":\"register\",\"name\":\"Two \$1\",\"email\":\"two\$1@test.local\",\"password\":\"RacePassw0rd\",\"code\":\"'\$0'\"}' $PROD/auth.php; echo" > $JD/p1_race2.out
chk E5 "two codes, one card, 12 parallel: exactly one success" 1 "$(grep -c '"ok":true' $JD/p1_race2.out)"
chk E6 "exactly one account for the card" 1 "$(sqlq "SELECT COUNT(*) FROM users WHERE rfid='T1ST0006'")"

echo "=== F. Throttling"
thr_clear
codes=""; for i in 1 2 3 4 5 6; do codes="$codes $(code -c $JD/p1_thr.jar -H 'Content-Type: application/json' -d '{"action":"login","id":"admin1@test.local","password":"wrong"}' $PROD/auth.php)"; done
chk F1 "6 wrong logins: first 5 answered, 6th blocked (429)" "200 200 200 200 200 429" "$(echo $codes)"
chk F2 "even the correct password is blocked while throttled" 429 "$(code -H 'Content-Type: application/json' -d "{\"action\":\"login\",\"id\":\"admin1@test.local\",\"password\":\"$ADMPW\"}" $PROD/auth.php)"
thr_clear
chk F3 "after the window/clear the correct password works" 200 "$(code -H 'Content-Type: application/json' -d "{\"action\":\"login\",\"id\":\"admin1@test.local\",\"password\":\"$ADMPW\"}" $PROD/auth.php)"
thr_clear
codes=""; for i in 1 2 3 4 5 6 7 8 9; do codes="$codes $(code -H 'Content-Type: application/json' -d '{"action":"register","name":"Brute Force","email":"bf@test.local","password":"Whatever123","code":"ZZZZ-ZZZZ-ZZZZ"}' $PROD/auth.php)"; done
chk F4 "wrong activation codes: 8 answered, then 429" "200 200 200 200 200 200 200 200 429" "$(echo $codes)"
thr_clear

echo "=== G. Access control (prod): student vs admin vs anonymous"
login $PROD $JD/p1_stu.jar stud1@test.local "$STUPW" >/dev/null
for p in admin.php codes.php camera.php bin.php index.php "form.php" "infer_api.php?status=1" points.php rewards.php audit.php; do chk G1 "student blocked from /$p" 403 "$(code -b $JD/p1_stu.jar "$PROD/$p")"; done
chk G2 "student can open own dashboard" 200 "$(code -b $JD/p1_stu.jar $PROD/user.php)"
chk G3 "anonymous redirected from admin.php" 302 "$(code $PROD/admin.php)"
chk G3b "anonymous infer_api rejected" 401 "$(code "$PROD/infer_api.php?status=1")"
chk G4 "admin can open camera diagnostics" 200 "$(code -b $JD/p1_adm.jar $PROD/camera.php)"
r=$(curl -s -b $JD/p1_adm.jar "$PROD/infer_api.php?status=1"); has G5 "admin infer_api status returns JSON state" "$r" '"state"'
CT=$(csrf_of $PROD $JD/p1_adm.jar camera.php); [ -z "$CT" ] && CT=$(grep -o '"csrf":"[a-f0-9]*"' <(curl -s -b $JD/p1_adm.jar $PROD/camera.php) | head -1 | sed 's/.*:"//;s/"//')
dep0=$(sqlq "SELECT COUNT(*) FROM deposits"); led0=$(sqlq "SELECT SUM(points) FROM users")
r=$(curl -s -b $JD/p1_adm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $CT" -d '{"image":"AAAA"}' $PROD/infer_api.php); has G6 "Detect Once with bad frame is rejected, not trusted" "$r" '"ok":false'
chk G7 "Detect Once creates no deposit and awards no points" "$dep0 $led0" "$(sqlq "SELECT COUNT(*) FROM deposits") $(sqlq "SELECT SUM(points) FROM users")"
chk G8 "student cannot call infer_api POST" 403 "$(code -b $JD/p1_stu.jar -H 'Content-Type: application/json' -d '{"image":"AAAA"}' $PROD/infer_api.php)"
chk G9 "simulator page not found in production (even for admin)" 404 "$(code -b $JD/p1_adm.jar $PROD/bin.php)"
hasnt G10 "simulator link absent from admin nav in production" "$(curl -s -b $JD/p1_adm.jar $PROD/admin.php)" "bin.php"
hasnt G10b "student nav has no simulator or camera link" "$(curl -s -b $JD/p1_stu.jar $PROD/user.php)" "camera.php"

echo "=== H. Hardware / legacy deposit endpoint fails closed"
pts0=$(sqlq "SELECT points FROM users WHERE email='stud1@test.local'")
for base in $PROD $DEV; do
  r=$(curl -s -m 8 -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"key":"segbin-2026","action":"deposit","rfid":"T1ST0001","chosen":"rec","actual":"rec"}' $base/bin_api.php); has H1 "old default key + hardware deposit refused: 410 replaced ($base)" "$r" '|410'
  K=$(printf 'simulator' | openssl dgst -sha256 -hmac 'segbin-2026' | awk '{print $2}' | cut -c1-32)
  r=$(curl -s -m 8 -w '|%{http_code}' -H 'Content-Type: application/json' -d "{\"key\":\"$K\",\"source\":\"simulator\",\"action\":\"tap\",\"rfid\":\"9000000002\"}" $base/bin_api.php); has H2 "forged simulator key refused ($base)" "$r" '|410'
  r=$(curl -s -m 8 -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"action":"tap","rfid":"T1ST0001"}' $base/bin_api.php); has H3 "anonymous tap refused ($base)" "$r" '|410'
done
chk H4 "student balance unchanged by those attempts" "$pts0" "$(sqlq "SELECT points FROM users WHERE email='stud1@test.local'")"
chk H4b "no deposit rows created by those attempts" "$dep0" "$(sqlq "SELECT COUNT(*) FROM deposits")"
r=$(curl -s -b $JD/p1_stu.jar -m 8 -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"action":"tap","rfid":"9000000002"}' $DEV/bin_api.php 2>/dev/null); has H5 "student session cannot use the old simulator calls (dev mode)" "$r" '|410'
r=$(curl -s $PROD/bin_api.php?status=1); has H6 "status read works without login" "$r" '"full"'; hasnt H6b "status leaks no names/deposits" "$r" "full_name"
chk H7 "no BIN_KEY / hardware secret in app responses" 0 "$(curl -s $PROD/login.html $PROD/bin_api.php?status=1 | grep -c 'segbin-2026')"
has H8 "no BIN_KEY set in the running container (fails closed, site still works)" "$(docker exec segbin-p1-prod printenv | grep -c '^BIN_KEY=')" "0"

echo "=== I. Simulator (development mode only): admin-only, simulated accounts only"
login $DEV $JD/p1_dadm.jar admin1@test.local "$ADMPW" >/dev/null; login $DEV $JD/p1_dstu.jar stud1@test.local "$STUPW" >/dev/null
chk I1 "admin opens simulator in development mode" 200 "$(code -b $JD/p1_dadm.jar $DEV/bin.php)"
chk I2 "student cannot open simulator" 403 "$(code -b $JD/p1_dstu.jar $DEV/bin.php)"
has I3 "development banner visible" "$(curl -s -b $JD/p1_dadm.jar $DEV/admin.php)" "DEVELOPMENT MODE"
hasnt I3b "no development banner in production" "$(curl -s -b $JD/p1_adm.jar $PROD/admin.php)" "DEVELOPMENT MODE"
DT=$(curl -s -b $JD/p1_dadm.jar $DEV/bin.php | grep -o 'csrf: "[a-f0-9]*"' | sed 's/csrf: "//;s/"//')
sim() { curl -s -m 8 -b $JD/p1_dadm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $1" -d "$2" $DEV/bin_api.php; }
# Phase 3: one complete simulated disposal through the simulator API (same state machine as the hardware). simflow <jar> <csrf> <base> <uid> [label]
sf_get(){ printf '%s' "$1" | grep -o "\"$2\":\"[^\"]*\"" | head -1 | sed "s/\"$2\":\"//;s/\"$//"; }
simflow(){ local jar=$1 tok=$2 base=$3 uid=$4 label=${5:-Plastic bottle} r ref cat cmd
  sx(){ curl -s -m 20 -b $jar -c $jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $tok" -d "$1" $base/bin_api.php; }
  ev(){ echo "t-$(openssl rand -hex 8)"; }
  r=$(sx "{\"action\":\"sim\",\"station\":\"SIM-01\",\"op\":\"tap\",\"uid\":\"$uid\",\"event_id\":\"$(ev)\"}"); ref=$(sf_get "$r" session_ref)
  sx "{\"action\":\"sim\",\"station\":\"SIM-01\",\"op\":\"availability\",\"compartments\":{\"bio\":\"available\",\"non\":\"available\",\"rec\":\"available\"},\"event_id\":\"$(ev)\"}" >/dev/null
  r=$(sx "{\"action\":\"sim\",\"station\":\"SIM-01\",\"op\":\"classify\",\"session_ref\":\"$ref\",\"label\":\"$label\",\"confidence\":0.95,\"event_id\":\"$(ev)\"}"); cat=$(sf_get "$r" category)
  cmd=$(sf_get "$(sx '{"action":"sim","station":"SIM-01","op":"poll"}')" command_id)
  sx "{\"action\":\"sim\",\"station\":\"SIM-01\",\"op\":\"ack\",\"command_id\":\"$cmd\",\"result\":\"done\",\"position\":\"open\",\"position_source\":\"simulated\"}" >/dev/null
  sx "{\"action\":\"sim\",\"station\":\"SIM-01\",\"op\":\"verify\",\"session_ref\":\"$ref\",\"compartment\":\"$cat\",\"event_id\":\"$(ev)\"}" >/dev/null
  cmd=$(sf_get "$(sx '{"action":"sim","station":"SIM-01","op":"poll"}')" command_id)
  sx "{\"action\":\"sim\",\"station\":\"SIM-01\",\"op\":\"ack\",\"command_id\":\"$cmd\",\"result\":\"done\",\"position\":\"closed\",\"position_source\":\"simulated\"}"; }
docker exec segbin-p1-dev php tools/device.php seed-sim >/dev/null 2>&1   # simulated station SIM-01 (Phase 3)
has I4 "simulator without valid CSRF token refused" "$(sim wrong '{"action":"sim","op":"tap","uid":"9000000002","event_id":"p1-i4-000001"}')" '"denied"'
has I5 "tap simulated student works (disposal session started)" "$(sim "$DT" '{"action":"sim","op":"tap","uid":"9000000002","event_id":"p1-i5-000001"}')" '"ok":true'
has I6 "tap REAL student refused at the simulated station" "$(sim "$DT" '{"action":"sim","op":"tap","uid":"T1ST0001","event_id":"p1-i6-000001"}')" 'card_not_allowed_here'
r=$(sim "$DT" '{"action":"deposit","rfid":"T1ST0001","chosen":"rec","item":"Plastic bottle"}'); has I7 "deposit for REAL student refused" "$r" '"ok":false'
r=$(simflow $JD/p1_dadm.jar "$DT" $DEV 9000000002 'Plastic bottle'); has I8 "complete simulated disposal session for the simulated student" "$r" '"state":"COMPLETED"'
chk I9 "real student's balance still unchanged" "$pts0" "$(sqlq "SELECT points FROM users WHERE email='stud1@test.local'")"
chk I10 "points went to the simulated account only" 10 "$(sqlq "SELECT points FROM users WHERE rfid='9000000002'")"
r=$(sim "$DT" '{"action":"deposit","rfid":"9000000002","chosen":"rec","actual":"rec"}'); has I11 "browser-supplied category is ignored (needs a known item)" "$r" '"ok":false'
chk I12 "reward inventory is not touched by the simulator (redeems unchanged)" 0 "$(sqlq "SELECT COUNT(*) FROM redeems")"

echo "=== J. Statistics exclude simulated data in production"
ps=$(curl -s $PROD/public_stats.php)
has J1 "public stats: 0 accepted items (only simulated deposit exists)" "$ps" '"items":0'
has J2 "public stats: 0 points counted" "$ps" '"points":0'
SIMN=$(sqlq "SELECT full_name FROM users WHERE rfid='9000000002'" | awk '{print $1}')   # name of the simulated student in THIS database (differs between machines)
chk J0 "fixture: the simulated student has a name to look for" yes "$([ -n "$SIMN" ] && echo yes || echo no)"
hasnt J3 "leaderboard does not show the simulated student" "$ps" "$SIMN"
hasnt J4 "recent activity does not show simulated deposits" "$ps" "Plastic bottle"
hasnt J5 "admin dashboard (production) hides simulated student" "$(curl -s -b $JD/p1_adm.jar $PROD/admin.php)" "$SIMN"
has J6 "admin dashboard (development) includes simulated student" "$(curl -s -b $JD/p1_dadm.jar $DEV/admin.php)" "$SIMN"
hasnt J7 "public stats also hide it in development mode" "$(curl -s $DEV/public_stats.php)" "$SIMN"

echo "=== K. Role/status re-validated from the database on every request"
sqlq "UPDATE users SET status='disabled' WHERE email='stud1@test.local'" >/dev/null
chk K1 "disabled student loses access immediately" 302 "$(code -b $JD/p1_stu.jar $PROD/user.php)"
sqlq "UPDATE users SET status='active' WHERE email='stud1@test.local'" >/dev/null
a2=$(cli tools/provision_admin.php | codeof); reg "Second Admin" admin2@test.local "$ADMPW" "$a2" >/dev/null; thr_clear
login $PROD $JD/p1_adm2.jar admin2@test.local "$ADMPW" >/dev/null
chk K2 "second admin works" 200 "$(code -b $JD/p1_adm2.jar $PROD/admin.php)"
sqlq "UPDATE users SET role='student' WHERE email='admin2@test.local'" >/dev/null
chk K3 "demoted admin loses admin pages on the next request" 403 "$(code -b $JD/p1_adm2.jar $PROD/admin.php)"
sqlq "UPDATE users SET role='admin', status='disabled' WHERE email='admin2@test.local'" >/dev/null
chk K4 "disabled admin is logged out on the next request" 302 "$(code -b $JD/p1_adm2.jar $PROD/admin.php)"

thr_clear; login $PROD $JD/p1_stu.jar stud1@test.local "$STUPW" >/dev/null
echo "=== L. Admin user form: validation, self-lockout guard, audit"
SID=$(sqlq "SELECT id FROM users WHERE email='stud1@test.local'"); AID=$(sqlq "SELECT id FROM users WHERE email='admin1@test.local'")
FT=$(csrf_of $PROD $JD/p1_adm.jar "form.php?id=$SID")
post_form(){ curl -s -m 8 -b $JD/p1_adm.jar -d "csrf=$FT&full_name=$1&rfid=$2&email=$3&role=$4&status=$5&points=$6&password=" "$PROD/form.php?id=$7"; }
has L1 "RFID that is too short rejected" "$(post_form Student+One 12 stud1@test.local student active 0 $SID)" "Check the name"
has L2 "simulated range rejected in production" "$(post_form Student+One 9000000099 stud1@test.local student active 0 $SID)" "reserved"
has L3 "admin cannot demote/disable own account" "$(post_form Test+Admin T1ADMIN1 admin1@test.local student active 0 $AID)" "cannot demote"
post_form Student+Uno T1ST0001 stud1@test.local student active 50 $SID >/dev/null
chk L4 "form can no longer change points (Phase 2: ledger only); the field is ignored" 0 "$(sqlq "SELECT points FROM users WHERE id=$SID")"
has L5 "user edit is in the audit log (old -> new)" "$(sqlq "SELECT detail FROM audit_log WHERE action='user_updated' AND target_id='$SID' ORDER BY id DESC LIMIT 1")" '"full_name":["Student One","Student Uno"]'
post_form Student+One T1ST0001 stud1@test.local student active 0 $SID >/dev/null
chk L6 "student cannot reach form.php POST" 403 "$(code -b $JD/p1_stu.jar -d 'x=1' "$PROD/form.php?id=$SID")"

thr_clear; login $PROD $JD/p1_stu.jar stud1@test.local "$STUPW" >/dev/null
echo "=== M. Regression: student dashboard, rewards, alerts, admin approvals (prod container)"
PT=$(csrf_of $PROD $JD/p1_adm.jar points.php)   # Phase 2: balances change only through an audited ledger adjustment
curl -s -o /dev/null -b $JD/p1_adm.jar -c $JD/p1_adm.jar -d "csrf=$PT&act=adjust&password=$ADMPW&confirm=1&user_id=$SID&delta=120&reason=regression+fixture&rk=$(openssl rand -hex 16)" $PROD/points.php
KID=$(sqlq "SELECT id FROM rewards WHERE code='kit'"); curl -s -o /dev/null -b $JD/p1_adm.jar -c $JD/p1_adm.jar -d "csrf=$PT&act=stock&id=$KID&pool=real&delta=10&reason=regression+fixture" $PROD/rewards.php
UT=$(csrf_of $PROD $JD/p1_stu.jar user.php)
has M1 "student dashboard shows EcoPoints" "$(curl -s -b $JD/p1_stu.jar $PROD/user.php)" "120 EcoPoints"
ua(){ curl -s -o /dev/null -b $JD/p1_stu.jar -c $JD/p1_stu.jar -d "csrf=$UT&$1&rk=$(openssl rand -hex 16)" $PROD/user_action.php; }
aa(){ AT=$(csrf_of $PROD $JD/p1_adm.jar admin.php); curl -s -o /dev/null -b $JD/p1_adm.jar -c $JD/p1_adm.jar -d "csrf=$AT&$1" $PROD/admin_action.php; }
ua "act=redeem&reward=kit"; chk M2 "redeem holds points (120 -> 20) and creates a pending request" "20 pending" "$(sqlq "SELECT CONCAT(points,' ',(SELECT status FROM redeems ORDER BY id DESC LIMIT 1)) FROM users WHERE id=$SID")"
ua "act=redeem&reward=tumbler"; chk M3 "cannot redeem beyond balance" 1 "$(sqlq "SELECT COUNT(*) FROM redeems")"
RID=$(sqlq "SELECT id FROM redeems ORDER BY id DESC LIMIT 1"); ua "act=cancel_redeem&id=$RID"; ua "act=cancel_redeem&id=$RID"
chk M4 "cancel refunds once (not twice)" 120 "$(sqlq "SELECT points FROM users WHERE id=$SID")"
ua "act=redeem&reward=kit"; RID=$(sqlq "SELECT id FROM redeems ORDER BY id DESC LIMIT 1"); aa "act=decline&id=$RID"; aa "act=decline&id=$RID"
chk M5 "admin decline refunds once" 120 "$(sqlq "SELECT points FROM users WHERE id=$SID")"
ua "act=redeem&reward=kit"; RID=$(sqlq "SELECT id FROM redeems ORDER BY id DESC LIMIT 1"); aa "act=approve&id=$RID"
chk M6 "admin approve" "approved 20" "$(sqlq "SELECT CONCAT(status,' ',(SELECT points FROM users WHERE id=$SID)) FROM redeems WHERE id=$RID")"
ua "act=send_alert&bin=rec"; chk M7 "student can report a full bin" 1 "$(sqlq "SELECT COUNT(*) FROM alerts WHERE status='open' AND bin='rec'")"
aa "act=empty&bin=rec"; chk M8 "admin marks bin emptied" 0 "$(sqlq "SELECT COUNT(*) FROM alerts WHERE status='open'")"
chk M9 "student POST without CSRF refused" 403 "$(code -b $JD/p1_stu.jar -d 'act=redeem&reward=kit' $PROD/user_action.php)"
chk M10 "public home + login page served" "200 200" "$(code $PROD/index.html) $(code $PROD/login.html)"
hasnt M11 "login page no longer calls the public card list" "$(curl -s $PROD/script.js)" "action: 'cards'"
chk M12 "admin Manage users page" 200 "$(code -b $JD/p1_adm.jar $PROD/index.php)"

echo "=== N. Audit trail"
for a in admin_provisioned account_registered card_added code_issued code_revoked user_updated redeem_approved redeem_rejected redeem_cancelled redeem_requested points_adjusted reward_stock_changed bin_emptied; do
  chk N1 "audit row exists: $a" yes "$([ "$(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='$a'")" -ge 1 ] && echo yes || echo no)"; done
allcodes="${ACODE//-/} ${SCODE//-/} ${RC//-/} ${CA//-/} ${CB//-/}"; leak=0
for c in $allcodes $ACODE $SCODE $RC $CA $CB; do [ "$(sqlq "SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%$c%' OR target_id LIKE '%$c%'")" != 0 ] && leak=1; done
chk N2 "no activation code appears in the audit log" 0 "$leak"

echo "=== O. Errors and secrets"
b=$(curl -s -m 10 -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"action":"login","id":"a@b.c","password":"x"}' $BAD/auth.php)
has O1 "database down: generic 503 message" "$b" "Service temporarily unavailable.|503"
for s in nonexistent-host segbin_does_not_exist "$(dbpass)" "PDOException" "Stack trace" "/var/www"; do hasnt O2 "error page does not reveal: ${s:0:12}..." "$b" "$s"; done
chk O3 "display_errors off in app" 0 "$(docker exec segbin-p1-prod php -r 'require "/var/www/html/config.php"; echo (int)ini_get("display_errors");')"
RFK=$(grep '^ROBOFLOW_API_KEY=' .env 2>/dev/null | cut -d= -f2-)
if [ -n "$RFK" ]; then n=0; for u in login.html index.html camera.php admin.php user.php codes.php; do n=$((n+$(curl -s -b $JD/p1_adm.jar -b $JD/p1_stu.jar $PROD/$u | grep -c -F "$RFK"))); done; chk O4 "Roboflow API key never appears in pages" 0 "$n"; else echo "SKIP O4 (no key in .env)"; fi
chk O5 "no DB password in any page" 0 "$(for u in login.html admin.php codes.php; do curl -s -b $JD/p1_adm.jar $PROD/$u; done | grep -c -F "$(dbpass)")"

echo "=== P. Compose configuration"
: > $JD/empty.env   # the DEFAULT, independent of this PC's .env (a development laptop sets APP_ENV=development there on purpose)
cc=$(env -u APP_ENV docker compose --env-file $JD/empty.env config 2>/dev/null)
has P1 "APP_ENV defaults to production" "$cc" "APP_ENV: production"
hasnt P2 "no BIN_KEY default in compose" "$cc" "BIN_KEY"
gc=$(docker compose --profile inference-cpu config 2>/dev/null)
has P3 "inference port bound to 127.0.0.1 only" "$gc" "host_ip: 127.0.0.1"
has P4 "backup folder mounted outside the project" "$cc" "/backups"
hasnt P5 "dev cards not auto-created by compose init" "$cc" "03_dev_cards"
chk P6 "DB port not published to the host" 0 "$(docker ps --format '{{.Ports}}' --filter name=ncp3106_2026_dinocencio-db | grep -c '0.0.0.0')"

echo "=== Q. Migrations (fresh / existing / repeated / interrupted)"
mig(){ docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$1 -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php ${2:-} 2>&1; }
for d in segbin_p1_m_fresh segbin_p1_m_int segbin_p1_m_exist; do sqlx "" "DROP DATABASE IF EXISTS $d; CREATE DATABASE $d CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"; done
o=$(mig segbin_p1_m_fresh); has Q1 "fresh DB: base tables + 001 applied" "$o" "001 applied"
o=$(mig segbin_p1_m_fresh); has Q2 "repeat run is a no-op" "$o" "001 already applied"
chk Q3 "fresh DB has all new tables" 5 "$(sqlx segbin_p1_m_fresh "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='segbin_p1_m_fresh' AND table_name IN ('activation_codes','audit_log','login_attempts','schema_migrations','users')")"
sed "s/\`segbin_db\`/\`segbin_p1_m_exist\`/g" "$BACKUP_SQL" | docker exec -i $DBC sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"'
before=$(sqlx segbin_p1_m_exist "SELECT CONCAT(id,'|',rfid,'|',email,'|',points) FROM users ORDER BY id")
o=$(mig segbin_p1_m_exist); has Q4 "existing DB (copy of real data): migrated" "$o" "001 applied"
chk Q5 "existing user rows preserved (id, rfid, email, points)" "$before" "$(sqlx segbin_p1_m_exist "SELECT CONCAT(id,'|',rfid,'|',email,'|',points) FROM users ORDER BY id")"
chk Q6 "simulated flag backfilled from reserved range" 1 "$(sqlx segbin_p1_m_exist "SELECT SUM(is_simulated) FROM users WHERE rfid LIKE '90000000%'")"
chk Q7 "rfid columns widened to 32" "32 32" "$(sqlx segbin_p1_m_exist "SELECT GROUP_CONCAT(CHARACTER_MAXIMUM_LENGTH SEPARATOR ' ') FROM information_schema.columns WHERE table_schema='segbin_p1_m_exist' AND column_name='rfid' AND table_name IN ('users','cards')")"
mig segbin_p1_m_int "--stop-after=4" >/dev/null; chk Q8 "interrupted run leaves migration 'started'" started "$(sqlx segbin_p1_m_int "SELECT status FROM schema_migrations WHERE version='001'")"
o=$(mig segbin_p1_m_int); has Q9 "re-run resumes and completes" "$o" "Resuming interrupted migration"
chk Q10 "after resume: applied, all tables present" "applied 4" "$(sqlx segbin_p1_m_int "SELECT CONCAT((SELECT status FROM schema_migrations WHERE version='001'),' ',(SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='segbin_p1_m_int' AND table_name IN ('activation_codes','audit_log','login_attempts','schema_migrations')))")"
o=$(mig segbin_p1_m_int); has Q11 "third run: nothing to do" "$o" "001 already applied"

echo "=== R. LIVE stack (:8080) sanity (read-only)"
chk R1 "live site: login page" 200 "$(code $LIVE/login.html)"
chk R2 "live site: .git blocked" 403 "$(code $LIVE/.git/HEAD)"
chk R3 "live site: SQL dump blocked" 403 "$(code $LIVE/segbin_update.sql)"
chk R4 "live site: card list gone" 1 "$(jpost $LIVE/auth.php $JD/p1_live.jar '{"action":"cards"}' | grep -c 'Unknown request')"
chk R5 "live DB rows untouched by tests (users, deposits, redeems as before the run)" "$LIVE_R5" "$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM redeems))")"
chk R6 "live: migrations 001 and 002 applied" "applied applied" "$(sqlx segbin_db "SELECT GROUP_CONCAT(status ORDER BY version SEPARATOR ' ') FROM schema_migrations WHERE version IN ('001','002')")"

echo "=== S. Integration with teammate work (IanZarceno UI redesign, origin/WebApp 2e88261)"
home=$(curl -s $PROD/index.html)
has S1 "redesigned public home is served (top tabs + 'Try it yourself' game)" "$home" 'data-view="try"'
has S2 "public home still loads the teammate's app.css/app.js" "$home" 'app.css?v=13'
chk S3 "teammate app.js served and contains the sorting game + mascot" 2 "$(curl -s $PROD/app.js | grep -c -E 'Sorting Game|Mascot')"
chk S4 "teammate app.css served" 200 "$(code $PROD/app.css)"
chk S5 "teammate files byte-identical to origin/WebApp (app.css, app.js, index.html)" "" "$(git diff origin/WebApp -- app.css app.js index.html)"
pg=$(curl -s -b $JD/p1_adm.jar $PROD/admin.php)
has S6 "portal shell loads portal.css (previous shell styles)" "$pg" 'portal.css?v=3'
has S7 "portal shell loads portal.js (view switching, 20s refresh)" "$pg" 'portal.js?v=3'
chk S8 "portal.css and portal.js are served" "200 200" "$(code $PROD/portal.css) $(code $PROD/portal.js)"
chk S9 "portal.js still has initial view, hash links and admin auto-refresh" 3 "$(curl -s $PROD/portal.js | grep -o -E "hashchange|dataset.refresh|viewchange" | sort -u | wc -l)"
chk S10 "portal.css defines the shell classes the portal pages need (.side .tile .tbl .pill .toast .stage)" 6 "$(curl -s $PROD/portal.css | grep -o -E '^[[:space:]]*\.(side|tile|tbl|pill|toast|stage)\b' | tr -d ' \t' | sort -u | wc -l)"
chk S11 "login page and its script are served and reference activation code" 1 "$(curl -s $PROD/login.html | grep -c 'Activation code')"
chk S12 "public home's data source (public_stats.php) works and is valid JSON" 1 "$(curl -s $PROD/public_stats.php | grep -c '"ok":true')"
chk S13 "student page also uses portal assets" 1 "$(curl -s -b $JD/p1_stu.jar $PROD/user.php | grep -c 'portal.css')"

echo; echo "RESULT: $P passed, $F failed"; [ $F -eq 0 ]
