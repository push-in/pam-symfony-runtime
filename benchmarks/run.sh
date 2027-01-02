#!/usr/bin/env bash
# Serves one Symfony application (symfony/skeleton with the controller of app/)
# with pam-symfony-runtime, FrankenPHP's worker mode (symfony/runtime's own
# FrankenPHP runner) and nginx + PHP-FPM, loads each route with wrk and prints
# req/s, p99 latency and the memory of the whole server (PSS of every process it
# runs).
#
#   benchmarks/run.sh
#
# Each runtime that has a binary takes part; a binary that is set but cannot be
# run stops the script before anything starts. Environment, with defaults:
#   PAM_BIN=pam  FRANKENPHP_BIN=  PHP_FPM_BIN=  NGINX_BIN=  WRK_BIN=wrk  PHP_BIN=php
#   PHP_FPM_EXTENSIONS=   (shared extensions PHP-FPM loads with -d extension=, e.g. "pdo pdo_sqlite")
#   WORKERS=4 CONNECTIONS=64 THREADS=2 DURATION=20s WARMUP=5s ROUNDS=5 SESSIONS=256
#   ROUTES='/ /db?page=3 /session'   (any route of app/src/Controller/BenchController.php)
#   SERVER_CPUS=0-3 CLIENT_CPUS=4-5   (taskset lists; server and wrk never share a core)
#   SKELETON=8.2.* PORT=18451 RESULTS=benchmarks/results
#   SYMFONY_RUNTIME_SRC=   (a symfony/runtime checkout, e.g. src/Symfony/Component/Runtime of a
#                           symfony/symfony branch: it replaces vendor/symfony/runtime for every
#                           runtime, and adds "pam-runner", `pam start public/index.php`)
#   PAM_RUNNER_BIN=$PAM_BIN   (the pam that runs pam-runner)
#   LOAD_MAX=   (e.g. 12: a server run whose 1-minute load average is above it when the
#               server starts or after it stops is kept in the CSV as kept=no, left out of
#               the tables and run again, up to LOAD_RETRIES=5 times; before each attempt the
#               script waits up to LOAD_WAIT=600 seconds for the load to come down)
#
# Rounds go runtime after runtime (A B C, A B C, ...) so that a slow moment of
# the machine does not land on one runtime only; the tables show the median.
#
# Before timing, the script reads the PHP settings of a live worker of each
# runtime (the app's /settings route: OPcache, JIT, timestamp checks, PHP
# version), writes them to the .env file and stops if the OPcache and JIT
# settings differ between runtimes.
set -euo pipefail

bench=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
package=$(dirname "$bench")

PAM_BIN=${PAM_BIN:-pam}
FRANKENPHP_BIN=${FRANKENPHP_BIN:-}
PHP_FPM_BIN=${PHP_FPM_BIN:-}
NGINX_BIN=${NGINX_BIN:-}
WRK_BIN=${WRK_BIN:-wrk}
PHP_BIN=${PHP_BIN:-php}
PAM_RUNNER_BIN=${PAM_RUNNER_BIN:-$PAM_BIN}
SYMFONY_RUNTIME_SRC=${SYMFONY_RUNTIME_SRC:-}
SKELETON=${SKELETON:-8.2.*}
WORKERS=${WORKERS:-4}
CONNECTIONS=${CONNECTIONS:-64}
THREADS=${THREADS:-2}
DURATION=${DURATION:-20s}
WARMUP=${WARMUP:-5s}
ROUNDS=${ROUNDS:-5}
SESSIONS=${SESSIONS:-256}
PHP_FPM_EXTENSIONS=${PHP_FPM_EXTENSIONS:-}
ROUTES=${ROUTES:-/ /db?page=3 /session}
LOAD_MAX=${LOAD_MAX:-}
LOAD_RETRIES=${LOAD_RETRIES:-5}
LOAD_WAIT=${LOAD_WAIT:-600}
SERVER_CPUS=${SERVER_CPUS:-0-3}
CLIENT_CPUS=${CLIENT_CPUS:-4-5}
PORT=${PORT:-18451}
RESULTS=${RESULTS:-$bench/results}

