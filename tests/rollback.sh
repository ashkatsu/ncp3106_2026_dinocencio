#!/usr/bin/env bash
# Rollback procedure tests against SCRATCH databases (the live database is only read). Real HTTP against containers that run
# the OLD code (exported from Git with "git archive", never checked out over the working tree).
#     bash tests/rollback.sh run        [P2_REF=<commit of the Phase 2 checkpoint>]   (Phase 3 group runs when P2_REF is set)
#                                       [P3_REF=<commit of the Phase 3 code>]         (Phase 4 group, needs P2_REF too)
#     bash tests/rollback.sh teardown
# Group B: Phase 2 -> code of WebApp (Phase 1), documented trigger removal, old code running, roll-forward + reconciliation.
# Group C: Phase 3 -> code of the Phase 2 checkpoint (code only, no SQL), and back.
# Group D: Phase 4 -> code of the Phase 3 commit (code only, no SQL), and back.
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=segbin-web; DBC=ncp3106_2026_dinocencio-db-1
P1_REF="${P1_REF:-0d71ef0}"; P2_REF="${P2_REF:-}"
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"
WD=$(cygpath -m "$(mktemp -d)" 2>/dev/null || mktemp -d)
DB=segbin_rb_p2; DB3=segbin_rb_p3
dbpass() { docker exec $DBC printenv MARIADB_ROOT_PASSWORD; }
sqlx() { docker exec $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1 -e \"$2\""; }
sqlin() { docker exec -i $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1"; }
web() { local name=$1 port=$2 src=$3 db=$4; docker run -d --rm --name "$name" --network $NET -p "$port:80" -v "$src:/var/www/html" -e DB_HOST=db -e DB_NAME=$db -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG >/dev/null; }
cli() { local src=$1 db=$2; shift 2; docker run --rm --network $NET -v "$src:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$db -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG "$@" 2>&1; }
waitweb() { for i in $(seq 1 40); do [ "$(curl -s -o /dev/null -w '%{http_code}' -m 2 "$1/login.html")" = 200 ] && return 0; sleep 0.5; done; echo "container at $1 did not start"; }
teardown() { docker stop rb-old rb-new rb-p2 rb-p3 >/dev/null 2>&1; for d in $DB $DB3; do sqlx "" "DROP DATABASE IF EXISTS $d"; done; true; }
if [ "${1:-}" = teardown ]; then teardown; echo "torn down"; exit 0; fi
[ "${1:-}" = run ] || { echo "usage: bash tests/rollback.sh run|teardown"; exit 1; }
teardown
P=0; F=0
chk() { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has() { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.200s]\n' "$1" "$2" "$4" "$3";; esac; }
jpost(){ curl -s -m 20 -b "$2" -c "$2" -H 'Content-Type: application/json' -d "$3" "$1"; }
csrf_of(){ curl -s -m 20 -b "$2" -c "$2" "$1/$3" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
export_ref() { mkdir -p "$WD/$1"; git archive "$2" | tar -x -C "$WD/$1"; cp .env "$WD/$1/.env" 2>/dev/null; sed -i '/^APP_ENV=/d;/^DB_APP_/d' "$WD/$1/.env" 2>/dev/null; echo "$WD/$1"; }
LIVE0=$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM points_ledger))")
PW='Rollb4ck-Passw0rd'; HASH=$(docker run --rm $IMG php -r "echo password_hash('$PW', PASSWORD_DEFAULT);")
fixture() { sqlin $1 <<SQL
INSERT INTO users (id, full_name, rfid, email, password_hash, role, status, points, is_simulated) VALUES (201,'Rita Rollback','RB0000001','rita@rb.local','$HASH','student','active',0,0);
SET @segbin_ledger = 1;
INSERT INTO points_ledger (user_id, kind, delta, balance_after, ref, reason, actor_label) VALUES (201,'adjustment',300,300,'rbfix:201','rollback test fixture','test');
UPDATE users SET points = 300 WHERE id = 201;
SET @segbin_ledger = NULL;
SQL
}

echo "=== B. Phase 2 -> Phase 1 code (WebApp $P1_REF) -> Phase 2 again"
# group B tests the PHASE 2 code against Phase 1. On a later branch (migration 003 exists) that code is the Phase 2 checkpoint.
if [ -f migrations/003_phase3_disposal_sessions.sql ]; then [ -n "$P2_REF" ] || { echo "set P2_REF=<Phase 2 checkpoint commit>"; exit 1; }; CUR=$(export_ref p2b "$P2_REF"); else CUR="$ROOT"; fi
sqlx "" "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sed "s/\`segbin_db\`/\`$DB\`/g" "$BACKUP_SQL" | sqlin ""
o=$(cli "$CUR" $DB php tools/migrate.php --to=002); has B1 "scratch DB migrated to 002 with the current code" "$o" "002 applied"
fixture $DB
chk B2 "fixture: 300 points through the ledger" "300 300" "$(sqlx $DB "SELECT CONCAT(points,' ',(SELECT SUM(delta) FROM points_ledger WHERE user_id=201)) FROM users WHERE id=201")"
chk B3 "Phase 2 triggers present before the rollback" 6 "$(sqlx $DB "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$DB'")"
OLD=$(export_ref old "$P1_REF"); web rb-old 8091 "$OLD" $DB; waitweb http://localhost:8091
J=$WD/rita_old.jar
r=$(jpost http://localhost:8091/auth.php $J '{"action":"login","id":"rita@rb.local","password":"'$PW'"}'); has B4 "old code: student can log in on the Phase 2 database" "$r" '"ok":true'
T=$(csrf_of http://localhost:8091 $J user.php)
c=$(curl -s -o /dev/null -w '%{http_code}' -m 20 -b $J -c $J -d "csrf=$T&act=redeem&reward=kit" http://localhost:8091/user_action.php)
chk B5 "WITHOUT the documented step the old code's direct balance change is refused by the trigger (HTTP 500, nothing changed)" "500 300 0" "$c $(sqlx $DB "SELECT points FROM users WHERE id=201") $(sqlx $DB "SELECT COUNT(*) FROM redeems WHERE user_id=201")"
sqlx $DB "DROP TRIGGER IF EXISTS users_points_via_ledger; DROP TRIGGER IF EXISTS users_points_start_zero;"
chk B6 "documented rollback SQL: the two balance triggers removed, the 4 append-only triggers kept" "4 0" "$(sqlx $DB "SELECT CONCAT(SUM(TRIGGER_NAME IN ('points_ledger_no_update','points_ledger_no_delete','audit_log_no_update','audit_log_no_delete')),' ',SUM(TRIGGER_NAME LIKE 'users_points%')) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$DB'")"
T=$(csrf_of http://localhost:8091 $J user.php)
r=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -m 20 -b $J -c $J -d "csrf=$T&act=redeem&reward=kit" http://localhost:8091/user_action.php); has B7 "old code works after the rollback step (redeem request)" "$r" "msg="
chk B8 "old code changed the balance directly (300 -> 200), request has no Phase 2 reference" "200 NULL" "$(sqlx $DB "SELECT CONCAT((SELECT points FROM users WHERE id=201),' ',COALESCE((SELECT reference FROM redeems WHERE user_id=201),'NULL'))")"
chk B9 "ledger and audit stay append-only while rolled back" "refused" "$(sqlx $DB "DELETE FROM points_ledger WHERE user_id=201" 2>&1 | grep -q 'append-only' && echo refused)"
docker stop rb-old >/dev/null
true   # roll forward with the documented command
o=$(cli "$CUR" $DB php tools/migrate.php --reapply=002 --to=002); has B10 "roll forward: migrate.php --reapply=002 re-applies it" "$o" "002 applied"
chk B11 "balance triggers restored" 2 "$(sqlx $DB "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$DB' AND TRIGGER_NAME LIKE 'users_points%'")"
chk B12 "request made while rolled back became a legacy request with an RD-L reference (never charged again)" "1 1" "$(sqlx $DB "SELECT CONCAT(legacy,' ',reference LIKE 'RD-L%') FROM redeems WHERE user_id=201")"
o=$(cli "$CUR" $DB php tools/reconcile.php; echo "exit=$?"); has B13 "reconcile detects the balance changed without the ledger (exit 1)" "$o" "exit=1"; has B13b "...and names the account and both values" "$o" "\"id\":201,\"full_name\":\"Rita Rollback\",\"cached\":200,\"ledger\":\"300\""
o=$(cli "$CUR" $DB php tools/reconcile.php --book-rollback-differences --reason=x); has B14 "booking needs a real reason" "$o" "at least 10 characters"
o=$(cli "$CUR" $DB php tools/reconcile.php --book-rollback-differences "--reason=rollback test 1 Dec"; echo "exit=$?"); has B15 "roll-forward booking: -100 booked" "$o" "booked -100 for account 201"; has B15b "consistent afterwards (exit 0)" "$o" "exit=0"
chk B16 "balance NOT changed again by the booking (still 200 = ledger sum)" "200 200" "$(sqlx $DB "SELECT CONCAT(points,' ',(SELECT SUM(delta) FROM points_ledger WHERE user_id=201)) FROM users WHERE id=201")"
o=$(cli "$CUR" $DB php tools/reconcile.php --book-rollback-differences "--reason=rollback test 1 Dec"); has B17 "running the booking again books nothing" "$o" "0 account(s) booked"
chk B18 "booking audited" 1 "$(sqlx $DB "SELECT COUNT(*) FROM audit_log WHERE action='ledger_rollforward_booked'")"
web rb-new 8092 "$CUR" $DB; waitweb http://localhost:8092
J2=$WD/rita_new.jar; jpost http://localhost:8092/auth.php $J2 '{"action":"login","id":"rita@rb.local","password":"'$PW'"}' >/dev/null
r=$(curl -s -m 20 -b $J2 http://localhost:8092/user.php); has B19 "current code serves the rolled-forward account" "$r" "You have 200 EcoPoints"
docker stop rb-new >/dev/null

if [ -n "$P2_REF" ] && [ -f migrations/003_phase3_disposal_sessions.sql ]; then
  echo "=== C. Phase 3 -> code of the Phase 2 checkpoint ($P2_REF) -> Phase 3 again (code only)"
  sqlx "" "CREATE DATABASE $DB3 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  sed "s/\`segbin_db\`/\`$DB3\`/g" "$BACKUP_SQL" | sqlin ""
  o=$(cli "$ROOT" $DB3 php tools/migrate.php); has C1 "scratch DB migrated to 003" "$o" "003 applied"
  fixture $DB3
  P2=$(export_ref p2 "$P2_REF"); web rb-p2 8093 "$P2" $DB3; waitweb http://localhost:8093
  J3=$WD/rita_p2.jar
  r=$(jpost http://localhost:8093/auth.php $J3 '{"action":"login","id":"rita@rb.local","password":"'$PW'"}'); has C2 "Phase 2 code runs on the Phase 3 database (newer schema accepted), login works" "$r" '"ok":true'
  r=$(curl -s -m 20 -b $J3 http://localhost:8093/user.php); has C3 "Phase 2 student portal works" "$r" "You have 300 EcoPoints"
  chk C4 "no SQL needed: the Phase 3 trigger only guards the (unused) disposal evidence table" "disposal_events_no_delete,disposal_events_no_update" "$(sqlx $DB3 "SELECT GROUP_CONCAT(TRIGGER_NAME ORDER BY TRIGGER_NAME) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$DB3' AND EVENT_OBJECT_TABLE='disposal_events'")"
  o=$(cli "$P2" $DB3 php tools/reconcile.php; echo "exit=$?"); has C5 "Phase 2 reconciliation consistent on the Phase 3 database" "$o" "exit=0"
  docker stop rb-p2 >/dev/null
  o=$(cli "$ROOT" $DB3 php tools/migrate.php); has C6 "back to Phase 3: nothing to migrate" "$o" "003 already applied"
  o=$(cli "$ROOT" $DB3 php tools/reconcile.php; echo "exit=$?"); has C7 "Phase 3 reconciliation consistent" "$o" "exit=0"
  if [ -n "${P3_REF:-}" ] && [ -f migrations/004_phase4_ultrasonic_reports.sql ]; then
    echo "=== D. Phase 4 -> code of the Phase 3 commit ($P3_REF) -> Phase 4 again (code only)"
    has D1 "the scratch database is at 004 (Phase 4)" "$(cli "$ROOT" $DB3 php tools/migrate.php --status)" "004  004_phase4"
    P3=$(export_ref p3 "$P3_REF"); web rb-p3 8094 "$P3" $DB3; waitweb http://localhost:8094
    J4=$WD/rita_p3.jar
    r=$(jpost http://localhost:8094/auth.php $J4 '{"action":"login","id":"rita@rb.local","password":"'$PW'"}'); has D2 "Phase 3 code runs on the Phase 4 database, login works" "$r" '"ok":true'
    r=$(curl -s -m 20 -b $J4 http://localhost:8094/user.php); has D3 "Phase 3 student portal works" "$r" "You have 300 EcoPoints"
    o=$(cli "$P3" $DB3 php tools/reconcile.php; echo "exit=$?"); has D4 "Phase 3 reconciliation consistent on the Phase 4 database" "$o" "exit=0"
    docker stop rb-p3 >/dev/null
    o=$(cli "$ROOT" $DB3 php tools/migrate.php); has D5 "back to Phase 4: nothing to migrate" "$o" "004 already applied"
  fi
fi

chk Z1 "live database unchanged" "$LIVE0" "$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM points_ledger))")"
teardown
echo; echo "RESULT: $P passed, $F failed"
