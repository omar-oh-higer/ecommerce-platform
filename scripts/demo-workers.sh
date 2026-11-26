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
# It places the orders through the load balancer, waits until the workers sent every e-mail,
# then reads the workers' logs and prints: which worker sent the e-mail of which order, how many each worker did, and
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
    STATUS=$(head -1 /tmp/demo-workers-headers | cut -d' ' -f2)
    BY=$(grep -i '^x-served-by' /tmp/demo-workers-headers | tr -d '\r' | cut -d' ' -f2)
    if [ "$STATUS" != "201" ]; then
        # Refused (e.g. 429: more than 10 orders in the last minute for this customer).
        REASON=$(json "d.get('error', {}).get('message', '')" < /tmp/demo-workers-body 2>/dev/null || true)
        echo "    order refused: HTTP $STATUS $REASON"
        [ "$STATUS" = "429" ] && echo "    (limit: 10 orders per minute per customer — wait a minute, or use another customer)"
        break
    fi
    ORDER=$(json "d['data']['id']" < /tmp/demo-workers-body)
    echo "    order #$ORDER placed (API answered by $BY)"
    i=$((i + 1))
done

# Only the orders that were really placed are waited for.
N=$((i - 1))
if [ "$N" -eq 0 ]; then
    echo ">>> No order was placed."
    exit 1
fi

# Wait until every order was e-mailed (a real mail service such as Gmail takes a few seconds
# per e-mail, sometimes much more; Mailpit is almost instant). Checked every second, at most 120 s.
echo ">>> Waiting for the e-mail workers..."
waited=0
while :; do
    LOG=$(docker compose logs --no-color --since "$SINCE" email-worker | grep -E "Sent e-mail|Skipped duplicate" || true)
    done_count=$(echo "$LOG" | grep "Sent e-mail" | sed -E 's/.*for order (#[0-9]+).*/\1/' | sort -u | grep -c "#" || true)
    printf "\r    %s of %s e-mails sent (%s s)" "$done_count" "$N" "$waited"
    [ "$done_count" -ge "$N" ] && break
    if [ "$waited" -ge 120 ]; then
        echo; echo "    Not all sent after 120 s: check 'docker compose logs email-worker'"
        break
    fi
    sleep 1
    waited=$((waited + 1))
done
echo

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