read -ra routes <<< "$ROUTES"
work=$(mktemp -d)
server=

stop_server() {
    [ -n "$server" ] || return 0
    kill -TERM "$server" 2>/dev/null || true
    wait "$server" 2>/dev/null || true
    server=
    # nginx and PHP-FPM run as two trees
    if [ -f "$work/run/fpm.pid" ]; then
        kill -TERM "$(cat "$work/run/fpm.pid")" 2>/dev/null || true
        wait "$(cat "$work/run/fpm.pid")" 2>/dev/null || true
        rm -f "$work/run/fpm.pid"
    fi
    for _ in $(seq 1 100); do
        port_busy || return 0
        sleep 0.1
    done
    echo "run.sh: port $PORT still in use after stopping the server" >&2
    exit 1
}
cleanup() { stop_server; rm -rf "$work"; }
trap cleanup EXIT
# a signal (Ctrl-C, a timeout) exits through the EXIT trap too, so no server or wrk is left behind
trap 'exit 130' INT TERM

port_busy() { ss -Htln "sport = :$PORT" | grep -q .; }

# every process under a PID, the PID included
tree() {
    local pid=$1 child
    echo "$pid"
    # shellcheck disable=SC2013 # one PID per word
    for child in $(cat /proc/"$pid"/task/*/children 2>/dev/null); do
        tree "$child"
    done
}

# proportional set size of whole process trees, in MiB (shared pages counted once)
pss_mib() {
    local pid total=0 kib
    for pid in $(for root in "$@"; do tree "$root"; done | sort -u); do
        kib=$(awk '/^Pss:/ {print $2}' /proc/"$pid"/smaps_rollup 2>/dev/null || true)
        total=$((total + ${kib:-0}))
    done
    awk -v k="$total" 'BEGIN {printf "%.1f", k / 1024}'
}

render() { # template output
    sed -e "s#@RUN@#$work/run#g" -e "s#@APP@#$work/app#g" -e "s#@PORT@#$PORT#g" \
        -e "s#@WORKERS@#$WORKERS#g" -e "s#@NGINX_WORKERS@#$(( (WORKERS + 1) / 2 ))#g" "$1" > "$2"
}

wait_ready() {
    for _ in $(seq 1 200); do
        if curl -fs -o /dev/null "http://127.0.0.1:$PORT/"; then
            return 0
        fi
        kill -0 "$server" 2>/dev/null || { echo "run.sh: the $1 server exited; log:" >&2; cat "$work/run/$1.log" >&2; exit 1; }
        sleep 0.1
    done
    echo "run.sh: the $1 server did not answer in 20 s" >&2
    exit 1
}

start_pam() {
    (cd "$work/app" && PAM_BINARY="$PAM_BIN" exec taskset -c "$SERVER_CPUS" "$PAM_BIN" vendor/bin/pam-symfony start \
        --workers "$WORKERS" --port "$PORT") > "$work/run/pam.log" 2>&1 &
    server=$!
}

# symfony/runtime's own runner for PAM (PAM_WORKER, set by pam start), with the
# front controller as it is: no package of PAM's in the request path
start_pam-runner() {
    (cd "$work/app" && exec taskset -c "$SERVER_CPUS" "$PAM_RUNNER_BIN" start public/index.php \
        --workers "$WORKERS" --listen "127.0.0.1:$PORT") > "$work/run/pam-runner.log" 2>&1 &
    server=$!
}

start_frankenphp() {
    render "$bench/conf/Caddyfile" "$work/run/Caddyfile"
    (cd "$work/app" && exec taskset -c "$SERVER_CPUS" "$FRANKENPHP_BIN" run \
        --config "$work/run/Caddyfile" --adapter caddyfile) > "$work/run/frankenphp.log" 2>&1 &
    server=$!
}

start_fpm() {
    render "$bench/conf/php-fpm.conf" "$work/run/php-fpm.conf"
    render "$bench/conf/nginx.conf" "$work/run/nginx.conf"
    local ext args=()
    for ext in $PHP_FPM_EXTENSIONS; do args+=(-d "extension=$ext"); done
    taskset -c "$SERVER_CPUS" "$PHP_FPM_BIN" --nodaemonize --fpm-config "$work/run/php-fpm.conf" \
        -c "$bench/conf/php.ini" "${args[@]}" > "$work/run/fpm.log" 2>&1 &
    echo $! > "$work/run/fpm.pid"
    for _ in $(seq 1 100); do [ -S "$work/run/php-fpm.sock" ] && break; sleep 0.1; done
    taskset -c "$SERVER_CPUS" "$NGINX_BIN" -c "$work/run/nginx.conf" -p "$work/run" > "$work/run/fpm-nginx.log" 2>&1 &
    server=$!
}

for bin in PAM_BIN PAM_RUNNER_BIN FRANKENPHP_BIN PHP_FPM_BIN NGINX_BIN WRK_BIN PHP_BIN; do
    [ -z "${!bin}" ] || command -v "${!bin}" > /dev/null || {
        echo "run.sh: $bin=${!bin} is not an executable file or command" >&2
        exit 1
    }
done
[ -n "$FRANKENPHP_BIN" ] || echo "run.sh: FRANKENPHP_BIN is not set, FrankenPHP is skipped" >&2
# the /db route reads SQLite through Doctrine, and bin/console seeds the database
"$PHP_BIN" -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' || {
    echo "run.sh: PHP_BIN=$PHP_BIN has no pdo_sqlite, which bin/console needs to seed the database" >&2
    exit 1
}
[ -z "$SYMFONY_RUNTIME_SRC" ] || [ -f "$SYMFONY_RUNTIME_SRC/Runner/PamWorkerRunner.php" ] || {
    echo "run.sh: SYMFONY_RUNTIME_SRC=$SYMFONY_RUNTIME_SRC has no Runner/PamWorkerRunner.php" >&2
    exit 1
}
[ -n "$PHP_FPM_BIN" ] && [ -n "$NGINX_BIN" ] || echo "run.sh: PHP_FPM_BIN and NGINX_BIN are not both set, nginx + PHP-FPM is skipped" >&2

# symfony/skeleton in production mode, with pam-symfony-runtime installed the
# way Composer installs it from Packagist and the benchmark's controller on top
mkdir -p "$work/pam-symfony-runtime" "$work/run" "$work/bodies" "$work/settings" "$RESULTS"
tar -C "$package" --exclude=./vendor --exclude=./.git --exclude=./composer.lock --exclude=./benchmarks/results \
    --exclude=./.phpstan-cache --exclude=./.phpunit.cache --exclude=./.pam-runtime -cf - . | tar -C "$work/pam-symfony-runtime" -xf -
composer create-project --no-interaction --no-progress --quiet symfony/skeleton "$work/app" "$SKELETON"
(
    cd "$work/app"
    composer config repositories.pam-symfony-runtime \
        "{\"type\": \"path\", \"url\": \"$work/pam-symfony-runtime\", \"options\": {\"symlink\": false, \"versions\": {\"pushinbr/pam-symfony-runtime\": \"0.1.0\"}}}"
    composer require --no-interaction --no-progress --quiet pushinbr/pam-symfony-runtime:0.1.0
    # the ORM as an application installs it, with the recipe's config/packages/doctrine.yaml
    composer require --no-interaction --no-progress --quiet doctrine/orm:^3.8 doctrine/doctrine-bundle:^3.4
    cp -R "$bench/app/." .
    # shellcheck disable=SC2016 # %kernel.project_dir% is Symfony's, not the shell's
    if [ -n "$SYMFONY_RUNTIME_SRC" ]; then
        # the same symfony/runtime code for every runtime, before the class map is built
        rm -rf vendor/symfony/runtime
        mkdir vendor/symfony/runtime
        tar -C "$SYMFONY_RUNTIME_SRC" --exclude=./Tests -cf - . | tar -C vendor/symfony/runtime -xf -
    fi
    echo 'DATABASE_URL="sqlite:///%kernel.project_dir%/var/bench.db"' > .env.local
    # what Symfony's deployment guide does: compiled .env, optimized autoloader, warm cache
    composer dump-env prod --quiet
    composer dump-autoload --no-interaction --quiet --no-dev --classmap-authoritative
    "$PHP_BIN" bin/console cache:clear --quiet
    "$PHP_BIN" bin/console app:bench-seed --quiet
)

runtimes=(pam)
[ -z "$SYMFONY_RUNTIME_SRC" ] || runtimes+=(pam-runner)
[ -z "$FRANKENPHP_BIN" ] || runtimes+=(frankenphp)
[ -z "$PHP_FPM_BIN" ] || [ -z "$NGINX_BIN" ] || runtimes+=(fpm)

stamp=$(date -u +%Y%m%dT%H%M%SZ)
csv="$RESULTS/$stamp.csv"
echo "round,runtime,route,rps,p50_ms,p99_ms,errors,pss_mib,processes,load1,load1_end,kept" > "$csv"

{
    echo "date: $(date -u +%FT%TZ)"
    echo "cpu: $(sed -n 's/^model name\s*: //p' /proc/cpuinfo | head -1), $(nproc) threads"
    echo "kernel: $(uname -r)"
    echo "load before: $(cut -d' ' -f1-3 /proc/loadavg)"
    echo "load limit per server run: ${LOAD_MAX:-none}${LOAD_MAX:+ (start and end, up to $LOAD_RETRIES attempts)}"
    echo "server cpus: $SERVER_CPUS, wrk cpus: $CLIENT_CPUS"
    echo "workers: $WORKERS, wrk: -t$THREADS -c$CONNECTIONS -d$DURATION, warmup $WARMUP, rounds $ROUNDS"
    echo "pam: $("$PAM_BIN" --version)"
    [ -z "$SYMFONY_RUNTIME_SRC" ] || echo "pam-runner: $("$PAM_RUNNER_BIN" --version)"
    [ -z "$SYMFONY_RUNTIME_SRC" ] || echo "symfony/runtime replaced by: $(git -C "$SYMFONY_RUNTIME_SRC" log -1 --format='%H %s' 2>/dev/null || echo "$SYMFONY_RUNTIME_SRC")"
    [ -z "$FRANKENPHP_BIN" ] || echo "frankenphp: $("$FRANKENPHP_BIN" version), sha256 $(sha256sum "$(command -v "$FRANKENPHP_BIN")" | cut -d' ' -f1)"
    [ -z "$PHP_FPM_BIN" ] || echo "php-fpm: $("$PHP_FPM_BIN" -v | head -1), extensions loaded with -d: ${PHP_FPM_EXTENSIONS:-none}"
    [ -z "$NGINX_BIN" ] || echo "nginx: $("$NGINX_BIN" -v 2>&1)"
    echo "wrk: $("$WRK_BIN" -v 2>&1 | head -1)"
    echo "doctrine: orm $(cd "$work/app" && composer show doctrine/orm | sed -n 's/^versions : \* //p'), dbal $(cd "$work/app" && composer show doctrine/dbal | sed -n 's/^versions : \* //p'), doctrine-bundle $(cd "$work/app" && composer show doctrine/doctrine-bundle | sed -n 's/^versions : \* //p')"
    echo "symfony: http-kernel $(cd "$work/app" && composer show symfony/http-kernel | sed -n 's/^versions : \* //p'), runtime $(cd "$work/app" && composer show symfony/runtime | sed -n 's/^versions : \* //p')"
} | tee "$RESULTS/$stamp.env"

# what a live worker of the runtime runs with; the OPcache and JIT part must be
# the same for every runtime, or the numbers compare different PHP setups
record_settings() {
    local file="$work/settings/$1.json"
    curl -fs -o "$file" "http://127.0.0.1:$PORT/settings" || {
        echo "run.sh: $1 did not answer /settings" >&2
        exit 1
    }
    echo "settings $1: $(cat "$file")" >> "$RESULTS/$stamp.env"
    # the runner symfony/runtime picked must be the one the runtime is named for
    local runner want
    runner=$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["runner"])' "$file")
    case $1 in
        pam) want=Runner ;;
        pam-runner) want=PamWorkerRunner ;;
        frankenphp) want=FrankenPhpWorkerRunner ;;
        fpm) want=none ;;
    esac
    [ "$runner" = "$want" ] || { echo "run.sh: $1 serves with the runner '$runner', expected '$want'" >&2; exit 1; }
    python3 - "$work/settings/${runtimes[0]}.json" "$file" <<'PY' || exit 1
import json, sys
keys = ["opcache", "jit", "jit_on", "jit_buffer_size", "validate_timestamps", "memory_limit", "realpath_cache_size"]
a, b = (json.load(open(f)) for f in sys.argv[1:3])
if not b["opcache"] or not b["jit_on"]:
    sys.exit(f"run.sh: {sys.argv[2]}: OPcache or the JIT is off: {b}")
diff = {k: (a[k], b[k]) for k in keys if a[k] != b[k]}
if diff:
    sys.exit(f"run.sh: PHP settings differ from the first runtime's (first, this one): {diff}")
PY
}

# opens SESSIONS sessions on the running server and keeps their cookies for
# conf/sessions.lua; a second request with one of them must find the session
open_sessions() {
    local _ cookie
    : > "$work/run/cookies"
    for _ in $(seq 1 "$SESSIONS"); do
        cookie=$(curl -fsS -D - -o /dev/null "http://127.0.0.1:$PORT/session" | tr -d '\r' \
            | sed -n 's/^[Ss]et-[Cc]ookie: \([^;]*\).*/\1/p' | head -1)
        [ -n "$cookie" ] || { echo "run.sh: $1 answered /session without a session cookie" >&2; exit 1; }
        echo "$cookie" >> "$work/run/cookies"
    done
    [ "$(sort -u "$work/run/cookies" | wc -l)" = "$SESSIONS" ] || {
        echo "run.sh: $1 handed out the same session cookie twice" >&2
        exit 1
    }
    [ "$(curl -fsS -H "Cookie: $(tail -1 "$work/run/cookies")" "http://127.0.0.1:$PORT/session")" = '{"user":"bench","returning":true}' ] || {
        echo "run.sh: $1 did not find the session of its own cookie" >&2
        exit 1
    }
}

# wrk's --latency figure, in milliseconds
to_ms() {
    awk -v v="$1" 'BEGIN {
        n = v + 0; u = v; sub(/^[0-9.]+/, "", u)
        if (u == "us") n /= 1000; else if (u == "s") n *= 1000; else if (u == "m") n *= 60000
        printf "%.2f", n
    }'
}

