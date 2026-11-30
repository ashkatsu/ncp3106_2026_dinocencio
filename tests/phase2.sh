#!/usr/bin/env bash
# Phase 2 acceptance tests (plus the remaining Phase 1 corrections). Real HTTP requests (curl), CLI tools and SQL against
# THROW-AWAY containers and SCRATCH databases. The live database (segbin_db) is only READ (final check).
#     bash tests/phase2.sh run        build scratch DBs from a backup, migrate, start test containers, run every test
#     bash tests/phase2.sh teardown   remove test containers, scratch databases, the test DB account and the session volume
# Needs: docker, curl (with --parallel), openssl, a PRE-migration backup .sql (BACKUP_SQL, default newest ../segbin_backups/pre-phase1-*.sql)
# Ports: 8084 dev, 8085 prod (they share session storage, like one server restarted in another mode), 8086 idle-timeout,
#        8087 restricted DB account, 8088/8089 maintenance checks. The idle test waits about two minutes.
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=ncp3106_2026_dinocencio-web; DBC=ncp3106_2026_dinocencio-db-1
DB=segbin_p2_fix
DEV=http://localhost:8084; PROD=http://localhost:8085; IDLE=http://localhost:8086; APPU=http://localhost:8087; OLD=http://localhost:8088; MIGW=http://localhost:8089
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"
CONTAINERS="segbin-p2-dev segbin-p2-prod segbin-p2-idle segbin-p2-app segbin-p2-old segbin-p2-mig"
DBS="segbin_p2_fix segbin_p2_int segbin_p2_tmp"
SVOL=segbin_p2_sessions
STU='Stud3nt-Passw0rd'; ADM='Adm1n-Passw0rd'
P2KEY=$(openssl rand -hex 32)   # DEVICE_CRED_KEY of the test containers (Phase 3)

dbpass() { docker exec $DBC printenv MARIADB_ROOT_PASSWORD; }
sqlx() { docker exec $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1 -e \"$2\""; }
sqlin() { docker exec -i $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1"; }   # SQL on stdin (no shell expansion)
sqlq() { sqlx $DB "$1"; }
runweb() { local name=$1 port=$2; shift 2; docker run -d --rm --name "$name" --network $NET -p "$port:80" -v "$ROOT:/var/www/html" -e DB_HOST=db -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production -e DEVICE_CRED_KEY=$P2KEY "$@" $IMG >/dev/null; }
mig() { local d=$1; shift; docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$d -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php "$@" 2>&1; }
clidb() { local d=$1; shift; docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$d -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production "$@" 2>&1; }
waitweb() { for i in $(seq 1 40); do [ "$(curl -s -o /dev/null -w '%{http_code}' -m 2 "$1/login.html")" = 200 ] && return 0; sleep 0.5; done; echo "container at $1 did not start"; }

teardown() {
  docker rm -f $CONTAINERS >/dev/null 2>&1
  for d in $DBS; do sqlx "" "DROP DATABASE IF EXISTS $d"; done
  sqlx "" "DROP USER IF EXISTS 'segbin_t_app'@'%'" >/dev/null 2>&1
  docker volume rm $SVOL >/dev/null 2>&1; true
}
if [ "${1:-}" = "teardown" ]; then teardown; echo "torn down"; exit 0; fi
[ "${1:-}" = "run" ] || { echo "usage: bash tests/phase2.sh run|teardown"; exit 1; }
[ -f "$BACKUP_SQL" ] || { echo "no pre-migration backup found (BACKUP_SQL)"; exit 1; }
teardown

P=0; F=0
livecount(){ sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COUNT(*) FROM deposits),' ',(SELECT COUNT(*) FROM redeems),' ',(SELECT COALESCE(SUM(points),0) FROM users))"; }
LIVE0=$(livecount)
chk()  { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has()  { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.200s]\n' "$1" "$2" "$4" "$3";; esac; }
hasnt(){ case "$3" in *"$4"*) F=$((F+1)); printf 'FAIL %-5s %s [unexpectedly found: %s | in: %.200s]\n' "$1" "$2" "$4" "$3";; *) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; esac; }
JD=$(cygpath -m "$(mktemp -d)" 2>/dev/null || mktemp -d)
code() { curl -s -o /dev/null -m 20 -w '%{http_code}' "$@"; }
page() { curl -s -m 20 -b "$1" -c "$1" "$2"; }
jpost(){ curl -s -m 20 -b "$2" -c "$2" -H 'Content-Type: application/json' -d "$3" "$1"; }
login(){ jpost "$1/auth.php" "$2" "{\"action\":\"login\",\"id\":\"$3\",\"password\":\"$4\"}"; }
csrf_of(){ curl -s -m 20 -b "$2" -c "$2" "$1/$3" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }
post(){ curl -s -o /dev/null -m 30 -b "$2" -c "$2" -w '%{http_code} %{redirect_url}' -d "csrf=$3&$5" "$1/$4"; }   # base jar token page data
rk(){ openssl rand -hex 16; }
codeof(){ grep -oE '[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}' | head -1; }
thr_clear(){ sqlq "DELETE FROM login_attempts" >/dev/null; }
pts(){ sqlq "SELECT points FROM users WHERE id=$1"; }
nled(){ sqlq "SELECT COUNT(*) FROM points_ledger WHERE $1"; }
# parallel POSTs in ONE curl process (connections opened at the same moment). Each spec: "jar|data|url".
# The session cookie is sent as an explicit header: in --parallel mode curl shares ONE cookie engine between transfers,
# so -b/-c jars would mix the sessions up.
sid_of(){ grep PHPSESSID "$1" | awk '{print $7}' | tail -1; }
pcurl(){ local a=(--parallel --parallel-immediate --parallel-max 64) first=1 jar data url
  for s in "$@"; do IFS='|' read -r jar data url <<<"$s"; [ $first = 1 ] || a+=(--next); first=0; a+=(-s -o /dev/null -m 60 -H "Cookie: PHPSESSID=$(sid_of "$jar")" -d "$data" "$url"); done
  curl "${a[@]}"; }
login_many(){ # base email n prefix -> creates n sessions; prints tokens space-separated
  local i t out=""; for i in $(seq 1 $3); do thr_clear; login "$1" "$JD/$4_$i.jar" "$2" "$STU" >/dev/null; t=$(csrf_of "$1" "$JD/$4_$i.jar" user.php); out="$out $t"; done; echo $out; }

