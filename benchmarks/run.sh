#!/usr/bin/env bash
# The same Symfony application on PAM (this runtime), FrankenPHP in worker mode
# and nginx + PHP-FPM: requests per second, latency percentiles and memory.
#
#   benchmarks/run.sh [results.md]
#
# Environment (defaults in brackets):
#   PAM_BINARY [pam]  PHP_FPM_BINARY [php-fpm]
#   FRANKENPHP_BINARY [unset: FrankenPHP is skipped]
#   NGINX_BINARY [nginx]  WRK [wrk]  PHP [php]  COMPOSER [composer]
#   WORKERS [4]  CONNECTIONS [64]  DURATION [20s]  ROUNDS [3]
#   SERVER_CPUS [0-3]  CLIENT_CPUS [4-7]   (taskset lists: keep them apart)
#   SKELETON [^8.2]  PORT [18451]
set -euo pipefail

package=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
out=${1:-}
pam=${PAM_BINARY:-pam}
frankenphp=${FRANKENPHP_BINARY:-}
fpm=${PHP_FPM_BINARY:-php-fpm}
nginx=${NGINX_BINARY:-nginx}
wrk=${WRK:-wrk}
php=${PHP:-php}
composer=${COMPOSER:-composer}
workers=${WORKERS:-4}
connections=${CONNECTIONS:-64}
duration=${DURATION:-20s}
rounds=${ROUNDS:-3}
server_cpus=${SERVER_CPUS:-0-3}
client_cpus=${CLIENT_CPUS:-4-7}
skeleton=${SKELETON:-^8.2}
port=${PORT:-18451}
work=$(mktemp -d)
app="$work/app"
server=
fpm_pid=

stop_server() {
    if [ -n "$server" ] && kill -0 "$server" 2>/dev/null; then
        kill -TERM "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    server=
}
cleanup() {
    stop_server
    if [ -n "$fpm_pid" ] && kill -0 "$fpm_pid" 2>/dev/null; then
        kill -TERM "$fpm_pid" 2>/dev/null || true
        wait "$fpm_pid" 2>/dev/null || true
    fi
    if [ -n "${BENCH_KEEP:-}" ]; then echo "bench: keeping $work" >&2; else rm -rf "$work"; fi
}
trap cleanup EXIT

# --- the application -------------------------------------------------------
mkdir "$work/pam-symfony-runtime"
tar -C "$package" --exclude=./vendor --exclude=./.git --exclude=./composer.lock \
    --exclude=./.phpstan-cache --exclude=./.phpunit.cache --exclude=./.pam-runtime -cf - . | tar -C "$work/pam-symfony-runtime" -xf -
"$composer" create-project --no-interaction --no-progress --quiet symfony/skeleton "$app" "$skeleton"
cd "$app"
"$composer" config repositories.pam-symfony-runtime "{\"type\": \"path\", \"url\": \"$work/pam-symfony-runtime\", \"options\": {\"symlink\": false}}"
"$composer" require --no-interaction --no-progress --quiet 'pushinbr/pam-symfony-runtime:*@dev'
cp "$package/benchmarks/BenchController.php" src/Controller/
"$composer" dump-autoload --no-interaction --quiet --optimize --classmap-authoritative
printf 'APP_ENV=prod\nAPP_DEBUG=0\n' > .env.local
APP_ENV=prod APP_DEBUG=0 "$php" bin/console cache:clear --quiet

# PAM's own settings in its workers (OPcache without timestamp checks, the
# tracing JIT), given to FrankenPHP and PHP-FPM too
ini="$work/php.ini"
cat > "$ini" <<INI
opcache.enable=1
opcache.enable_cli=1
opcache.validate_timestamps=0
opcache.memory_consumption=128
opcache.jit=tracing
opcache.jit_buffer_size=128M
memory_limit=128M
display_errors=0
log_errors=1
INI

