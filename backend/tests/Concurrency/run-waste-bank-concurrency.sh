#!/usr/bin/env bash
# STEP 19: two real PHP processes at the same moment, in the backend container, against the scratch
# database ecocycle_wb_concurrency (created and migrated here; never the normal "ecocycle" database).
#
#   bash backend/tests/Concurrency/run-waste-bank-concurrency.sh [rounds=20]
#
# A) the SAME completed submission, deposited by two workers at once: one deposit, one ledger entry,
#    one points award, balance = ledger.
# B) two payout requests at once from one resident (2000 BDT each, 3000 BDT available): exactly one
#    succeeds, the hold equals the open request, the other is refused.
# Exit code 1 if any check failed.
set -u
ROUNDS="${1:-20}"
C=ecocycle-backend
DB=ecocycle_wb_concurrency
PW="${MYSQL_ROOT_PASSWORD:-root123}"
W="tests/Concurrency/waste_bank_worker.php"
run() { MSYS_NO_PATHCONV=1 docker exec -e DB_DATABASE=$DB "$C" "$@"; }

MSYS_NO_PATHCONV=1 docker exec ecocycle-mysql mysql -uroot -p"$PW" -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" 2>/dev/null
run php artisan migrate --force --seed --seeder='Database\Seeders\RolePermissionSeeder' >/dev/null || { echo "migrate failed"; exit 1; }
ids=$(run php $W setup | tail -1)
resident=$(echo "$ids" | sed -E 's/.*"resident":([0-9]+).*/\1/')
echo "setup: $ids"

fail=0; passA=0; passB=0
for i in $(seq 1 "$ROUNDS"); do
  # A) same submission, two workers
  sid=$(run php $W submission "$resident" | tail -1 | sed -E 's/.*"submission":([0-9]+).*/\1/')
  go="/tmp/wb-go-A-$i"
  run rm -f "$go"
  run php $W deposit "$sid" "$go" > "/tmp/wbA1.$$" & p1=$!
  run php $W deposit "$sid" "$go" > "/tmp/wbA2.$$" & p2=$!
  sleep 2; run touch "$go"; wait $p1 $p2
  st=$(run php $W state "$resident" "$sid" | tail -1)
  if echo "$st" | grep -q '"deposits":1,"deposit_entries":1,"awards":1' && [ "$(echo "$st" | sed -E 's/.*"balance":"([0-9.]+)".*/\1/')" = "$(echo "$st" | sed -E 's/.*"ledger":"([0-9.]+)".*/\1/')" ]; then
    passA=$((passA+1)); else echo "A round $i FAILED: $st | $(tail -1 /tmp/wbA1.$$) | $(tail -1 /tmp/wbA2.$$)"; fail=1; fi

  # B) two payout requests at once, each 2000 of 3000+ available
  go="/tmp/wb-go-B-$i"
  run rm -f "$go"
  run php $W redeem "$resident" 2000.00 "$go" > "/tmp/wbB1.$$" & p1=$!
  run php $W redeem "$resident" 2000.00 "$go" > "/tmp/wbB2.$$" & p2=$!
  sleep 2; run touch "$go"; wait $p1 $p2
  oks=$(cat "/tmp/wbB1.$$" "/tmp/wbB2.$$" | grep -c '"ok":true')
  st=$(run php $W state "$resident" 0 | tail -1)
  if [ "$oks" = "1" ] && echo "$st" | grep -q '"held":"2000.00","open_requests_sum":"2000.00","open_requests":1'; then
    passB=$((passB+1)); else echo "B round $i FAILED: oks=$oks $st | $(tail -1 /tmp/wbB1.$$) | $(tail -1 /tmp/wbB2.$$)"; fail=1; fi
done
rm -f /tmp/wbA1.$$ /tmp/wbA2.$$ /tmp/wbB1.$$ /tmp/wbB2.$$
echo "A (same deposit, two workers): $passA/$ROUNDS rounds passed"
echo "B (two payout requests at once): $passB/$ROUNDS rounds passed"
exit $fail
