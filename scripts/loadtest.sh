#!/bin/sh
# Requirement 5 — load test through the load balancer (nginx) with k6.
#
#   scripts/loadtest.sh                  500 requests (10 per second, ~50 s)
#   scripts/loadtest.sh core-api-2       same, and core-api-2 is STOPPED after 15 s,
#                                        then started again 20 s later
#
#   MODE=kill scripts/loadtest.sh core-api-2
#                                        a CRASH instead of a clean stop: the replica is killed at
#                                        once, cutting the requests it was answering
#
#   Options (environment): REQUESTS=500 RATE=10 USERS=20 STOP_AT=15 DOWN_FOR=20 MODE=stop|kill
#   e.g.  REQUESTS=1000 RATE=20 scripts/loadtest.sh core-api-3
#
# The result shows how many requests each replica answered, how many failed, and the
# response times. Failed requests are printed with their time, to line up with the stop.
set -e
cd "$(dirname "$0")/.."

echo ">>> Preparing the load-test customers"
docker compose exec -T core-api-1 php artisan loadtest:users --count="${USERS:-20}"

if [ -n "$1" ]; then
    (
        sleep "${STOP_AT:-15}"
        if [ "${MODE:-stop}" = "kill" ]; then
            echo ">>> $(date +%T) KILLING $1 (crash)"
            docker compose kill "$1" >/dev/null 2>&1
        else
            echo ">>> $(date +%T) STOPPING $1"
            docker compose stop "$1" >/dev/null 2>&1
        fi
        echo ">>> $(date +%T) $1 is down"
        sleep "${DOWN_FOR:-20}"
        echo ">>> $(date +%T) STARTING $1 again"
        docker compose start "$1" >/dev/null 2>&1
        echo ">>> $(date +%T) $1 started"
    ) &
fi

echo ">>> $(date +%T) Sending ${REQUESTS:-500} requests at ${RATE:-10}/s through nginx"
docker compose run --rm k6 run --quiet /scripts/load.js
wait
