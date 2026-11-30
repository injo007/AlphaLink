#!/usr/bin/env bash
set -Eeuo pipefail

api_root="${1:?Application API directory is required}"
worker_count="${2:?Worker count is required}"

[[ "$worker_count" =~ ^[0-9]+$ ]] && (( worker_count > 0 )) || {
    printf 'Invalid suppression worker count.\n' >&2
    exit 2
}

declare -a worker_pids=()

stop_workers() {
    local worker_pid

    trap - EXIT INT TERM
    for worker_pid in "${worker_pids[@]}"; do
        kill -TERM "$worker_pid" 2>/dev/null || true
    done
    for worker_pid in "${worker_pids[@]}"; do
        wait "$worker_pid" 2>/dev/null || true
    done
}

trap stop_workers EXIT
trap 'exit 0' INT TERM

for ((worker_index = 0; worker_index < worker_count; worker_index++)); do
    /usr/bin/php "${api_root}/artisan" queue:work drop_suppression \
        --queue=drop-suppression --sleep=1 --tries=1 --timeout=0 --max-time=3600 &
    worker_pids+=("$!")
done

worker_status=0
wait -n || worker_status=$?
exit "$worker_status"