# read by conf/sessions.lua inside wrk
export BENCH_COOKIES="$work/run/cookies" BENCH_THREADS="$THREADS"

# true when LOAD_MAX is set and the 1-minute load average is above it
over_load() {
    [ -n "$LOAD_MAX" ] && awk -v l="$1" -v m="$LOAD_MAX" 'BEGIN { exit !(l > m) }'
}

for round in $(seq 1 "$ROUNDS"); do
    for runtime in "${runtimes[@]}"; do
      for attempt in $(seq 1 "$LOAD_RETRIES"); do
        port_busy && { echo "run.sh: port $PORT is taken before $runtime starts" >&2; exit 1; }
        for _ in $(seq 1 $((LOAD_WAIT / 10))); do
            over_load "$(cut -d' ' -f1 /proc/loadavg)" || break
            sleep 10
        done
        load=$(cut -d' ' -f1 /proc/loadavg)
        run_rows=()
        "start_$runtime"
        wait_ready "$runtime"
        # the long-running modes boot the kernel once per worker; PHP-FPM boots it per request
        mode=$(curl -fsS "http://127.0.0.1:$PORT/mode")
        expected='web=1&worker=1'
        [ "$runtime" != fpm ] || expected=
        [ "$mode" = "$expected" ] || { echo "run.sh: $runtime serves in mode '$mode', expected '$expected'" >&2; exit 1; }
        pids=("$server")
        [ "$runtime" != fpm ] || pids+=("$(cat "$work/run/fpm.pid")")
        [ "$round" != 1 ] || record_settings "$runtime"
        [[ " ${routes[*]} " != *" /session "* ]] || open_sessions "$runtime"

        for route in "${routes[@]}"; do
            url="http://127.0.0.1:$PORT$route"
            # a misrouted server answers fast too: check the answer before timing it
            # /session is timed with the sessions open_sessions opened, so it is checked with one of them
            cookie=()
            [ "$route" != /session ] || cookie=(-H "Cookie: $(head -1 "$work/run/cookies")")
            check=$(curl -s "${cookie[@]}" -o "$work/run/body" -w '%{http_code} %{content_type}' "$url")
            if [[ "$check" != "200 application/json"* ]] || ! grep -q '"' "$work/run/body"; then
                echo "run.sh: $runtime answered $route with '$check': $(head -c 300 "$work/run/body")" >&2
                exit 1
            fi
            # every runtime must answer the same bytes, or the numbers compare different work
            body="$work/bodies/$(printf '%s' "$route" | md5sum | cut -c1-16)"
            if [ ! -f "$body" ]; then
                cp "$work/run/body" "$body"
            elif ! cmp -s "$body" "$work/run/body"; then
                echo "run.sh: $runtime answered $route with another body than ${runtimes[0]}: $(head -c 300 "$work/run/body")" >&2
                exit 1
            fi
            script=()
            [ "$route" != /session ] || script=(-s "$bench/conf/sessions.lua")
            taskset -c "$CLIENT_CPUS" "$WRK_BIN" -t"$THREADS" -c"$CONNECTIONS" -d"$WARMUP" "${script[@]}" "$url" > /dev/null
            out=$(taskset -c "$CLIENT_CPUS" "$WRK_BIN" -t"$THREADS" -c"$CONNECTIONS" -d"$DURATION" --latency "${script[@]}" "$url")
            rps=$(awk '/^Requests\/sec:/ {print $2}' <<< "$out")
            p50=$(to_ms "$(awk '$1 == "50%" {print $2}' <<< "$out")")
            p99=$(to_ms "$(awk '$1 == "99%" {print $2}' <<< "$out")")
            errors=$(awk '/Non-2xx|Socket errors/ {s = s $0 "; "} END {print s}' <<< "$out" | tr ',' ' ')
            pss=$(pss_mib "${pids[@]}")
            procs=$(for root in "${pids[@]}"; do tree "$root"; done | sort -u | wc -l)
            run_rows+=("$round,$runtime,\"$route\",$rps,$p50,$p99,${errors:-0},$pss,$procs,$load")
            echo "${run_rows[-1]}"
        done
        stop_server
        load_end=$(cut -d' ' -f1 /proc/loadavg)
        kept=yes
        ! over_load "$load" && ! over_load "$load_end" || kept=no
        for row in "${run_rows[@]}"; do echo "$row,$load_end,$kept" >> "$csv"; done
        echo "round $round, $runtime, attempt $attempt: load $load at start, $load_end at end, kept=$kept" | tee -a "$RESULTS/$stamp.env"
        [ "$kept" = no ] || break
        [ "$attempt" != "$LOAD_RETRIES" ] || { echo "run.sh: $runtime, round $round: load above $LOAD_MAX in $LOAD_RETRIES attempts" >&2; exit 1; }
      done
    done