# ------------------------------------------------------------------------------------------------------------------
echo "=== M. Migration 002 on a copy of real data + a realistic pre-Phase-2 fixture"
sqlx "" "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sed "s/\`segbin_db\`/\`$DB\`/g" "$BACKUP_SQL" | sqlin ""
o=$(mig $DB --to=001); has M0 "staged upgrade: --to=001 applies 001 and skips 002" "$o" "002 skipped"
docker volume create $SVOL >/dev/null
runweb segbin-p2-old 8088 -e DB_NAME=$DB; waitweb $OLD
r=$(curl -s -m 10 -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"action":"login","id":"x@y.z","password":"x"}' $OLD/auth.php)
has M1 "schema behind the code (002 pending): auth.php answers maintenance 503, not a crash" "$r" "maintenance). Please try again in a few minutes.|503"
chk M1b "maintenance also for portal pages" 503 "$(code $OLD/admin.php)"
chk M1c "static public home still served during maintenance" 200 "$(code $OLD/index.html)"
o=$(docker exec segbin-p2-old php tools/card.php list 2>&1; echo "exit=$?"); has M1d "CLI tools refuse to run on an unmigrated database (exit 2)" "$o" "exit=2"; has M1e "CLI tells the operator to run migrate.php" "$o" "tools/migrate.php"
HASH=$(docker run --rm $IMG php -r "echo password_hash('$STU', PASSWORD_DEFAULT);")
sqlin $DB <<SQL
INSERT INTO users (id, full_name, rfid, email, password_hash, role, status, points, is_simulated, created_at) VALUES
 (101,'Alice Real','P2ALICE01','alice@p2.local','$HASH','student','active',140,0,NOW() - INTERVAL 60 DAY),
 (102,'Bob Real','P2BOB0001','bob@p2.local','$HASH','student','active',0,0,NOW() - INTERVAL 50 DAY),
 (103,'Carol Disabled','P2CAROL01','carol@p2.local','$HASH','student','disabled',75,0,NOW() - INTERVAL 50 DAY),
 (104,'Dave Real','P2DAVE001','dave@p2.local','$HASH','student','active',300,0,NOW() - INTERVAL 40 DAY),
 (105,'Erin Real','P2ERIN001','erin@p2.local','$HASH','student','active',100,0,NOW() - INTERVAL 40 DAY),
 (106,'Simon Simulated','9000000055','sim@p2.local','$HASH','student','active',30,1,NOW() - INTERVAL 30 DAY),
 (107,'Frank NoHistory','P2FRANK01','frank@p2.local','$HASH','student','active',0,0,NOW() - INTERVAL 30 DAY),
 (108,'Gina Closes','P2GINA001','gina@p2.local','$HASH','student','active',20,0,NOW() - INTERVAL 30 DAY);
INSERT INTO redeems (id, user_id, reward_id, reward, cost, status, created_at, decided_at) VALUES
 (501,101,'kit','School supplies kit',100,'pending',NOW() - INTERVAL 20 DAY,NULL),
 (502,101,'tumbler','Reusable tumbler',250,'approved',NOW() - INTERVAL 30 DAY,NOW() - INTERVAL 29 DAY),
 (503,101,'voucher','Canteen or co-op voucher',500,'declined',NOW() - INTERVAL 40 DAY,NOW() - INTERVAL 39 DAY),
 (504,102,'kit','School supplies kit',100,'pending',NOW() - INTERVAL 2 DAY,NULL),
 (505,104,'oldmug','Old mug (retired)',80,'approved',NOW() - INTERVAL 50 DAY,NOW() - INTERVAL 49 DAY);
INSERT INTO deposits (user_id, item, chosen, actual, status, points) VALUES (101,'Plastic bottle','rec','rec','accepted',10),(101,'Banana peel','bio','bio','accepted',5),(101,'Snack wrapper','rec','non','wrong',0),(108,'Old newspaper','rec','rec','accepted',10);
INSERT INTO alerts (user_id, user_name, bin, status, emptied_at) VALUES (108,'Gina Closes','rec','emptied',NOW());
SQL
BEFORE=$(sqlq "SELECT GROUP_CONCAT(CONCAT(id,':',points) ORDER BY id) FROM users")
RBEFORE=$(sqlq "SELECT GROUP_CONCAT(CONCAT(id,':',user_id,':',reward_id,':',reward,':',cost,':',status) ORDER BY id) FROM redeems")
sqlx "" "CREATE DATABASE segbin_p2_int CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
docker exec $DBC sh -c "mariadb-dump -uroot -p\"\$MARIADB_ROOT_PASSWORD\" --single-transaction --routines --triggers $DB | mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" segbin_p2_int"
o=$(mig $DB); has M2 "existing database migrated to 002" "$o" "002 applied"
chk M3 "every existing balance preserved exactly" "$BEFORE" "$(sqlq "SELECT GROUP_CONCAT(CONCAT(id,':',points) ORDER BY id) FROM users")"
chk M4 "one opening-balance row per nonzero balance (6), none for zero balances" "6 0" "$(nled "kind='opening_balance'") $(nled "kind='opening_balance' AND user_id IN (102,107)")"
chk M5 "opening rows equal the balances (delta = balance_after = points)" 0 "$(sqlq "SELECT COUNT(*) FROM points_ledger l JOIN users u ON u.id=l.user_id WHERE l.kind='opening_balance' AND (l.delta<>u.points OR l.balance_after<>u.points)")"
chk M6 "no invented history (only opening rows exist)" "6" "$(nled "1")"
chk M7 "existing redemptions unchanged (user, reward, name, price, status)" "$RBEFORE" "$(sqlq "SELECT GROUP_CONCAT(CONCAT(id,':',user_id,':',reward_id,':',reward,':',cost,':',status) ORDER BY id) FROM redeems")"
chk M8 "old requests: legacy flag + stable reference, no stock held" "5 5 0" "$(sqlq "SELECT CONCAT(SUM(legacy), ' ', SUM(reference = CONCAT('RD-L', LPAD(id,6,'0'))), ' ', SUM(stock_held)) FROM redeems")"
chk M9 "already-deducted points are not deducted again (no reserve rows for old requests)" 0 "$(nled "kind='reserve'")"
chk M10 "old pending: 7-day expiry starts now; old approved: no automatic expiry" "7 NULL" "$(sqlq "SELECT CONCAT(DATEDIFF((SELECT expires_at FROM redeems WHERE id=501), NOW()), ' ', COALESCE((SELECT expires_at FROM redeems WHERE id=502), 'NULL'))")"
chk M11 "existing catalogue seeded with unchanged prices; real stock 0 (not assumed)" "kit:100:0 tumbler:250:0 voucher:500:0" "$(sqlq "SELECT GROUP_CONCAT(CONCAT(code,':',cost,':',stock_available) ORDER BY cost SEPARATOR ' ') FROM rewards WHERE code IN ('kit','tumbler','voucher')")"
chk M12 "unknown old reward id kept as an INACTIVE catalogue row from its snapshot" "Old mug (retired):80:0" "$(sqlq "SELECT CONCAT(name,':',cost,':',active) FROM rewards WHERE code='oldmug'")"
chk M13 "no development rewards created by the migration" 0 "$(sqlq "SELECT COUNT(*) FROM rewards WHERE dev_only=1")"
chk M14 "points values kept (5/3/10), daily limit off, penalties NOT configured" "5 3 10 0 - -" "$(sqlq "SELECT CONCAT_WS(' ', (SELECT v FROM settings WHERE k='points_bio'),(SELECT v FROM settings WHERE k='points_non'),(SELECT v FROM settings WHERE k='points_rec'),(SELECT v FROM settings WHERE k='daily_earn_cap'),IF((SELECT v FROM settings WHERE k='penalty_false_report')='','-','set'),IF((SELECT v FROM settings WHERE k='penalty_disposal_cheating')='','-','set'))")"
o=$(clidb $DB $IMG php tools/reconcile.php; echo "exit=$?"); has M15 "reconciliation after migration: consistent" "$o" "RESULT: consistent"; has M15b "reconcile exit code 0" "$o" "exit=0"
o=$(mig $DB); has M16 "repeated run: nothing to do" "$o" "002 already applied"
SNAP=$(sqlq "SELECT CONCAT((SELECT GROUP_CONCAT(CONCAT(user_id,':',delta,':',ref) ORDER BY id) FROM points_ledger),'#',(SELECT GROUP_CONCAT(CONCAT(id,':',reference,':',COALESCE(expires_at,'-')) ORDER BY id) FROM redeems),'#',(SELECT GROUP_CONCAT(CONCAT(code,':',cost,':',stock_available)) FROM rewards))")
sqlq "UPDATE schema_migrations SET status='started' WHERE version='002'" >/dev/null
r=$(curl -s -m 10 -w '|%{http_code}' $OLD/public_stats.php); has M17 "while a migration is 'started' the site is in maintenance (503)" "$r" "|503"
o=$(mig $DB); has M18 "re-executing every 002 statement on a migrated DB (forced resume)" "$o" "Resuming interrupted migration 002"
chk M19 "forced re-run: no duplicate opening rows, references, catalogue rows or stock changes" "$SNAP" "$(sqlq "SELECT CONCAT((SELECT GROUP_CONCAT(CONCAT(user_id,':',delta,':',ref) ORDER BY id) FROM points_ledger),'#',(SELECT GROUP_CONCAT(CONCAT(id,':',reference,':',COALESCE(expires_at,'-')) ORDER BY id) FROM redeems),'#',(SELECT GROUP_CONCAT(CONCAT(code,':',cost,':',stock_available)) FROM rewards))")"
chk M19b "forced re-run: balances still exact" "$BEFORE" "$(sqlq "SELECT GROUP_CONCAT(CONCAT(id,':',points) ORDER BY id) FROM users")"
chk M20 "site back after the migration finishes" 200 "$(code $OLD/public_stats.php)"
o=$(mig segbin_p2_int --stop-after=9; echo "exit=$?"); has M21 "interrupted 002 run (stopped after 9 statements)" "$o" "exit=3"
chk M21b "interrupted migration recorded as 'started'" started "$(sqlx segbin_p2_int "SELECT status FROM schema_migrations WHERE version='002'")"
runweb segbin-p2-mig 8089 -e DB_NAME=segbin_p2_int; waitweb $MIGW
chk M22 "interrupted migration: maintenance page, no half-migrated writes possible" 503 "$(code -H 'Content-Type: application/json' -d '{"action":"login","id":"alice@p2.local","password":"x"}' $MIGW/auth.php)"
o=$(mig segbin_p2_int); has M23 "re-run resumes and completes" "$o" "002 applied"
chk M24 "resumed DB is identical to the clean run (balances, ledger, references)" \
  "$(sqlq "SELECT CONCAT((SELECT GROUP_CONCAT(CONCAT(id,':',points) ORDER BY id) FROM users),'#',(SELECT GROUP_CONCAT(CONCAT(user_id,':',delta,':',kind) ORDER BY user_id) FROM points_ledger),'#',(SELECT GROUP_CONCAT(CONCAT(id,':',reference,':',legacy) ORDER BY id) FROM redeems))")" \
  "$(sqlx segbin_p2_int "SELECT CONCAT((SELECT GROUP_CONCAT(CONCAT(id,':',points) ORDER BY id) FROM users),'#',(SELECT GROUP_CONCAT(CONCAT(user_id,':',delta,':',kind) ORDER BY user_id) FROM points_ledger),'#',(SELECT GROUP_CONCAT(CONCAT(id,':',reference,':',legacy) ORDER BY id) FROM redeems))")"
docker rm -f segbin-p2-old segbin-p2-mig >/dev/null 2>&1

runweb segbin-p2-dev 8084 -e DB_NAME=$DB -e APP_ENV=development -v $SVOL:/tmp
runweb segbin-p2-prod 8085 -e DB_NAME=$DB -v $SVOL:/tmp
waitweb $DEV; waitweb $PROD
JA=$JD/p2_adm.jar
AC=$(docker exec segbin-p2-prod php tools/provision_admin.php | codeof)
jpost $PROD/auth.php $JD/p2_anon.jar "{\"action\":\"register\",\"name\":\"P2 Admin\",\"email\":\"admin@p2.local\",\"password\":\"$ADM\",\"code\":\"$AC\"}" >/dev/null
AID=$(sqlq "SELECT id FROM users WHERE email='admin@p2.local'")
login $PROD $JA admin@p2.local "$ADM" >/dev/null; TA=$(csrf_of $PROD $JA admin.php)
chk M25 "first administrator provisioned with a one-time code and logged in" 200 "$(code -b $JA -c $JA $PROD/admin.php)"
ap(){ post $PROD $JA "$TA" "$1" "$2"; }          # admin POST (prod)
apd(){ post $DEV $JA "$TA" "$1" "$2"; }          # admin POST (dev; same session store)
KIT=$(sqlq "SELECT id FROM rewards WHERE code='kit'")
stock(){ sqlq "SELECT CONCAT(stock_available,'/',stock_reserved) FROM rewards WHERE code='$1'"; }

echo "=== L. Existing (legacy) redemptions stay valid and follow the new lifecycle"
thr_clear; login $PROD $JD/p2_alice.jar alice@p2.local "$STU" >/dev/null
pg=$(page $JD/p2_alice.jar $PROD/user.php)
has L1 "student sees the legacy reference RD-L000501" "$pg" "RD-L000501"
has L2 "lifetime earned includes pre-ledger deposits (15)" "$pg" "<b>15</b><small>Lifetime points earned"
has L3 "reserved points shown (legacy pending 100 + approved 250 = 350)" "$pg" "<b>350</b><small>Reserved for reward requests"
has L4 "available balance unchanged (140)" "$pg" "You have 140 EcoPoints"
r=$(ap admin_action.php "act=approve&id=501"); has L5 "admin approves the legacy pending request" "$r" "msg="
chk L6 "approved: claim window starts (7 days), no ledger movement" "approved 7 0" "$(sqlq "SELECT CONCAT(status,' ',DATEDIFF(expires_at,NOW()),' ',(SELECT COUNT(*) FROM points_ledger WHERE redeem_id=501)) FROM redeems WHERE id=501")"
r=$(ap admin_action.php "act=claim&id=501"); has L7 "admin marks it claimed" "$r" "msg="
chk L8 "claimed by that admin, timestamp set, balance and stock untouched" "claimed $AID 1 140 0/0" "$(sqlq "SELECT CONCAT(status,' ',claimed_by,' ',claimed_at IS NOT NULL,' ',(SELECT points FROM users WHERE id=101),' ',(SELECT CONCAT(stock_available,'/',stock_reserved) FROM rewards WHERE code='kit')) FROM redeems WHERE id=501")"
pg=$(page $JA "$PROD/admin.php?rs=legacy"); has L8b "admin page flags the legacy approval and offers the legacy filter" "$pg" "Legacy approval: decide manually"; has L8c "legacy approval explained (may already have been handed out)" "$pg" "may already have been given out"
hasnt L8d "legacy approval row offers no plain 'Cancel and refund' button" "$(printf '%s' "$pg" | grep -A12 'RD-L000502' | head -14)" "Cancel and refund"
r=$(ap admin_action.php "act=expire&id=502&reason=not+handed+out"); has L8e "legacy approval refund WITHOUT the 'not handed out' confirmation refused" "$r" "legacy+approval"
r=$(ap admin_action.php "act=cancel&id=502&reason=not+handed+out"); has L8f "...also through 'cancel'" "$r" "legacy+approval"
r=$(ap admin_action.php "act=expire&id=502&legacy_not_handed_out=1&reason=x"); has L8g "...and with the confirmation but without a real reason" "$r" "how+it+was+confirmed"
chk L8h "nothing refunded by the refused attempts" "140 0 approved" "$(pts 101) $(nled "kind='refund' AND redeem_id=502") $(sqlq "SELECT status FROM redeems WHERE id=502")"
r=$(ap admin_action.php "act=expire&id=502&legacy_not_handed_out=1&reason=booth+log+checked+not+handed+out"); has L9 "legacy approval: admin confirms NOT handed out + reason, then refund" "$r" "msg="
chk L9b "audit records the confirmation" 1 "$(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='redeem_expired' AND target_id='RD-L000502' AND detail LIKE '%confirmed NOT handed out%'")"
chk L10 "refunded once: 140 + 250 = 390" "390 1" "$(pts 101) $(nled "kind='refund' AND redeem_id=502")"
r=$(ap admin_action.php "act=expire&id=502&legacy_not_handed_out=1&reason=second+attempt+test"); has L11 "second expire of the same request refused" "$r" "err="
chk L11b "still exactly one refund" "390 1" "$(pts 101) $(nled "kind='refund' AND redeem_id=502")"
r=$(ap admin_action.php "act=approve&id=503"); has L12 "old declined request cannot be re-opened" "$r" "err="
chk L12b "old declined request untouched, no refund (already refunded by old code)" "declined 0" "$(sqlq "SELECT CONCAT(status,' ',(SELECT COUNT(*) FROM points_ledger WHERE redeem_id=503)) FROM redeems WHERE id=503")"
thr_clear; login $PROD $JD/p2_bob.jar bob@p2.local "$STU" >/dev/null; TB=$(csrf_of $PROD $JD/p2_bob.jar user.php)
r=$(post $PROD $JD/p2_bob.jar "$TB" user_action.php "act=cancel_redeem&id=504"); has L13 "student cancels their own legacy pending request" "$r" "msg="
r=$(post $PROD $JD/p2_bob.jar "$TB" user_action.php "act=cancel_redeem&id=504"); has L14 "cancelling twice is refused" "$r" "err="
chk L15 "points returned exactly once (0 -> 100); row kept as 'cancelled'" "100 1 cancelled" "$(pts 102) $(nled "kind='refund' AND redeem_id=504") $(sqlq "SELECT status FROM redeems WHERE id=504")"
r=$(ap admin_action.php "act=claim&id=505"); has L16 "legacy approval of a retired reward can still be claimed" "$r" "msg="

echo "=== R. Reward stock, reservations and concurrency"
r=$(post $PROD $JD/p2_alice.jar "$(csrf_of $PROD $JD/p2_alice.jar user.php)" user_action.php "act=redeem&reward=kit&rk=$(rk)"); has R1 "production stock 0: redeem refused (no physical stock assumed)" "$r" "out+of+stock"
chk R1b "nothing reserved" "390 0" "$(pts 101) $(nled "kind='reserve'")"
r=$(ap rewards.php "act=stock&id=$KIT&pool=real&delta=10&reason=counted+at+booth"); has R2 "admin enters counted stock" "$r" "msg="
chk R2b "stock 10/0, counted by that admin (audited)" "10/0 $AID 1" "$(stock kit) $(sqlq "SELECT stock_confirmed_by FROM rewards WHERE code='kit'") $(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='reward_stock_changed' AND target_id='kit'")"
read -r -a TD <<<"$(login_many $PROD dave@p2.local 8 p2_dave)"
specs=(); for i in $(seq 1 8); do specs+=("$JD/p2_dave_$i.jar|csrf=${TD[$((i-1))]}&act=redeem&reward=kit&rk=$(rk)|$PROD/user_action.php"); done
pcurl "${specs[@]}"
chk R3 "8 simultaneous requests, 300 points, cost 100: exactly 3 reserved" 3 "$(sqlq "SELECT COUNT(*) FROM redeems WHERE user_id=104 AND legacy=0")"
chk R4 "balance never negative (300 -> 0), 3 reserve rows" "0 3" "$(pts 104) $(nled "kind='reserve' AND user_id=104")"
chk R5 "stock moved exactly 3 units to reserved" "7/3" "$(stock kit)"
r=$(ap rewards.php "act=stock&id=$KIT&pool=real&delta=-6&reason=moved+to+other+booth"); chk R6 "fixture: exactly one kit left" "1/3" "$(stock kit)"
r=$(ap rewards.php "act=stock&id=$KIT&pool=real&delta=-5&reason=x"); has R6b "cannot remove more than the available units (reserved are protected)" "$r" "err="
read -r -a TAL <<<"$(login_many $PROD alice@p2.local 4 p2_al)"; read -r -a TER <<<"$(login_many $PROD erin@p2.local 4 p2_er)"
specs=(); for i in 1 2 3 4; do specs+=("$JD/p2_al_$i.jar|csrf=${TAL[$((i-1))]}&act=redeem&reward=kit&rk=$(rk)|$PROD/user_action.php" "$JD/p2_er_$i.jar|csrf=${TER[$((i-1))]}&act=redeem&reward=kit&rk=$(rk)|$PROD/user_action.php"); done
pcurl "${specs[@]}"
chk R7 "last item, 8 simultaneous requests from 2 students: exactly one wins" 1 "$(sqlq "SELECT COUNT(*) FROM redeems WHERE user_id IN (101,105) AND legacy=0")"
chk R8 "stock 0 available / 4 reserved, never negative" "0/4" "$(stock kit)"
WIN=$(sqlq "SELECT user_id FROM redeems WHERE user_id IN (101,105) AND legacy=0"); chk R9 "loser's balance untouched" "ok" "$([ "$WIN" = 101 ] && [ "$(pts 105)" = 100 ] && [ "$(pts 101)" = 290 ] && echo ok; [ "$WIN" = 105 ] && [ "$(pts 105)" = 0 ] && [ "$(pts 101)" = 390 ] && echo ok)"
ap rewards.php "act=stock&id=$KIT&pool=real&delta=3&reason=delivery" >/dev/null
read -r -a TBB <<<"$(login_many $PROD bob@p2.local 3 p2_bb)"; K=$(rk)
specs=(); for i in 1 2 3; do specs+=("$JD/p2_bb_$i.jar|csrf=${TBB[$((i-1))]}&act=redeem&reward=kit&rk=$K|$PROD/user_action.php" "$JD/p2_bb_$i.jar|csrf=${TBB[$((i-1))]}&act=redeem&reward=kit&rk=$K|$PROD/user_action.php"); done
pcurl "${specs[@]}"
chk R10 "same request submitted 6 times at once: one request, one reservation" "1 1 0" "$(sqlq "SELECT COUNT(*) FROM redeems WHERE user_id=102 AND legacy=0") $(nled "kind='reserve' AND user_id=102") $(pts 102)"
r=$(post $PROD $JD/p2_bb_1.jar "${TBB[0]}" user_action.php "act=redeem&reward=kit&rk=$K"); has R10b "replaying the same submission later is refused" "$r" "already+submitted"
BR=$(sqlq "SELECT id FROM redeems WHERE user_id=102 AND legacy=0"); S0=$(stock kit)
specs=(); for i in 1 2 3; do specs+=("$JD/p2_bb_$i.jar|csrf=${TBB[$((i-1))]}&act=cancel_redeem&id=$BR|$PROD/user_action.php" "$JD/p2_bb_$i.jar|csrf=${TBB[$((i-1))]}&act=cancel_redeem&id=$BR|$PROD/user_action.php"); done
pcurl "${specs[@]}"
chk R11 "6 simultaneous cancellations: refunded exactly once (0 -> 100)" "100 1 cancelled" "$(pts 102) $(nled "kind='refund' AND redeem_id=$BR") $(sqlq "SELECT status FROM redeems WHERE id=$BR")"
chk R12 "reserved unit returned to the shelf exactly once" "$(( ${S0%/*} + 1 ))/$(( ${S0#*/} - 1 ))" "$(stock kit)"

echo "=== T. Server-side state transitions"
read -r D1 D2 D3 <<<"$(sqlq "SELECT GROUP_CONCAT(id ORDER BY id SEPARATOR ' ') FROM redeems WHERE user_id=104 AND legacy=0")"
r=$(ap admin_action.php "act=claim&id=$D1"); has T1 "pending -> claimed refused (must be approved first)" "$r" "err="
r=$(ap admin_action.php "act=reject&id=$D1&reason=test"); has T2 "pending -> rejected" "$r" "msg="
r=$(ap admin_action.php "act=claim&id=$D1"); has T3 "rejected -> claimed refused" "$r" "err="
r=$(ap admin_action.php "act=approve&id=$D1"); has T4 "rejected -> approved refused" "$r" "err="
chk T5 "rejected request refunded once (0 -> 100) and stays rejected" "rejected 100 1" "$(sqlq "SELECT status FROM redeems WHERE id=$D1") $(pts 104) $(nled "kind='refund' AND redeem_id=$D1")"
ap admin_action.php "act=approve&id=$D2" >/dev/null
TDV=$(csrf_of $PROD $JD/p2_dave_1.jar user.php)
r=$(post $PROD $JD/p2_dave_1.jar "$TDV" user_action.php "act=cancel_redeem&id=$D2"); has T6 "student cannot cancel an APPROVED request" "$r" "err="
r=$(ap admin_action.php "act=reject&id=$D2"); has T7 "approved -> rejected refused" "$r" "err="
chk T8 "student cannot call admin transitions (403)" 403 "$(curl -s -o /dev/null -w '%{http_code}' -b $JD/p2_dave_1.jar -d "csrf=$TDV&act=approve&id=$D3" $PROD/admin_action.php)"
r=$(ap admin_action.php "act=expire&id=$D3"); has T9 "expire refused while not due" "$r" "err="
r=$(ap admin_action.php "act=claim&id=$D2"); has T10 "approved -> claimed" "$r" "msg="
for a in approve reject cancel expire claim; do r=$(ap admin_action.php "act=$a&id=$D2"); has T11 "claimed is final: '$a' refused" "$r" "err="; done
chk T12 "claimed request never refunded" 0 "$(nled "kind='refund' AND redeem_id=$D2")"
r=$(post $PROD $JD/p2_alice.jar "$(csrf_of $PROD $JD/p2_alice.jar user.php)" user_action.php "act=cancel_redeem&id=$D3"); has T13 "a student cannot cancel someone else's request" "$r" "err="
chk T14 "states after the invalid attempts" "rejected claimed pending" "$(sqlq "SELECT GROUP_CONCAT(status ORDER BY id SEPARATOR ' ') FROM redeems WHERE id IN ($D1,$D2,$D3)")"

echo "=== X. Expiry (configurable, idempotent) and expiry-vs-claim races"
sqlq "UPDATE redeems SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id=$D3" >/dev/null; S0=$(stock kit); B0=$(pts 104)
o=$(docker exec segbin-p2-prod php tools/expire_redemptions.php); has X1 "scheduled job expires an overdue pending request" "$o" "expired 1 request"
chk X2 "expired, refunded once, stock returned" "expired $((B0+100)) 1 $(( ${S0%/*} + 1 ))/$(( ${S0#*/} - 1 ))" "$(sqlq "SELECT status FROM redeems WHERE id=$D3") $(pts 104) $(nled "kind='refund' AND redeem_id=$D3") $(stock kit)"
o=$(docker exec segbin-p2-prod php tools/expire_redemptions.php); has X3 "running the job again changes nothing" "$o" "expired 0 request"
chk X3b "still one refund" 1 "$(nled "kind='refund' AND redeem_id=$D3")"
sqlq "UPDATE redeems SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id=$D2" >/dev/null
docker exec segbin-p2-prod php tools/expire_redemptions.php >/dev/null
chk X4 "a CLAIMED reward past its date is never expired or refunded" "claimed 0" "$(sqlq "SELECT status FROM redeems WHERE id=$D2") $(nled "kind='refund' AND redeem_id=$D2")"
r=$(ap points.php "act=settings&points_bio=5&points_non=3&points_rec=10&daily_earn_cap=0&penalty_false_report=&penalty_disposal_cheating=&redeem_pending_days=3&redeem_claim_days=5"); has X5 "admin changes expiry durations (3 / 5 days)" "$r" "msg="
ap admin_action.php "act=approve&id=$(sqlq "SELECT id FROM redeems WHERE user_id IN (101,105) AND legacy=0")" >/dev/null
chk X6 "approval uses the configured claim window (5 days)" 5 "$(sqlq "SELECT DATEDIFF(expires_at, NOW()) FROM redeems WHERE user_id IN (101,105) AND legacy=0")"
TDV=$(csrf_of $PROD $JD/p2_dave_1.jar user.php); post $PROD $JD/p2_dave_1.jar "$TDV" user_action.php "act=redeem&reward=kit&rk=$(rk)" >/dev/null
chk X7 "new request uses the configured pending window (3 days)" 3 "$(sqlq "SELECT DATEDIFF(expires_at, NOW()) FROM redeems WHERE user_id=104 ORDER BY id DESC LIMIT 1")"
ap points.php "act=settings&redeem_pending_days=7&redeem_claim_days=7" >/dev/null
DX=$(sqlq "SELECT id FROM redeems WHERE user_id=104 ORDER BY id DESC LIMIT 1"); ap admin_action.php "act=approve&id=$DX" >/dev/null
sqlq "UPDATE redeems SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id=$DX" >/dev/null; B0=$(pts 104)
code -b $JD/p2_dave_1.jar -c $JD/p2_dave_1.jar $PROD/user.php >/dev/null
chk X8 "overdue APPROVED reward expires on a page load too (no scheduler needed), refunded once" "expired $((B0+100)) 1" "$(sqlq "SELECT status FROM redeems WHERE id=$DX") $(pts 104) $(nled "kind='refund' AND redeem_id=$DX")"
ap rewards.php "act=stock&id=$KIT&pool=real&delta=6&reason=delivery" >/dev/null
ap points.php "act=adjust&password=$ADM&confirm=1&user_id=104&delta=300&reason=race+test+fixture&rk=$(rk)" >/dev/null
RJ=(); for i in 1 2 3; do thr_clear; login $PROD $JD/p2_ra_$i.jar admin@p2.local "$ADM" >/dev/null; RJ+=("$(csrf_of $PROD $JD/p2_ra_$i.jar admin.php)"); done
for round in 1 2 3; do
  TDV=$(csrf_of $PROD $JD/p2_dave_1.jar user.php); post $PROD $JD/p2_dave_1.jar "$TDV" user_action.php "act=redeem&reward=kit&rk=$(rk)" >/dev/null
  RX=$(sqlq "SELECT id FROM redeems WHERE user_id=104 ORDER BY id DESC LIMIT 1"); ap admin_action.php "act=approve&id=$RX" >/dev/null
  sqlq "UPDATE redeems SET expires_at = NOW() + INTERVAL 1 SECOND WHERE id=$RX" >/dev/null; sleep 0.8
  specs=(); for i in 1 2 3; do specs+=("$JD/p2_ra_1.jar|csrf=${RJ[0]}&act=claim&id=$RX|$PROD/admin_action.php" "$JD/p2_ra_2.jar|csrf=${RJ[1]}&act=expire&id=$RX|$PROD/admin_action.php" "$JD/p2_ra_3.jar|csrf=${RJ[2]}&act=expire_due|$PROD/admin_action.php"); done
  pcurl "${specs[@]}"; sleep 0.5; docker exec segbin-p2-prod php tools/expire_redemptions.php >/dev/null
  st=$(sqlq "SELECT status FROM redeems WHERE id=$RX"); nr=$(nled "kind='refund' AND redeem_id=$RX"); ref=$(sqlq "SELECT reference FROM redeems WHERE id=$RX")
  na=$(sqlq "SELECT COUNT(*) FROM audit_log WHERE target_id='$ref' AND action IN ('redeem_claimed','redeem_expired')")
  chk X9 "race round $round (claim x3, expire x3, expiry job x3 at the deadline): one outcome only" "ok" "$({ [ "$st" = claimed ] && [ "$nr" = 0 ]; } || { [ "$st" = expired ] && [ "$nr" = 1 ]; } && [ "$na" = 1 ] && echo ok || echo "$st refunds=$nr audit=$na")"
done

echo "=== H. Historical prices and catalogue edits"
OLDK=$(sqlq "SELECT GROUP_CONCAT(DISTINCT CONCAT(reward,':',cost)) FROM redeems WHERE reward_id='kit'")
r=$(ap rewards.php "act=update&id=$KIT&name=School+supplies+kit+2027&description=x&cost=120&sort=10"); has H1 "admin edits name and price" "$r" "msg="
chk H2 "existing requests keep their name and price snapshot" "$OLDK" "$(sqlq "SELECT GROUP_CONCAT(DISTINCT CONCAT(reward,':',cost)) FROM redeems WHERE reward_id='kit'")"
TDV=$(csrf_of $PROD $JD/p2_dave_1.jar user.php); post $PROD $JD/p2_dave_1.jar "$TDV" user_action.php "act=redeem&reward=kit&rk=$(rk)" >/dev/null
chk H3 "a new request uses the new price and name" "School supplies kit 2027:120" "$(sqlq "SELECT CONCAT(reward,':',cost) FROM redeems WHERE user_id=104 ORDER BY id DESC LIMIT 1")"
has H4 "price change audited (old -> new)" "$(sqlq "SELECT detail FROM audit_log WHERE action='reward_updated' AND target_id='kit' ORDER BY id DESC LIMIT 1")" '"cost":[100,120]'
ap rewards.php "act=update&id=$KIT&name=School+supplies+kit&description=Notebooks%2C+pens%2C+and+folders+from+the+school+booth.&cost=100&sort=10" >/dev/null
r=$(ap rewards.php "act=delete&id=$KIT"); has H5 "reward with history cannot be deleted" "$r" "err="
chk H5b "still there" 1 "$(sqlq "SELECT COUNT(*) FROM rewards WHERE code='kit'")"
ap rewards.php "act=deactivate&id=$(sqlq "SELECT id FROM rewards WHERE code='voucher'")" >/dev/null
hasnt H6 "deactivated reward hidden from students" "$(page $JD/p2_dave_1.jar $PROD/user.php)" "Canteen or co-op voucher</h3>"
r=$(post $PROD $JD/p2_dave_1.jar "$TDV" user_action.php "act=redeem&reward=voucher&rk=$(rk)"); has H7 "deactivated reward cannot be redeemed by a direct POST" "$r" "not+available"
ap rewards.php "act=activate&id=$(sqlq "SELECT id FROM rewards WHERE code='voucher'")" >/dev/null
r=$(ap rewards.php "act=create&name=Eco+bag&description=Test&cost=40&sort=60"); has H8 "admin adds a reward (starts without stock)" "$r" "msg="
EB=$(sqlq "SELECT id FROM rewards WHERE name='Eco bag'"); chk H8b "new reward stock 0/0, active" "0/0 1" "$(sqlq "SELECT CONCAT(stock_available,'/',stock_reserved,' ',active) FROM rewards WHERE id=$EB")"
r=$(ap rewards.php "act=delete&id=$EB"); has H9 "unused reward can be deleted" "$r" "msg="
r=$(ap rewards.php "act=create&name=Dev+thing&cost=5&dev_only=1"); has H10 "development-only reward cannot be created in production" "$r" "err="

echo "=== P. Penalties, adjustments and reversals"
B=$(pts 101); TP=$TA
r=$(ap points.php "act=penalty&user_id=101&type=false_report&incident=RPT-1&reason=confirmed+fake+report&confirmed=1"); has P1 "production: penalty refused while its amount is not configured" "$r" "not+configured"
r=$(apd points.php "act=penalty&user_id=106&type=false_report&incident=SIM-1&reason=dev+test+penalty&confirmed=1"); has P2 "development: suggested amount (10) used for a simulated account" "$r" "requested+10"
r=$(ap points.php "act=settings&penalty_false_report=10&penalty_disposal_cheating=20"); has P3 "admin configures production penalty amounts" "$r" "msg="
r=$(ap points.php "act=adjust&password=$ADM&confirm=1&user_id=101&delta=$((4 - B))&reason=test+fixture+balance&rk=$(rk)"); has P4 "audited adjustment (fixture: balance 4)" "$r" "msg="
r=$(ap points.php "act=penalty&user_id=101&type=false_report&incident=RPT-1&reason=confirmed+fake+report"); has P5 "penalty without the 'verified deliberate' confirmation refused" "$r" "err="
r=$(ap points.php "act=penalty&user_id=101&type=false_report&incident=RPT-1&reason=confirmed+fake+report&confirmed=1"); has P6 "penalty applied" "$r" "msg="
chk P7 "capped at the available balance: requested 10, deducted 4, balance 0 (no debt)" "10 -4 0" "$(sqlq "SELECT CONCAT(requested,' ',delta,' ',balance_after) FROM points_ledger WHERE kind='penalty' AND user_id=101")"
r=$(ap points.php "act=penalty&user_id=101&type=false_report&incident=rpt-1&reason=again&confirmed=1"); has P8 "duplicate penalty for the same incident refused" "$r" "already+recorded"
chk P8b "one penalty row, balance still 0" "1 0" "$(nled "kind='penalty' AND user_id=101") $(pts 101)"
r=$(ap points.php "act=penalty&user_id=101&type=disposal_cheating&incident=DEP-9&reason=confirmed+cheating&confirmed=1"); has P9 "penalty on a zero balance recorded with actual 0 (never negative)" "$r" "deducted+0"
PEN=$(sqlq "SELECT id FROM points_ledger WHERE kind='penalty' AND user_id=101 AND delta=-4")
r=$(ap points.php "act=reverse&entry=$PEN&reason=appeal+accepted"); has P10 "penalty reversed" "$r" "msg="
r=$(ap points.php "act=reverse&entry=$PEN&reason=appeal+accepted"); has P11 "second reversal of the same entry refused" "$r" "already+reversed"
chk P12 "balance 4 again, exactly one reversal" "4 1" "$(pts 101) $(nled "kind='reversal' AND reverses_id=$PEN")"
ap points.php "act=adjust&password=$ADM&confirm=1&user_id=101&delta=50&reason=bonus+to+be+reversed&rk=$(rk)" >/dev/null; ADJ=$(sqlq "SELECT id FROM points_ledger WHERE kind='adjustment' AND user_id=101 ORDER BY id DESC LIMIT 1")
ap points.php "act=adjust&password=$ADM&confirm=1&user_id=101&delta=-54&reason=spend+everything+fixture&rk=$(rk)" >/dev/null
r=$(ap points.php "act=reverse&entry=$ADJ&reason=undo+bonus"); has P13 "reversal that would make the balance negative is refused" "$r" "negative"
chk P13b "balance still 0, entry not reversed" "0 0" "$(pts 101) $(nled "reverses_id=$ADJ")"
ap points.php "act=adjust&password=$ADM&confirm=1&user_id=101&delta=4&reason=restore+fixture&rk=$(rk)" >/dev/null
r=$(ap points.php "act=adjust&password=$ADM&confirm=1&user_id=101&delta=-999&reason=too+much&rk=$(rk)"); has P14 "adjustment below zero refused" "$r" "negative"
K=$(rk); ap points.php "act=adjust&password=$ADM&confirm=1&user_id=105&delta=7&reason=duplicate+test&rk=$K" >/dev/null; r=$(ap points.php "act=adjust&password=$ADM&confirm=1&user_id=105&delta=7&reason=duplicate+test&rk=$K")
has P15 "same adjustment submitted twice: recorded once" "$r" "already+recorded"; chk P15b "one row" 1 "$(nled "kind='adjustment' AND user_id=105 AND reason='duplicate test'")"
r=$(ap points.php "act=adjust&password=$ADM&confirm=1&user_id=$AID&delta=50&reason=self+service&rk=$(rk)"); has P16 "admin cannot adjust their own balance" "$r" "own+balance"
r=$(ap points.php "act=adjust&password=$ADM&confirm=1&user_id=101&delta=5&reason=x&rk=$(rk)"); has P17 "adjustment needs a real reason" "$r" "err=Give+a+reason"
chk P18 "penalty audited with requested and actual amounts" 1 "$(sqlq "SELECT COUNT(*) FROM audit_log WHERE action='penalty_applied' AND target_id='101' AND JSON_VALUE(detail, '$.requested') = 10 AND JSON_VALUE(detail, '$.actual') = 4")"
thr_clear; login $PROD $JD/p2_alice.jar alice@p2.local "$STU" >/dev/null; pg=$(page $JD/p2_alice.jar $PROD/user.php)
has P19 "student sees penalty history with the documented reason" "$pg" "Confirmed deliberate false report (incident RPT-1): confirmed fake report"
has P20 "student sees requested vs deducted amounts" "$pg" "requested 10, deducted 4"
has P21 "student sees the transaction history (refund, reservation, reversal)" "$pg" "Reversal of #$PEN"

echo "=== A. Authorization (points, inventory, settings)"
TS=$(csrf_of $PROD $JD/p2_alice.jar user.php); B0=$(sqlq "SELECT SUM(points) FROM users"); S0=$(stock kit)
for spec in "points.php|act=adjust&password=$ADM&confirm=1&user_id=101&delta=500&reason=hacking+attempt&rk=$(rk)" "points.php|act=settings&points_rec=999" "points.php|act=penalty&user_id=104&type=false_report&incident=X1&reason=hacking&confirmed=1" \
            "rewards.php|act=stock&id=$KIT&pool=real&delta=100&reason=hack" "rewards.php|act=update&id=$KIT&name=Free&cost=1" "admin_action.php|act=approve&id=$DX" "points.php|act=reverse&entry=$PEN&reason=hacking"; do
  chk A1 "student POST refused: ${spec%%&*}" 403 "$(curl -s -o /dev/null -w '%{http_code}' -b $JD/p2_alice.jar -d "csrf=$TS&${spec#*|}" "$PROD/${spec%%|*}")"
done
for p in points.php rewards.php audit.php; do chk A2 "student cannot open /$p" 403 "$(code -b $JD/p2_alice.jar -c $JD/p2_alice.jar $PROD/$p)"; chk A3 "anonymous redirected from /$p" 302 "$(code $PROD/$p)"; done
chk A4 "admin POST without CSRF token refused" 403 "$(curl -s -o /dev/null -w '%{http_code}' -b $JA -d "act=adjust&password=$ADM&confirm=1&user_id=101&delta=5&reason=no+token+here&rk=$(rk)" $PROD/points.php)"
chk A5 "balances, stock and settings unchanged by refused requests" "$B0 $S0 10" "$(sqlq "SELECT SUM(points) FROM users") $(stock kit) $(sqlq "SELECT v FROM settings WHERE k='points_rec'")"
chk A6 "every balance change since migration came from the ledger (cached = ledger sum for all users)" 0 "$(sqlq "SELECT COUNT(*) FROM users u LEFT JOIN (SELECT user_id, SUM(delta) s FROM points_ledger GROUP BY user_id) l ON l.user_id=u.id WHERE u.points <> COALESCE(l.s,0)")"

echo "=== S. Simulated accounts and activity are isolated from production"
o=$(docker exec segbin-p2-prod php tools/seed_dev_rewards.php); has S1 "development rewards refused in production" "$o" "Refused"
o=$(docker exec segbin-p2-dev php tools/seed_dev_rewards.php); has S2 "development rewards seeded in development" "$o" "Development rewards added: 4"
chk S3 "Ballpen 50/10, Pencil 50/10, Notebook 100/5, Snack 200/5 (simulated stock), no real stock" "Ballpen:50:10:0 Notebook:100:5:0 Pencil:50:10:0 Snack:200:5:0" "$(sqlq "SELECT GROUP_CONCAT(CONCAT(name,':',cost,':',sim_stock_available,':',stock_available) ORDER BY name SEPARATOR ' ') FROM rewards WHERE dev_only=1")"
docker exec segbin-p2-dev php tools/seed_dev_rewards.php >/dev/null; chk S3b "seeding again adds nothing" 4 "$(sqlq "SELECT COUNT(*) FROM rewards WHERE dev_only=1")"
thr_clear; r=$(login $PROD $JD/p2_simp.jar sim@p2.local "$STU"); has S4 "simulated account cannot log in to production" "$r" "simulated test account"
thr_clear; r=$(login $DEV $JD/p2_sim.jar sim@p2.local "$STU"); has S5 "simulated account logs in to development" "$r" '"ok":true'
chk S6 "its session works in development" 200 "$(code -b $JD/p2_sim.jar -c $JD/p2_sim.jar $DEV/user.php)"
chk S6b "the SAME existing session is refused by production (shared session store) and ended" 302 "$(code -b $JD/p2_sim.jar $PROD/user.php)"
chk S6c "...ended for good (not usable in development afterwards either)" 302 "$(code -b $JD/p2_sim.jar $DEV/user.php)"
thr_clear; login $DEV $JD/p2_sim.jar sim@p2.local "$STU" >/dev/null
REAL0=$(sqlq "SELECT CONCAT(SUM(points),'/',(SELECT COUNT(*) FROM points_ledger WHERE is_simulated=0)) FROM users WHERE is_simulated=0"); PS0=$(curl -s $PROD/public_stats.php)
thr_clear; login $DEV $JD/p2_dadm.jar admin@p2.local "$ADM" >/dev/null; DT=$(curl -s -b $JD/p2_dadm.jar -c $JD/p2_dadm.jar $DEV/bin.php | grep -o 'csrf: "[a-f0-9]*"' | sed 's/csrf: "//;s/"//')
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
docker exec segbin-p2-dev php tools/device.php seed-sim >/dev/null 2>&1   # simulated station SIM-01 (Phase 3)
simdep(){ simflow $JD/p2_dadm.jar "$DT" $DEV 9000000055 "Plastic bottle"; }   # Phase 3: a complete simulated disposal session
S_0=$(pts 106); simdep >/dev/null; simdep >/dev/null
chk S7 "simulated deposits earn through the ledger (+10 each, flagged simulated, linked to the deposit)" "$((S_0+20)) 2 2" "$(pts 106) $(nled "kind='earn' AND user_id=106 AND is_simulated=1") $(sqlq "SELECT COUNT(*) FROM deposits d JOIN points_ledger l ON l.id=d.ledger_id WHERE d.user_id=106")"
TDA=$(csrf_of $DEV $JD/p2_dadm.jar points.php)
post $DEV $JD/p2_dadm.jar "$TDA" points.php "act=settings&daily_earn_cap=25" >/dev/null
r1=$(simdep); r2=$(simdep)
has S8 "daily earning limit (25): third deposit today earns only the remaining 5" "$r1" '"points":5'
has S8b "daily earning limit reached: next deposit earns 0" "$r2" '"points":0'
post $DEV $JD/p2_dadm.jar "$TDA" points.php "act=settings&daily_earn_cap=0" >/dev/null
chk S9 "daily limit disabled again (default)" 0 "$(sqlq "SELECT v FROM settings WHERE k='daily_earn_cap'")"
r=$(post $DEV $JD/p2_dadm.jar "$TDA" points.php "act=adjust&password=$ADM&confirm=1&user_id=106&delta=200&reason=dev+fixture+for+simulated+redemptions&rk=$(rk)"); has S9b "development admin may adjust a simulated balance" "$r" "msg="
pg=$(page $JD/p2_sim.jar $DEV/user.php); TSI=$(csrf_of $DEV $JD/p2_sim.jar user.php)
has S10 "simulated student sees development rewards in development" "$pg" "Ballpen</h3>"
has S10b "...and the real rewards with SIMULATED stock (5)" "$pg" "5 in stock"
KR=$(stock kit); r=$(post $DEV $JD/p2_sim.jar "$TSI" user_action.php "act=redeem&reward=dev_ballpen&rk=$(rk)"); has S11 "simulated student redeems a development reward" "$r" "msg="
chk S12 "simulated stock used (10 -> 9 / 1 reserved); real stock untouched" "9/1 $KR" "$(sqlq "SELECT CONCAT(sim_stock_available,'/',sim_stock_reserved) FROM rewards WHERE code='dev_ballpen'") $(stock kit)"
r=$(post $DEV $JD/p2_sim.jar "$TSI" user_action.php "act=redeem&reward=kit&rk=$(rk)"); chk S12b "simulated redemption of a real reward uses simulated stock only" "4/1 $KR" "$(sqlq "SELECT CONCAT(sim_stock_available,'/',sim_stock_reserved) FROM rewards WHERE code='kit'") $(stock kit)"
SIMREF=$(sqlq "SELECT reference FROM redeems WHERE user_id=106 ORDER BY id DESC LIMIT 1"); SIMID=$(sqlq "SELECT id FROM redeems WHERE user_id=106 ORDER BY id DESC LIMIT 1")
chk S13 "simulated requests and ledger rows are flagged" "1 0" "$(sqlq "SELECT is_simulated FROM redeems WHERE id=$SIMID") $(sqlq "SELECT COUNT(*) FROM points_ledger WHERE user_id=106 AND is_simulated=0")"
thr_clear; login $DEV $JD/p2_ald.jar alice@p2.local "$STU" >/dev/null; pg=$(page $JD/p2_ald.jar $DEV/user.php)
hasnt S14 "real student in development does not see development rewards" "$pg" "Ballpen</h3>"
r=$(post $DEV $JD/p2_ald.jar "$(csrf_of $DEV $JD/p2_ald.jar user.php)" user_action.php "act=redeem&reward=dev_ballpen&rk=$(rk)"); has S15 "real student cannot redeem a development reward by direct POST" "$r" "not+available"
hasnt S16 "production student page: no development rewards" "$(page $JD/p2_dave_1.jar $PROD/user.php)" "Ballpen"
hasnt S17 "production reward admin: development rewards not listed" "$(page $JA $PROD/rewards.php)" "Ballpen"
hasnt S18 "production request list: simulated request hidden" "$(page $JA "$PROD/admin.php?rs=all")" "$SIMREF"
r=$(ap admin_action.php "act=approve&id=$SIMID"); has S19 "production admin cannot act on a simulated request" "$r" "development+mode"
r=$(ap points.php "act=adjust&password=$ADM&confirm=1&user_id=106&delta=5&reason=prod+touch+sim&rk=$(rk)"); has S20 "production admin cannot change a simulated balance" "$r" "development+mode"
r=$(apd admin_action.php "act=approve&id=$SIMID"); has S21 "development admin can handle the simulated request" "$r" "msg="
chk S22 "real balances and real ledger unchanged by all simulated activity" "$REAL0" "$(sqlq "SELECT CONCAT(SUM(points),'/',(SELECT COUNT(*) FROM points_ledger WHERE is_simulated=0)) FROM users WHERE is_simulated=0")"
PS1=$(curl -s $PROD/public_stats.php); chk S23 "public statistics unchanged by simulated activity" "$(echo "$PS0" | grep -o '"totals":{[^}]*}')" "$(echo "$PS1" | grep -o '"totals":{[^}]*}')"
hasnt S24 "simulated student not in production leaderboard" "$PS1" "Simon"
r=$(apd points.php "act=penalty&user_id=106&type=disposal_cheating&incident=SIM-2&reason=dev+cap+test&confirmed=1"); has S25 "development penalty on simulated account capped at its balance" "$r" "msg="
chk S26 "simulated balance never negative" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE id=106 AND points < 0")"
r=$(simdep); hasnt S27 "simulator still refuses real cards" "$(curl -s -m 10 -b $JD/p2_dadm.jar -H 'Content-Type: application/json' -H "X-CSRF-Token: $DT" -d '{"action":"deposit","rfid":"P2ALICE01","chosen":"rec","item":"Plastic bottle"}' $DEV/bin_api.php)" '"ok":true'

echo "=== D. Deactivation instead of deletion"
HG=$(sqlq "SELECT CONCAT((SELECT COUNT(*) FROM deposits WHERE user_id=108),'/',(SELECT COUNT(*) FROM alerts WHERE user_id=108),'/',(SELECT COUNT(*) FROM points_ledger WHERE user_id=108),'/',(SELECT points FROM users WHERE id=108))")
TI=$(csrf_of $PROD $JA index.php)
r=$(post $PROD $JA "$TI" delete.php "id=108"); has D1 "removing a user with history deactivates instead" "$r" "deactivated"
chk D2 "account kept, disabled, deactivation recorded" "disabled 1 $AID" "$(sqlq "SELECT CONCAT(status,' ',deactivated_at IS NOT NULL,' ',deactivated_by) FROM users WHERE id=108")"
chk D3 "deposits, reports, ledger rows and balance all kept" "$HG" "$(sqlq "SELECT CONCAT((SELECT COUNT(*) FROM deposits WHERE user_id=108),'/',(SELECT COUNT(*) FROM alerts WHERE user_id=108),'/',(SELECT COUNT(*) FROM points_ledger WHERE user_id=108),'/',(SELECT points FROM users WHERE id=108))")"
thr_clear; has D4 "deactivated user cannot log in" "$(login $PROD $JD/p2_gina.jar gina@p2.local "$STU")" "disabled"
r=$(post $PROD $JA "$TI" delete.php "id=107"); has D5 "user without any history is deleted" "$r" "deleted"
chk D5b "gone" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE id=107")"
HE=$(sqlq "SELECT CONCAT((SELECT COUNT(*) FROM redeems WHERE user_id=105),'/',(SELECT COUNT(*) FROM points_ledger WHERE user_id=105))")
thr_clear; login $PROD $JD/p2_erin.jar erin@p2.local "$STU" >/dev/null; r=$(post $PROD $JD/p2_erin.jar "$(csrf_of $PROD $JD/p2_erin.jar user.php)" user_action.php "act=delete_account")
chk D6 "student closing the account: deactivated, history kept" "disabled $HE" "$(sqlq "SELECT status FROM users WHERE id=105") $(sqlq "SELECT CONCAT((SELECT COUNT(*) FROM redeems WHERE user_id=105),'/',(SELECT COUNT(*) FROM points_ledger WHERE user_id=105))")"
chk D7 "closed account's session ended" 302 "$(code -b $JD/p2_erin.jar $PROD/user.php)"

echo "=== G. Database guards (append-only ledger and audit, points only through the ledger)"
for s in "UPDATE users SET points = points + 1 WHERE id = 101|through the points ledger" "UPDATE points_ledger SET delta = 999 WHERE id = 1|append-only" "DELETE FROM points_ledger WHERE id = 1|append-only" \
         "DELETE FROM audit_log WHERE id = 1|append-only" "UPDATE audit_log SET action = 'x' WHERE id = 1|append-only" "INSERT INTO users (full_name,rfid,email,password_hash,points) VALUES ('X','P2X0001','x@p2.local','x',50)|start with 0 points"; do
  o=$(sqlx $DB "${s%%|*}" 2>&1); has G1 "refused by the database: ${s%%|*}" "$o" "${s#*|}"
done
sqlx segbin_p2_int "SET @segbin_ledger = 1; UPDATE users SET points = points + 7 WHERE id = 101" >/dev/null
o=$(clidb segbin_p2_int $IMG php tools/reconcile.php; echo "exit=$?"); has G2 "reconciliation detects a cached balance that bypassed the ledger" "$o" '"id":101'; has G2b "reconcile exits 1 on problems" "$o" "exit=1"

echo "=== I. Idle session expiry and session id rotation (SESSION_IDLE_MINUTES=1)"
runweb segbin-p2-idle 8086 -e DB_NAME=$DB -e SESSION_IDLE_MINUTES=1; waitweb $IDLE
thr_clear; login $IDLE $JD/p2_idle.jar dave@p2.local "$STU" >/dev/null; S1=$(grep PHPSESSID $JD/p2_idle.jar | awk '{print $7}'); cp $JD/p2_idle.jar $JD/p2_idle_old.jar
chk I1 "logged in" 200 "$(code -b $JD/p2_idle.jar -c $JD/p2_idle.jar $IDLE/user.php)"
sleep 32
chk I2 "active within the idle limit" 200 "$(code -b $JD/p2_idle.jar -c $JD/p2_idle.jar $IDLE/user.php)"; S2=$(grep PHPSESSID $JD/p2_idle.jar | awk '{print $7}')
chk I3 "session id rotated after half the idle limit" yes "$([ -n "$S2" ] && [ "$S1" != "$S2" ] && echo yes || echo "no ($S1 / $S2)")"
chk I4 "a request still in flight with the OLD id works for a short grace period" 200 "$(code -b $JD/p2_idle_old.jar $IDLE/user.php)"
sleep 70
chk I5 "OLD id is worthless after the grace period" 302 "$(code -b $JD/p2_idle_old.jar $IDLE/user.php)"
chk I6 "idle longer than the limit: logged out" 302 "$(code -b $JD/p2_idle.jar -c $JD/p2_idle.jar $IDLE/user.php)"
docker rm -f segbin-p2-idle >/dev/null 2>&1

echo "=== O. Logout is POST + CSRF only"
thr_clear; login $PROD $JD/p2_lo.jar dave@p2.local "$STU" >/dev/null; TL=$(csrf_of $PROD $JD/p2_lo.jar user.php)
chk O1 "GET logout.php shows a confirmation page" 200 "$(code -b $JD/p2_lo.jar -c $JD/p2_lo.jar $PROD/logout.php)"
chk O2 "...and does NOT log out" 200 "$(code -b $JD/p2_lo.jar -c $JD/p2_lo.jar $PROD/user.php)"
chk O3 "POST without the token refused (cross-site logout)" 403 "$(curl -s -o /dev/null -w '%{http_code}' -b $JD/p2_lo.jar -c $JD/p2_lo.jar -d 'x=1' $PROD/logout.php)"
chk O4 "...still logged in" 200 "$(code -b $JD/p2_lo.jar -c $JD/p2_lo.jar $PROD/user.php)"
hasnt O5 "portal has no GET logout link any more" "$(page $JD/p2_lo.jar $PROD/user.php)" 'href="logout.php"'
r=$(curl -s -o /dev/null -D - -b $JD/p2_lo.jar -c $JD/p2_lo.jar -d "csrf=$TL" $PROD/logout.php); has O6 "POST with token logs out" "$r" "Location: login.html"
chk O7 "session gone" 302 "$(code -b $JD/p2_lo.jar $PROD/user.php)"

echo "=== U. Dedicated least-privilege database account (scratch database)"
o=$(clidb segbin_p2_int $IMG php tools/create_app_db_user.php --user=segbin_t_app); APW=$(echo "$o" | sed -n 's/^  \([A-Za-z0-9]\{32\}\)$/\1/p' | head -1)
has U1 "tool creates the restricted account and prints its password once" "$o" "SELECT, INSERT, UPDATE, DELETE"
o=$(clidb segbin_p2_int $IMG php tools/create_app_db_user.php --user=segbin_t_app); has U2 "running it again changes nothing" "$o" "already exists"
chk U3 "grants: only DML on that one database" "GRANT USAGE ON *.* TO \`segbin_t_app\`@\`%\` IDENTIFIED BY PASSWORD|GRANT SELECT, INSERT, UPDATE, DELETE ON \`segbin_p2_int\`.* TO \`segbin_t_app\`@\`%\`" "$(sqlx "" "SHOW GRANTS FOR 'segbin_t_app'@'%'" | sed 's/ PASSWORD .*/ PASSWORD/' | paste -sd'|')"
appsql(){ docker exec $DBC mariadb -h127.0.0.1 -usegbin_t_app -p"$APW" -N segbin_p2_int -e "$1" 2>&1; }
for s in "DROP TABLE alerts" "ALTER TABLE users ADD COLUMN x INT" "CREATE TABLE t (i INT)" "DROP TRIGGER points_ledger_no_delete" "SELECT COUNT(*) FROM segbin_db.users" "DELETE FROM points_ledger"; do
  o=$(appsql "$s"); has U4 "restricted account refused: $s" "$o" "ERROR"; done
docker run -d --rm --name segbin-p2-app --network $NET -p 8087:80 -v "$ROOT:/var/www/html" -e DB_HOST=db -e DB_NAME=segbin_p2_int -e DB_USER=segbin_t_app -e DB_PASS="$APW" -e APP_ENV=production $IMG >/dev/null; waitweb $APPU
has U5 "site works with the restricted account (public stats)" "$(curl -s $APPU/public_stats.php)" '"ok":true'
thr_clear; sqlx segbin_p2_int "DELETE FROM login_attempts" >/dev/null; r=$(login $APPU $JD/p2_app.jar alice@p2.local "$STU"); has U6 "login works with the restricted account" "$r" '"ok":true'
r=$(post $APPU $JD/p2_app.jar "$(csrf_of $APPU $JD/p2_app.jar user.php)" user_action.php "act=cancel_redeem&id=501"); has U7 "ledger write (refund) works with the restricted account" "$r" "msg="
chk U8 "refund booked once, audit row written" "1 1" "$(sqlx segbin_p2_int "SELECT CONCAT((SELECT COUNT(*) FROM points_ledger WHERE kind='refund' AND redeem_id=501),' ',(SELECT COUNT(*) FROM audit_log WHERE action='redeem_cancelled'))")"
o=$(docker exec segbin-p2-app php tools/migrate.php; echo "exit=$?"); has U9 "migrations refuse to run with the restricted account and explain how" "$o" "administrative account"
docker rm -f segbin-p2-app >/dev/null 2>&1

echo "=== Q. Critical admin operations and their audit rows are atomic"
sqlx $DB "CREATE TRIGGER p2_audit_fail BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated audit failure'"
B0=$(pts 104); L0=$(nled 1); S0=$(stock kit); SET0=$(sqlq "SELECT v FROM settings WHERE k='points_bio'")
c1=$(ap points.php "act=adjust&password=$ADM&confirm=1&user_id=104&delta=11&reason=atomicity+test&rk=$(rk)"); c2=$(ap rewards.php "act=stock&id=$KIT&pool=real&delta=4&reason=atomicity"); c3=$(ap points.php "act=settings&points_bio=6")
DP=$(sqlq "SELECT id FROM redeems WHERE user_id=104 AND status='pending' ORDER BY id DESC LIMIT 1"); [ -n "$DP" ] && c4=$(ap admin_action.php "act=reject&id=$DP") || c4="500 (no pending)"
sqlx $DB "DROP TRIGGER p2_audit_fail"
chk Q1 "audit write fails -> the requests fail (no silent success)" "500 500 500 500" "${c1%% *} ${c2%% *} ${c3%% *} ${c4%% *}"
chk Q2 "...and NOTHING was changed (balance, ledger, stock, settings, request)" "$B0 $L0 $S0 $SET0 pending" "$(pts 104) $(nled 1) $(stock kit) $(sqlq "SELECT v FROM settings WHERE k='points_bio'") $(sqlq "SELECT status FROM redeems WHERE id=${DP:-0}")"

echo "=== Z. Final checks"
o=$(docker exec segbin-p2-prod php tools/reconcile.php; echo "exit=$?"); has Z1 "after every test: cached balances, refunds and stock reconcile" "$o" "RESULT: consistent"
chk Z2 "no negative balance anywhere" 0 "$(sqlq "SELECT COUNT(*) FROM users WHERE points < 0")"
chk Z3 "every refund is unique per request" 0 "$(sqlq "SELECT COUNT(*) FROM (SELECT redeem_id FROM points_ledger WHERE kind='refund' GROUP BY redeem_id HAVING COUNT(*)>1) x")"
for base in $PROD $DEV; do
  r=$(curl -s -m 8 -w '|%{http_code}' -H 'Content-Type: application/json' -d '{"key":"segbin-2026","action":"deposit","rfid":"P2DAVE001","chosen":"rec","actual":"rec"}' $base/bin_api.php); has Z4 "legacy hardware deposit endpoint replaced: 410 ($base)" "$r" '|410'
done
chk Z5 "no deposit for a real account was created by any test" 0 "$(sqlq "SELECT COUNT(*) FROM deposits d JOIN users u ON u.id=d.user_id WHERE u.is_simulated=0 AND d.ledger_id IS NOT NULL")"
home=$(curl -s $PROD/index.html); pg=$(page $JA $PROD/admin.php)
chk Z6 "teammate public-home files byte-identical to origin/WebApp (index.html, app.css, app.js)" "" "$(git diff origin/WebApp -- index.html app.css app.js)"
hasnt Z7 "public home does not load portal assets" "$home" "portal.css"
has Z8 "portal loads portal.css/portal.js (not the public app.css)" "$pg" 'portal.css?v=3'; hasnt Z8b "portal does not load app.css" "$pg" 'href="app.css'
for p in lib/ledger.php lib/rewards.php tools/expire_redemptions.php tools/reconcile.php tools/seed_dev_rewards.php tools/create_app_db_user.php migrations/002_phase2_points_rewards.sql tests/phase2.sh docs/PHASE2_POINTS.md \
         ncp3106_2026_dinocencio/ ncp3106_2026_dinocencio/index.php ncp3106_2026_dinocencio/auth.php ncp3106_2026_dinocencio/delete.php ncp3106_2026_dinocencio/connection.php; do
  chk Z9 "403 for new/internal file /$p" 403 "$(code "$PROD/$p")"; done
for p in points.php rewards.php audit.php; do chk Z10 "new admin page works for an admin: /$p" 200 "$(code -b $JA -c $JA $PROD/$p)"; done
chk Z11 "LIVE database untouched by the tests (users/deposits/redeems/ledger rows)" "$LIVE0" "$(livecount)"

echo; echo "RESULT: $P passed, $F failed"; [ $F -eq 0 ]
