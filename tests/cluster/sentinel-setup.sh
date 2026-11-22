#!/usr/bin/env bash
# Boot the 1 master + 2 replicas + 3 sentinels Valkey topology used by
# the Sentinel test suite.
#
#   tests/cluster/sentinel-setup.sh
#
# Idempotent. Waits for sentinels to know the master before returning.
set -euo pipefail

cd "$(dirname "$0")"

echo "Booting Sentinel-managed Valkey on 127.0.0.1:6500-6502 + 26500-26502..."
docker compose -f sentinel-compose.yml up -d --wait

# Wait for sentinels to know about the master and quorum is satisfied.
for _ in $(seq 1 20); do
    addr=$(valkey-cli -p 26500 sentinel get-master-addr-by-name mymaster 2>/dev/null | head -2 | tr '\n' ' ' || true)
    if [ -n "$addr" ]; then
        echo "Sentinel reports master: $addr"
        break
    fi
    sleep 1
done

if [ -z "${addr:-}" ]; then
    echo "Sentinels did not report a master in time" >&2
    exit 1
fi

# Wait for both replicas to finish their first sync, so tests never read
# from empty replicas.
for _ in $(seq 1 30); do
    synced=1
    for port in 6501 6502; do
        valkey-cli -p "$port" info replication 2>/dev/null | tr -d '\r' | grep -q '^master_link_status:up$' || synced=0
    done
    master_info=$(valkey-cli -p 6500 info replication 2>/dev/null | tr -d '\r' || true)
    echo "$master_info" | grep -q '^connected_slaves:2$' || synced=0
    [ "$(echo "$master_info" | grep -c '^slave[0-9]*:.*state=online')" -eq 2 ] || synced=0
    if [ "$synced" -eq 1 ]; then
        echo "Replicas 6501 and 6502 are in sync with master 6500"
        exit 0
    fi
    sleep 1
done

echo "Replicas did not finish syncing with the master within 30s" >&2
exit 1
