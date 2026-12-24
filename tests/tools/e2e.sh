#!/usr/bin/env bash
# End to end: a fresh Symfony application (skeleton, Doctrine ORM on SQLite,
# security, sessions) with pam-symfony-runtime, served by `pam start` over HTTP.
#
#   tests/tools/e2e.sh [symfony/skeleton constraint]
#
# PAM_SYMFONY_E2E_SYMLINK=1 installs this checkout through a symlinked path
# repository instead of a copy (needs composer install in the checkout).
#
# Needs php (with pdo_sqlite), composer and curl on the PATH, and pam on the
# PATH or PAM_BINARY. The console runs on php: under `pam`, Composer is loaded
# before the script and vendor/autoload_runtime.php returns at once.
set -euo pipefail

package=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
skeleton=${1:-^8.2}
port=${PAM_SYMFONY_E2E_PORT:-18441}
pam=${PAM_BINARY:-$(command -v pam || true)}
[ -n "$pam" ] || { echo "e2e: put pam on the PATH or set PAM_BINARY" >&2; exit 1; }
work=$(mktemp -d)
app="$work/app"
server=

cleanup() {
    if [ -n "$server" ] && kill -0 "$server" 2>/dev/null; then
        kill -TERM "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    if [ -n "${PAM_SYMFONY_E2E_KEEP:-}" ]; then echo "e2e: keeping $work" >&2; else rm -rf "$work"; fi
}
trap cleanup EXIT

fail() {
    echo "e2e: $*" >&2
    [ -f "$work/server.log" ] && sed 's/^/server: /' "$work/server.log" >&2
    exit 1
}

# the package as Composer installs it from Packagist: without its own vendor/
mkdir "$work/pam-symfony-runtime"
tar -C "$package" --exclude=./vendor --exclude=./.git --exclude=./composer.lock \
    --exclude=./.phpstan-cache --exclude=./.phpunit.cache --exclude=./.pam-runtime -cf - . | tar -C "$work/pam-symfony-runtime" -xf -

composer create-project --no-interaction --no-progress --quiet symfony/skeleton "$app" "$skeleton"
cd "$app"
if [ -n "${PAM_SYMFONY_E2E_SYMLINK:-}" ]; then
    # a path repository symlinked to a checkout with its own vendor/, as when
    # developing the package: PAM then preloads the package's autoloader
    composer config repositories.pam-symfony-runtime "{\"type\": \"path\", \"url\": \"$package\", \"options\": {\"symlink\": true}}"
else
    composer config repositories.pam-symfony-runtime "{\"type\": \"path\", \"url\": \"$work/pam-symfony-runtime\", \"options\": {\"symlink\": false}}"
fi
composer config extra.symfony.allow-contrib false
composer require --no-interaction --no-progress --quiet \
    'pushinbr/pam-symfony-runtime:*@dev' symfony/orm-pack symfony/security-bundle symfony/mime

cp -R "$package/tests/e2e/src/." src/
cp "$package/tests/e2e/config/packages/security.yaml" "$package/tests/e2e/config/packages/session.yaml" \
    "$package/tests/e2e/config/packages/proxy.yaml" config/packages/
cat > .env.local <<'ENV'
APP_ENV=prod
APP_DEBUG=0
DATABASE_URL="sqlite:///%kernel.project_dir%/var/data.db"
ENV
php bin/console cache:clear --quiet
php bin/console doctrine:schema:create --quiet

vendor/bin/pam-symfony start --workers 2 --port "$port" > "$work/server.log" 2>&1 &
server=$!

base="http://127.0.0.1:$port"
for _ in $(seq 1 100); do
    curl -fsS -o /dev/null "$base/notes" 2>/dev/null && break
    kill -0 "$server" 2>/dev/null || fail "pam-symfony exited before serving"
    sleep 0.1
done

expect() { # name expected actual
    [ "$2" = "$3" ] || fail "$1: expected $2, got $3"
    echo "ok: $1"
}

expect 'Doctrine insert' '{"count":1}' "$(curl -fsS -X POST --data first "$base/notes")"
expect 'unique violation answers 409' '409 {"error":"duplicate","open":false}' \
    "$(curl -sS -o "$work/body" -w '%{http_code}' -X POST --data first "$base/notes") $(cat "$work/body")"
