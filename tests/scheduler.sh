#!/usr/bin/env bash
# Scheduler (docker-compose service "scheduler" -> tools/housekeeping.php) against a SCRATCH database. The live DB is only read.
#     bash tests/scheduler.sh run | teardown
# Proves: failure recovery (database unreachable, maintenance window), the job resumes by itself, idempotency, and two
# schedulers + manual runs at the same time refund exactly once. (Claim-versus-expiry races at the deadline: tests/phase2.sh X.)
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
ROOT="$(pwd -W 2>/dev/null || pwd)"
NET=ncp3106_2026_dinocencio_default; IMG=segbin-web; DBC=ncp3106_2026_dinocencio-db-1; DB=segbin_sched_t
BACKUP_SQL="${BACKUP_SQL:-$(ls -t ../segbin_backups/pre-phase1-*.sql 2>/dev/null | head -1)}"
dbpass() { docker exec $DBC printenv MARIADB_ROOT_PASSWORD; }
sqlx() { docker exec $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1 -e \"$2\""; }
sqlin() { docker exec -i $DBC sh -c "mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -N $1"; }
# the SAME command line as the compose service
LOOP='echo scheduler started, every ${SCHEDULER_INTERVAL}s; while :; do php tools/housekeeping.php || echo "housekeeping exited with $?"; sleep ${SCHEDULER_INTERVAL}; done'
sched() { local name=$1 host=$2; docker run -d --rm --name "$name" --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e SCHEDULER_INTERVAL=2 -e DB_HOST=$host -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG sh -c "$LOOP" >/dev/null; }
teardown() { docker stop sched-a sched-b sched-bad >/dev/null 2>&1; sqlx "" "DROP DATABASE IF EXISTS $DB"; true; }
if [ "${1:-}" = teardown ]; then teardown; echo "torn down"; exit 0; fi
[ "${1:-}" = run ] || { echo "usage: bash tests/scheduler.sh run|teardown"; exit 1; }
teardown
P=0; F=0
chk() { if [ "$3" = "$4" ]; then P=$((P+1)); printf 'PASS %-5s %s [%s]\n' "$1" "$2" "$4"; else F=$((F+1)); printf 'FAIL %-5s %s [expected: %s | got: %s]\n' "$1" "$2" "$3" "$4"; fi; }
has() { case "$3" in *"$4"*) P=$((P+1)); printf 'PASS %-5s %s\n' "$1" "$2";; *) F=$((F+1)); printf 'FAIL %-5s %s [missing: %s | got: %.300s]\n' "$1" "$2" "$4" "$3";; esac; }
LIVE0=$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM redeems))")

