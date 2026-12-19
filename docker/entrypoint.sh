#!/usr/bin/env bash
set -Eeuo pipefail

# Load optional Docker secret files (VAR_FILE -> VAR) without writing them to disk.
for variable in APP_SECRET DATABASE_URL REDIS_URL AMQP_URL SENTRY_DSN MATRIX_ACCESS_TOKEN MATRIX_HOMESERVER_URL MATRIX_ROOM_ID; do
    file_variable="${variable}_FILE"
    file_path="${!file_variable:-}"
    if [[ -n "${file_path}" ]]; then
        if [[ ! -r "${file_path}" ]]; then
            echo "Secret file for ${variable} is not readable" >&2
            exit 78
        fi
        value="$(cat "${file_path}")"
        export "${variable}=${value}"
    fi
done

if [[ $# -gt 0 ]]; then
    role="$1"
    shift
else
    role="http"
fi

mkdir -p /tmp/app

case "${role}" in
    http)
        main_command=(rr serve -c /app/docker/rr/http.yaml)
        ;;
    jobs)
        php /app/bin/console app:queue:setup --no-interaction
        php /app/bin/render-jobs-config.php --output=/tmp/app/rr-jobs.yaml
        main_command=(rr serve -c /tmp/app/rr-jobs.yaml)
        ;;
    outbox)
        php /app/bin/console app:queue:setup --no-interaction
        main_command=(php /app/bin/console app:outbox:work --no-interaction)
        ;;
    *)
        # Allow `docker compose run --rm app-http <command> ...`.
        exec "$role" "$@"
        ;;
esac

export APP_MAIN_ROLE="${role}"
cd /tmp/app

"${main_command[@]}" &
main_pid=$!

(cd /tmp/app && exec rr serve -c /app/docker/rr/management.yaml) &
management_pid=$!

stopping=0
on_term() {
    stopping=1
    kill -TERM "${main_pid}" "${management_pid}" 2>/dev/null || true
}
trap on_term TERM INT

wait_status=0
if wait -n "${main_pid}" "${management_pid}"; then
    wait_status=0
else
    wait_status=$?
fi

# If one process exits, stop its sibling and let Docker restart the container if needed.
kill -TERM "${main_pid}" "${management_pid}" 2>/dev/null || true
wait "${main_pid}" 2>/dev/null || true
wait "${management_pid}" 2>/dev/null || true

if [[ "${stopping}" -eq 1 ]]; then
    exit 0
fi
exit "${wait_status}"