# every worker: none may keep a closed entity manager or a managed entity
for i in 1 2 3 4; do
    expect "entity manager reset ($i)" '{"count":1,"open":true,"managed":0}' "$(curl -fsS "$base/notes")"
done

# the security token of one request must not reach the next on the same worker
for i in $(seq 1 20); do
    expect "basic auth ($i)" 'ada' "$(curl -fsS -u ada:secret "$base/whoami" | sed -E 's/.*"user":"?([a-z]+|null)"?.*/\1/')"
    expect "anonymous after ada ($i)" 'null' "$(curl -fsS "$base/whoami" | sed -E 's/.*"user":"?([a-z]+|null)"?.*/\1/')"
done

jar="$work/cookies"
expect 'session write' '{"value":"pam"}' "$(curl -fsS -c "$jar" "$base/session/pam")"
expect 'session read with its cookie' '{"value":"pam"}' "$(curl -fsS -b "$jar" "$base/session")"
expect 'no session without the cookie' '{"value":null}' "$(curl -fsS "$base/session")"

# cookie_secure: auto. Behind TLS the cookie is Secure; a plain HTTP request on
# the same worker afterwards must not inherit it (the ini setting survives)
secure_flags() {
    for i in 1 2 3 4; do
        curl -fsS -D - -o /dev/null -H 'X-Forwarded-Proto: https' "$base/session/tls" | grep -ci '^set-cookie:.*; secure' || true
        curl -fsS -D - -o /dev/null "$base/session/plain" | grep -ci '^set-cookie:.*; secure' || true
    done | tr -d '\n'
}
expect 'session cookie Secure only behind TLS (2 workers)' '10101010' "$(secure_flags)"

head -c 300000 /dev/urandom > "$work/upload.bin"
sum=$(sha1sum "$work/upload.bin" | cut -d' ' -f1)
expect 'upload' "{\"valid\":true,\"name\":\"upload.bin\",\"sha1\":\"$sum\"}" "$(curl -fsS -F "file=@$work/upload.bin" "$base/upload")"

expect 'streamed response' "$(printf 'line 1\nline 2\nline 3')" "$(curl -fsS "$base/stream")"
curl -fsS -D "$work/headers" -o /dev/null "$base/stream"
grep -qi '^transfer-encoding: chunked' "$work/headers" || fail 'streamed response is not chunked'
echo 'ok: streamed response is chunked'

# the Response arrives whole. What the controller echoed before the wait comes
# first, as without a wait, since PAM 2.2.43 keeps a request's output buffers
# across its waits; older PAM drops it with the buffer it takes away
pam_version=$("$pam" --version | sed -n 's/^pam \([0-9][0-9.]*\).*/\1/p')
if [ "$(printf '%s\n' 2.2.43 "$pam_version" | sort -V | head -n1)" = 2.2.43 ]; then
    expect 'a controller waiting on Pam\Async' 'echoed {"waited":true}' "$(curl -fsS "$base/async")"
else
    expect 'a controller waiting on Pam\Async' '{"waited":true}' "$(curl -fsS "$base/async")"
fi

expect 'exception answers 500' '500' "$(curl -sS -o "$work/body" -w '%{http_code}' "$base/boom")"
grep -q 'boom' "$work/body" && fail 'the exception message reached the client in prod'
expect 'unknown route answers 404' '404' "$(curl -sS -o /dev/null -w '%{http_code}' "$base/missing")"
expect 'HEAD has no body' '0' "$(curl -sS -I "$base/notes" -o /dev/null -w '%{size_download}')"
expect 'still serving after errors' '{"count":1,"open":true,"managed":0}' "$(curl -fsS "$base/notes")"

grep -q 'Uncaught PHP Exception RuntimeException: "boom"' "$work/server.log" || fail 'the exception was not logged'
grep -q 'echoed' "$work/server.log" && fail "output echoed before a Pam\\Async wait reached the worker's stdout"
echo 'ok: nothing echoed reached the worker output'
echo "e2e: all checks passed (symfony/http-kernel $(composer show symfony/http-kernel | sed -n 's/^versions : \* //p'), $("$pam" --version))"