sqlx "" "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sed "s/\`segbin_db\`/\`$DB\`/g" "$BACKUP_SQL" | sqlin ""
docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/migrate.php >/dev/null 2>&1
# 5 students, each with ONE overdue pending request (100 points reserved through the ledger)
sqlin $DB <<'SQL'
SET @segbin_ledger = 1;
INSERT INTO users (id, full_name, rfid, email, password_hash, role, points) VALUES (301,'S1','SCH0000301','s1@sch.local','x','student',0),(302,'S2','SCH0000302','s2@sch.local','x','student',0),(303,'S3','SCH0000303','s3@sch.local','x','student',0),(304,'S4','SCH0000304','s4@sch.local','x','student',0),(305,'S5','SCH0000305','s5@sch.local','x','student',0);
INSERT INTO points_ledger (user_id, kind, delta, balance_after, ref, reason, actor_label) SELECT id, 'adjustment', 100, 100, CONCAT('schfix:', id), 'fixture', 'test' FROM users WHERE id BETWEEN 301 AND 305;
INSERT INTO redeems (id, user_id, reward_id, reward, cost, status, reference, legacy, expires_at) SELECT id + 600, id, 'kit', 'School supplies kit', 100, 'pending', CONCAT('RD-SCH', id), 0, NOW() - INTERVAL 1 MINUTE FROM users WHERE id BETWEEN 301 AND 305;
INSERT INTO points_ledger (user_id, kind, delta, balance_after, ref, redeem_id, reason, actor_label) SELECT id, 'reserve', -100, 0, CONCAT('reserve:RD-SCH', id), id + 600, 'fixture', 'test' FROM users WHERE id BETWEEN 301 AND 305;
UPDATE users SET points = 0 WHERE id BETWEEN 301 AND 305;
SET @segbin_ledger = NULL;
SQL
chk K0 "fixture: 5 overdue pending requests, 0 available each" "5 0" "$(sqlx $DB "SELECT CONCAT(COUNT(*),' ',(SELECT SUM(points) FROM users WHERE id BETWEEN 301 AND 305)) FROM redeems WHERE status='pending' AND expires_at < NOW()")"

echo "=== K. Failure recovery"
sched sched-bad nonexistent-db-host; sleep 7
lg=$(docker logs sched-bad 2>&1); has K1 "database unreachable: each run fails cleanly (exit 1) ..." "$lg" "housekeeping exited with 1"
chk K1b "... and the loop keeps running (several attempts, container alive)" "yes" "$([ "$(printf '%s\n' "$lg" | grep -c 'exited with 1')" -ge 2 ] && [ -n "$(docker ps -q -f name=sched-bad)" ] && echo yes)"
docker stop sched-bad >/dev/null
sqlx $DB "UPDATE schema_migrations SET status='started' WHERE version=(SELECT MAX(version) FROM schema_migrations)"
sched sched-a db; sleep 6
lg=$(docker logs sched-a 2>&1); has K2 "maintenance window (migration 'started'): runs stop with exit 2, nothing half-done" "$lg" "housekeeping exited with 2"
chk K2b "nothing expired during maintenance" 5 "$(sqlx $DB "SELECT COUNT(*) FROM redeems WHERE status='pending'")"
sqlx $DB "UPDATE schema_migrations SET status='applied'"
echo "=== L. Recovery + idempotency + concurrency (two schedulers + 6 manual runs at once)"
sched sched-b db
for i in 1 2 3 4 5 6; do docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/housekeeping.php >/dev/null 2>&1 & done; wait
sleep 7
chk L1 "the job resumed by itself after maintenance: all 5 expired" "5" "$(sqlx $DB "SELECT COUNT(*) FROM redeems WHERE status='expired' AND id BETWEEN 901 AND 905")"
chk L2 "exactly ONE refund per request despite 2 schedulers + 6 parallel manual runs" "5 5" "$(sqlx $DB "SELECT CONCAT(COUNT(*),' ',COUNT(DISTINCT redeem_id)) FROM points_ledger WHERE kind='refund' AND redeem_id BETWEEN 901 AND 905")"
chk L3 "balances back to 100 each" "500" "$(sqlx $DB "SELECT SUM(points) FROM users WHERE id BETWEEN 301 AND 305")"
sleep 5
chk L5 "later runs change nothing (idempotent)" "5 500" "$(sqlx $DB "SELECT CONCAT((SELECT COUNT(*) FROM points_ledger WHERE kind='refund' AND redeem_id BETWEEN 901 AND 905),' ',(SELECT SUM(points) FROM users WHERE id BETWEEN 301 AND 305))")"
o=$(docker run --rm --network $NET -v "$ROOT:/var/www/html" -w /var/www/html -e DB_HOST=db -e DB_NAME=$DB -e DB_USER=root -e DB_PASS="$(dbpass)" -e APP_ENV=production $IMG php tools/reconcile.php 2>&1; echo "exit=$?"); has L6 "reconciliation consistent" "$o" "exit=0"
chk L7 "audit: one 'redeem_expired' per request, by the system" "5 5" "$(sqlx $DB "SELECT CONCAT(COUNT(*),' ',SUM(actor_label='system')) FROM audit_log WHERE action='redeem_expired'")"
echo "=== M. The live scheduler service"
chk M1 "live scheduler container running with restart policy unless-stopped" "running unless-stopped" "$(docker inspect ncp3106_2026_dinocencio-scheduler-1 --format '{{.State.Status}} {{.HostConfig.RestartPolicy.Name}}' 2>&1)"
lg=$(docker logs --since 10m ncp3106_2026_dinocencio-scheduler-1 2>&1); chk M2 "live scheduler: no failed runs in the last 10 minutes" 0 "$(printf '%s\n' "$lg" | grep -c 'exited with')"
chk M3 "live scheduler uses the restricted database account" "DB_USER=segbin_app" "$(docker inspect ncp3106_2026_dinocencio-scheduler-1 --format '{{range .Config.Env}}{{println .}}{{end}}' | grep '^DB_USER=')"
chk Z1 "live database unchanged" "$LIVE0" "$(sqlx segbin_db "SELECT CONCAT((SELECT COUNT(*) FROM users),' ',(SELECT COALESCE(SUM(points),0) FROM users),' ',(SELECT COUNT(*) FROM redeems))")"
teardown
echo; echo "RESULT: $P passed, $F failed"
