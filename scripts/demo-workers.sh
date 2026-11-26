#!/bin/sh
# Requirement 5 — the 3 e-mail workers share one queue, and every order is e-mailed exactly once.
#
#   scripts/demo-workers.sh                 9 orders as customer@store.test
#   scripts/demo-workers.sh 6               6 orders
#   CUSTOMER_EMAIL=you+demo@gmail.com CUSTOMER_PASSWORD=... scripts/demo-workers.sh
#                                           orders by a customer whose inbox you can open
#
# (At most 10 orders per minute per customer: the API's rate limit for placing orders.)
#
# It places the orders through the load balancer, waits for the workers, then reads the workers'
# logs and prints: which worker sent the e-mail of which order, how many each worker did, and
# whether any order was e-mailed more than once.
set -e
cd "$(dirname "$0")/.."

N="${1:-9}"
EMAIL="${CUSTOMER_EMAIL:-customer@store.test}"
PASSWORD="${CUSTOMER_PASSWORD:-password}"
API="http://localhost:${APP_PORT:-8000}/api/v1"
SINCE=$(date -u +%Y-%m-%dT%H:%M:%SZ)

json() { python3 -c "import json,sys; d=json.load(sys.stdin); print($1)"; }

TOKEN=$(curl -s -X POST "$API/auth/login" -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}" | json "d['access_token']")

# A product with stock.
PRODUCT=$(curl -s "$API/products?per_page=50" -H 'Accept: application/json' \
    | json "next(p['id'] for p in d['data'] if (p.get('stock') or {}).get('quantity', 0) >= $N)")

echo ">>> Placing $N orders as $EMAIL (product $PRODUCT)"
i=1
while [ "$i" -le "$N" ]; do
    curl -s -D /tmp/demo-workers-headers -o /tmp/demo-workers-body -X POST "$API/orders" \
        -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
        -d "{\"items\":[{\"product_id\":$PRODUCT,\"quantity\":1}]}"
    ORDER=$(json "d['data']['id']" < /tmp/demo-workers-body)
    BY=$(grep -i '^x-served-by' /tmp/demo-workers-headers | tr -d '\r' | cut -d' ' -f2)
    echo "    order #$ORDER placed (API answered by $BY)"
    i=$((i + 1))
done

echo ">>> Waiting 8 s for the e-mail workers..."
sleep 8

LOG=$(docker compose logs --no-color --since "$SINCE" email-worker | grep -E "Sent e-mail|Skipped duplicate" || true)

echo
echo "================ Who sent which e-mail ================"
echo "$LOG" | sed -E 's/^(email-worker-[0-9]+).*(Sent e-mail|Skipped duplicate) for order (#[0-9]+).*/  \3  →  \1  (\2)/' | sort -t'#' -k2 -n
echo
echo "E-mails sent per worker:"
for w in 1 2 3; do
    c=$(echo "$LOG" | grep -c "^email-worker-$w .*Sent e-mail" || true)
    echo "  email-worker-$w : $c"
done
echo
DUPES=$(echo "$LOG" | grep "Sent e-mail" | sed -E 's/.*for order (#[0-9]+).*/\1/' | sort | uniq -d)
SENT=$(echo "$LOG" | grep -c "Sent e-mail" || true)
if [ -z "$DUPES" ]; then
    echo "Orders e-mailed: $SENT — each exactly once."
else
    echo "SENT MORE THAN ONCE: $DUPES"
fi
echo "======================================================="