done

echo
echo "medians of $ROUNDS rounds ($csv)"
python3 - "$csv" "$WORKERS" <<'PY'
import csv, statistics, sys
workers = int(sys.argv[2])
# server runs the load limit threw out stay in the CSV (kept=no) but not in the tables
rows = [r for r in csv.DictReader(open(sys.argv[1])) if r.get("kept", "yes") != "no"]
cells = {}
for r in rows:
    cells.setdefault((r["route"], r["runtime"]), []).append(r)
print("| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | per worker MiB | processes | errors |")
print("|---|---|---:|---:|---:|---:|---:|---:|---:|---|")
for (route, runtime), rs in cells.items():
    med = lambda k: statistics.median(float(x[k]) for x in rs)
    rps = [float(x["rps"]) for x in rs]
    errors = sorted({x["errors"] for x in rs} - {"0"})
    print(f"| `{route}` | {runtime} | {med('rps'):,.0f} | {min(rps):,.0f}–{max(rps):,.0f} | {med('p50_ms'):.2f} | {med('p99_ms'):.2f} | {med('pss_mib'):.1f} | {med('pss_mib') / workers:.1f} | {rs[0]['processes']} | {'; '.join(errors) or 'none'} |")

# req/s of one runtime over another's in the same round: the machine's slow
# moments hit both sides of a ratio
runtimes = list(dict.fromkeys(r["runtime"] for r in rows))
routes = list(dict.fromkeys(r["route"] for r in rows))
rps = {(r["round"], r["runtime"], r["route"]): float(r["rps"]) for r in rows}
rounds = list(dict.fromkeys(r["round"] for r in rows))
pairs = [(a, b) for i, a in enumerate(runtimes) for b in runtimes[i + 1:]]
if pairs:
    print()
    print("| Route | Ratio of req/s | per round | median |")
    print("|---|---|---|---:|")
    for route in routes:
        for a, b in pairs:
            ratios = [rps[(n, a, route)] / rps[(n, b, route)] for n in rounds if (n, a, route) in rps and (n, b, route) in rps]
            if ratios:
                print(f"| `{route}` | {a} ÷ {b} | {', '.join(f'{x:.2f}×' for x in ratios)} | {statistics.median(ratios):.2f}× |")