wait_ready() {
    for _ in $(seq 1 200); do
        curl -fsS -o /dev/null "http://127.0.0.1:$port/hello" 2>/dev/null && return 0
        kill -0 "$server" 2>/dev/null || { echo "bench: server exited" >&2; cat "$work/server.log" >&2; exit 1; }
        sleep 0.1
    done
    echo "bench: server not ready" >&2; cat "$work/server.log" >&2; exit 1
}

# PSS of every process of the server tree (threads once), in MB
memory() {
    local pids total=0
    pids=$(pstree -pT "$server" 2>/dev/null | grep -o '([0-9]\+)' | tr -d '()' || echo "$server")
    for pid in $pids; do
        kb=$(awk '/^Pss:/ {print $2}' "/proc/$pid/smaps_rollup" 2>/dev/null || echo 0)
        total=$((total + ${kb:-0}))
    done
    awk -v kb="$total" 'BEGIN { printf "%.1f", kb / 1024 }'
}

results="$work/results.tsv"
: > "$results"

measure() { # server-name expected-mode
    local name=$1 path mode
    mode=$(curl -fsS "http://127.0.0.1:$port/mode")
    [ "$mode" = "$2" ] || { echo "bench: $name runs in mode '$mode', expected '$2'" >&2; exit 1; }
    for path in /hello /work; do
        # warm every worker up
        taskset -c "$client_cpus" "$wrk" -t 2 -c "$connections" -d 5s "http://127.0.0.1:$port$path" > /dev/null
        for round in $(seq 1 "$rounds"); do
            taskset -c "$client_cpus" "$wrk" -t 4 -c "$connections" -d "$duration" --latency "http://127.0.0.1:$port$path" > "$work/wrk.txt"
            rps=$(awk '/^Requests\/sec:/ {print $2}' "$work/wrk.txt")
            p50=$(awk '$1 == "50%" {print $2}' "$work/wrk.txt")
            p99=$(awk '$1 == "99%" {print $2}' "$work/wrk.txt")
            errors=$(awk '/Non-2xx|Socket errors/ {print}' "$work/wrk.txt" | tr '\n' ' ')
            printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$name" "$path" "$round" "$rps" "$p50" "$p99" "$(memory)" "$errors" >> "$results"
            echo "bench: $name $path round $round: $rps req/s, p50 $p50, p99 $p99 ${errors}"
        done
    done
}

# --- PAM ---------------------------------------------------------------------
PAM_BINARY="$pam" taskset -c "$server_cpus" "$php" vendor/bin/pam-symfony start --workers "$workers" --port "$port" > "$work/server.log" 2>&1 &
server=$!
wait_ready
measure "PAM $("$pam" --version | awk '{print $2}')" 'web=1&worker=1'
stop_server

# --- FrankenPHP, worker mode (only with FRANKENPHP_BINARY) ----------------------
if [ -n "$frankenphp" ]; then
cat > "$work/Caddyfile" <<CADDY
{
    admin off
    auto_https off
    frankenphp {
        num_threads $workers
        php_ini opcache.enable 1
        php_ini opcache.validate_timestamps 0
        php_ini opcache.memory_consumption 128
        php_ini opcache.jit tracing
        php_ini opcache.jit_buffer_size 128M
        php_ini memory_limit 128M
        worker {
            file $app/public/index.php
            num $workers
        }
    }
}
:$port {
    root * $app/public
    php_server
    log {
        output discard
    }
}
CADDY
taskset -c "$server_cpus" "$frankenphp" run --config "$work/Caddyfile" > "$work/server.log" 2>&1 &
server=$!
wait_ready
measure "FrankenPHP $("$frankenphp" version | awk '{print $2}') worker" 'web=1&worker=1'
stop_server
fi

# --- nginx + PHP-FPM ---------------------------------------------------------
mkdir -p "$work/nginx/logs" "$work/nginx/tmp"
cat > "$work/fpm.conf" <<FPM
[global]
error_log = $work/fpm.log
daemonize = no
[www]
listen = $work/fpm.sock
pm = static
pm.max_children = $workers
clear_env = no
FPM
cat > "$work/nginx.conf" <<NGINX
daemon off;
worker_processes 1;
pid $work/nginx/nginx.pid;
error_log $work/nginx/logs/error.log;
events { worker_connections 4096; }
http {
    access_log off;
    client_body_temp_path $work/nginx/tmp;
    fastcgi_temp_path $work/nginx/tmp;
    proxy_temp_path $work/nginx/tmp;
    uwsgi_temp_path $work/nginx/tmp;
    scgi_temp_path $work/nginx/tmp;
    keepalive_requests 100000;
    upstream php { server unix:$work/fpm.sock; }
    server {
        listen 127.0.0.1:$port;
        root $app/public;
        location / { try_files \$uri /index.php\$is_args\$args; }
        location = /index.php {
            fastcgi_pass php;
            fastcgi_param SCRIPT_FILENAME $app/public/index.php;
            fastcgi_param SCRIPT_NAME /index.php;
            fastcgi_param REQUEST_METHOD \$request_method;
            fastcgi_param REQUEST_URI \$request_uri;
            fastcgi_param QUERY_STRING \$query_string;
            fastcgi_param CONTENT_TYPE \$content_type;
            fastcgi_param CONTENT_LENGTH \$content_length;
            fastcgi_param SERVER_PROTOCOL \$server_protocol;
            fastcgi_param SERVER_NAME \$server_name;
            fastcgi_param SERVER_PORT \$server_port;
            fastcgi_param REMOTE_ADDR \$remote_addr;
            fastcgi_param HTTP_HOST \$host;
            internal;
        }
    }
}
NGINX
APP_ENV=prod APP_DEBUG=0 taskset -c "$server_cpus" "$fpm" --nodaemonize -c "$ini" -y "$work/fpm.conf" > "$work/fpm.out" 2>&1 &
fpm_pid=$!
taskset -c "$server_cpus" "$nginx" -p "$work/nginx" -c "$work/nginx.conf" > "$work/server.log" 2>&1 &
server=$!
wait_ready
nginx_pid=$server
measure_fpm() {
    # memory counts nginx and PHP-FPM
    local saved=$server
    measure "nginx $("$nginx" -v 2>&1 | sed 's|.*/||') + PHP-FPM $("$fpm" -v | awk 'NR==1 {print $2}')" ''
    server=$saved
}
memory() {
    local total=0 pid kb
    for root in "$nginx_pid" "$fpm_pid"; do
        for pid in $(pstree -pT "$root" 2>/dev/null | grep -o '([0-9]\+)' | tr -d '()'); do
            kb=$(awk '/^Pss:/ {print $2}' "/proc/$pid/smaps_rollup" 2>/dev/null || echo 0)
            total=$((total + ${kb:-0}))
        done
    done
    awk -v kb="$total" 'BEGIN { printf "%.1f", kb / 1024 }'
}
measure_fpm
stop_server
kill -TERM "$fpm_pid" 2>/dev/null || true
wait "$fpm_pid" 2>/dev/null || true

# --- report ------------------------------------------------------------------
report=$(
    echo "| Server | Route | req/s (median of $rounds) | p50 | p99 | Memory (PSS, MB) |"
    echo "|---|---|---:|---:|---:|---:|"
    cut -f1,2 "$results" | sort -u | while IFS=$'\t' read -r name path; do
        awk -F'\t' -v n="$name" -v p="$path" '$1 == n && $2 == p' "$results" | sort -t$'\t' -k4,4n | awk -F'\t' -v rounds="$rounds" '
            NR == int((rounds + 1) / 2) { printf "| %s | `%s` | %.0f | %s | %s | %s |\n", $1, $2, $4, $5, $6, $7 }'
    done
    echo
    echo "Symfony $(cd "$app" && "$composer" show symfony/http-kernel | sed -n 's/^versions : \* //p'), $workers workers, wrk -t4 -c$connections -d$duration on CPUs $client_cpus, servers on CPUs $server_cpus, $(nproc) CPUs, $(uname -sr)."
)
echo "$report"
[ -z "$out" ] || { echo "$report" > "$out"; cp "$results" "${out%.md}.tsv"; }