# the load average of the machine when each server started and after it stopped, round by round
print()
print("| Runtime | load average (1 min) at start → after stop, per round |")
print("|---|---|")
for runtime in runtimes:
    loads = {}
    for r in rows:
        if r["runtime"] == runtime:
            loads.setdefault(r["round"], f'{r["load1"]} → {r["load1_end"]}' if r.get("load1_end") else r["load1"])
    print(f"| {runtime} | {', '.join(loads.values())} |")
PY

echo
echo "PHP settings read from a live worker of each runtime"
python3 - "$work/settings" "${runtimes[@]}" <<'PY'
import json, os, sys
keys = ["php", "sapi", "runner", "opcache", "jit", "jit_on", "jit_buffer_size", "validate_timestamps", "memory_limit", "realpath_cache_size", "extensions"]
data = {r: json.load(open(os.path.join(sys.argv[1], r + ".json"))) for r in sys.argv[2:]}
print("| Setting | " + " | ".join(data) + " |")
print("|---|" + "---|" * len(data))
for k in keys:
    print(f"| `{k}` | " + " | ".join(str(d[k]).lower() if isinstance(d[k], bool) else str(d[k]) for d in data.values()) + " |")
versions = {d["php"] for d in data.values()}
if len(versions) > 1:
    print()
    print("The runtimes run different PHP versions: " + ", ".join(f"{r} {d['php']}" for r, d in data.items()) + ".")
PY
