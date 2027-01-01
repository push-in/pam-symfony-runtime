# Benchmark

`run.sh` serves one Symfony application with each runtime below and loads every route with [wrk](https://github.com/wg/wrk). The application is `symfony/skeleton` (8.2) in production mode, deployed the way Symfony's deployment guide says (`composer dump-env prod`, an authoritative class map, a warm cache), with the controller in [`app/`](app) on top, and Doctrine ORM (`doctrine/orm` and `doctrine/doctrine-bundle`, with the bundle's recipe) on SQLite.

The routes, each answering JSON:

| Route | What one request does |
|---|---|
| `/` | returns `{"hello":"world"}`: the floor of what a Symfony route costs |
| `/db?page=3` | reads a page of 20 rows from a SQLite table of 1,000 through a Doctrine ORM repository (`findBy`) and encodes them |
| `/session` | reads and writes the visitor's session (Symfony's `NativeFileSessionHandler` in `var/sessions`) |

`ROUTES` picks others: `/users/42?fields=name,email` (route and query parameters, a header) and `/posts?page=3` (50 records built in PHP) are the routes of the runs before 28 December.

| Runtime | How the app runs |
|---|---|
| pam-symfony-runtime | `pam vendor/bin/pam-symfony start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | worker mode with `public/index.php` as the worker script, 4 workers and 4 threads, inside `php_server` with `match *` and the file server off ([`conf/Caddyfile`](conf/Caddyfile)), so every request goes straight to the worker without a file lookup, as in the worker example of FrankenPHP's [performance docs](https://frankenphp.dev/docs/performance/). `symfony/runtime` picks its own `FrankenPhpWorkerRunner`, with its defaults: the kernel is not reset between requests, and the worker script restarts every 500 requests (`FRANKENPHP_LOOP_MAX`) |
| nginx + PHP-FPM | `public/index.php`, `pm = static` with 4 children over a Unix socket ([`conf/`](conf)), PHP 8.5 built from php.net, with `pdo` and `pdo_sqlite` loaded as shared extensions (`PHP_FPM_EXTENSIONS`) |
| pam-runner (optional) | `pam start public/index.php --workers 4 --listen 127.0.0.1:PORT` with the front controller unchanged, served by `symfony/runtime`'s own `PamWorkerRunner` from a `symfony/runtime` checkout (`SYMFONY_RUNTIME_SRC`): no package of PAM's in the request path |

All of them run the same `vendor/` and the same compiled container. With `SYMFONY_RUNTIME_SRC`, the checkout replaces `vendor/symfony/runtime` before the class map is built, for every runtime: FrankenPHP then runs that checkout's `FrankenPhpWorkerRunner` too, and `PAM_RUNNER_BIN` picks the `pam` binary of pam-runner (`PAM_BIN` by default). Before timing, the script asks each runtime for `APP_RUNTIME_MODE` (`/mode`): the worker modes must answer `web=1&worker=1`, PHP-FPM nothing.

PHP-FPM and FrankenPHP get the PHP settings a `pam start` worker runs with ([`conf/php.ini`](conf/php.ini), and `php_ini` in the Caddyfile): OPcache with the tracing JIT and no timestamp checks, as `pam start` sets for its workers.

The PHP-FPM build carries only 22 extensions. PAM's PHP loads 56 (`intl`, `gd`, `curl`, PDO drivers and so on), so its memory figure includes extensions this app never uses.

The SQLite database is created and filled once, before any server starts (`bin/console app:bench-seed`), and every runtime reads the same file.

## Method

- The server runs on CPUs `0-3` and wrk on `4-5` (`taskset`), so they never share a core.
- Before timing `/session`, the script opens `SESSIONS` sessions (256) on the running server, checks that every cookie is different and that a second request with one of them finds its session. wrk then sends those cookies ([`conf/sessions.lua`](conf/sessions.lua)): each of its threads goes round its own share of them, so every timed request reads and writes an existing session, and two requests rarely wait for the same session's lock.
- Each route gets 5 s of warm-up, then `wrk -t2 -c64 -d20s --latency`.
- Before timing a route, the script checks that it answers `200` with `application/json`, and the same bytes as the first runtime. A misrouted server answers fast too.
- Before timing, the script reads the PHP settings of a live worker of each runtime from the app's `/settings` route, which is never timed (PHP version, SAPI, the `symfony/runtime` runner serving the worker, OPcache, JIT mode and buffer, timestamp checks, `memory_limit`, `realpath_cache_size`, number of extensions). It stops if the runner is not the one the runtime is named for (`Runner` for pam-symfony-runtime, `PamWorkerRunner`, `FrankenPhpWorkerRunner`, none under PHP-FPM). It writes them to the run's `.env` file, prints them as a table and stops if the OPcache and JIT settings of a runtime differ from the first one's.
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once. The "per worker" column divides it by the number of workers; it includes what the server runs besides the workers (PAM's master and front, nginx and the FPM master), and FrankenPHP is one process whose 4 workers are threads.
- The load average of the machine (1 minute) is read when each server starts and after it stops, and kept in the CSV (`load1`, `load1_end`) and in a table of its own. With `LOAD_MAX` set (for example `LOAD_MAX=12` on a 12-thread machine), a server run with either figure above it is kept in the CSV as `kept=no`, left out of the tables and run again, up to `LOAD_RETRIES` times.
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The first table shows the median of the rounds (`ROUNDS`, 5 by default); the second, each round's ratio of requests per second between two runtimes.

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm PHP_FPM_EXTENSIONS="pdo pdo_sqlite" NGINX_BIN=/path/to/nginx \
    FRANKENPHP_BIN=/path/to/frankenphp benchmarks/run.sh
```

Add `SYMFONY_RUNTIME_SRC=/path/to/symfony/src/Symfony/Component/Runtime` (and `PAM_RUNNER_BIN` if that runner needs another `pam`) for pam-runner.

`PHP_BIN` (default `php`) runs `bin/console` to warm the cache and seed the database, so it needs `pdo_sqlite`. A runtime whose binary is not set is skipped, with a line saying so; a binary that is set but cannot be run stops the script. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 28 December 2026 ([raw CSV](results/20261228T224644Z.csv), [machine details and settings](results/20261228T224644Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9, sha256 `241f2c59…16b7`), PHP-FPM 8.5.14, nginx 1.30.9, Symfony 8.2 (`http-kernel` 8.2.2, `runtime` 8.2.1), Doctrine ORM 3.8.0 (DBAL 4.6.0, DoctrineBundle 3.4.2), 4 workers, 5 rounds. The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average went from 4 to 22 during the run (table below). Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | per worker MiB | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 23,325 | 21,481–24,604 | 2.32 | 8.86 | 62.0 | 15.5 | 6 | none |
| `/db?page=3` | pam | 6,901 | 6,265–7,273 | 8.38 | 20.02 | 73.6 | 18.4 | 6 | none |
| `/session` | pam | 6,406 | 5,261–7,497 | 8.10 | 26.68 | 74.0 | 18.5 | 6 | none |
| `/` | frankenphp | 13,209 | 12,342–13,969 | 4.37 | 15.14 | 149.3 | 37.3 | 1 | none |
| `/db?page=3` | frankenphp | 5,076 | 4,740–5,334 | 11.94 | 26.03 | 158.2 | 39.5 | 1 | none |
| `/session` | frankenphp | 4,598 | 3,686–5,590 | 13.11 | 30.60 | 144.0 | 36.0 | 1 | none |
| `/` | fpm | 2,443 | 2,266–2,768 | 24.00 | 50.02 | 29.1 | 7.3 | 8 | none |
| `/db?page=3` | fpm | 1,217 | 1,082–1,261 | 51.61 | 80.12 | 38.1 | 9.5 | 8 | none |
| `/session` | fpm | 1,790 | 1,423–2,025 | 34.03 | 58.67 | 38.1 | 9.5 | 8 | none |

Requests per second of one runtime over another, in the same round:

| Route | Ratio of req/s | per round | median |
|---|---|---|---:|
| `/` | pam ÷ frankenphp | 1.68×, 1.63×, 1.88×, 1.76×, 1.83× | 1.76× |
| `/` | pam ÷ fpm | 9.55×, 7.76×, 10.47×, 10.84×, 9.02× | 9.55× |
| `/` | frankenphp ÷ fpm | 5.69×, 4.77×, 5.58×, 6.15×, 4.94× | 5.58× |
| `/db?page=3` | pam ÷ frankenphp | 1.29×, 1.38×, 1.36×, 1.39×, 1.27× | 1.36× |
| `/db?page=3` | pam ÷ fpm | 6.21×, 5.19×, 5.48×, 6.73×, 5.15× | 5.48× |
| `/db?page=3` | frankenphp ÷ fpm | 4.80×, 3.76×, 4.03×, 4.85×, 4.05× | 4.05× |
| `/session` | pam ÷ frankenphp | 1.34×, 1.34×, 1.39×, 1.33×, 1.43× | 1.34× |
| `/session` | pam ÷ fpm | 4.03×, 3.47×, 3.71×, 4.27×, 2.94× | 3.71× |
| `/session` | frankenphp ÷ fpm | 3.00×, 2.58×, 2.67×, 3.20×, 2.06× | 2.67× |

Load average of the machine (1 minute) when each server started:

| Runtime | per round |
|---|---|
| pam | 4.17, 18.74, 9.70, 19.69, 12.59 |
| frankenphp | 17.78, 15.15, 12.75, 12.38, 10.47 |
| fpm | 22.40, 13.62, 21.93, 12.18, 21.35 |

PHP settings read from a live worker of each runtime (`/settings`):

| Setting | pam | frankenphp | fpm |
|---|---|---|---|
| `php` | 8.5.14 | 8.6.1 | 8.5.14 |
| `sapi` | embed | frankenphp | fpm-fcgi |
| `opcache` | true | true | true |
| `jit` | tracing | tracing | tracing |
| `jit_on` | true | true | true |
| `jit_buffer_size` | 134217712 | 134217712 | 134217712 |
| `validate_timestamps` | false | false | false |
| `memory_limit` | 128M | 128M | 128M |
| `realpath_cache_size` | 4096K | 4096K | 4096K |
| `extensions` | 56 | 79 | 22 |

- **pam-symfony-runtime and FrankenPHP** both boot the kernel once per worker. Round by round, pam-symfony-runtime served 1.63× to 1.88× the requests per second of FrankenPHP on `/`, 1.27× to 1.39× on `/db` and 1.33× to 1.43× on `/session`. Its median p99 latency was lower on all three routes.
- **The gap narrows as a request does more PHP work**: the ORM query and the session file I/O cost the same in both worker modes, so what the server itself does per request is a smaller share of `/db` and `/session` than of `/`.
- **FrankenPHP and PHP-FPM:** 2.1× to 6.2×, round by round. **pam-symfony-runtime and PHP-FPM:** 2.9× to 10.8×. Booting the kernel once instead of per request is most of the gain for both worker modes; it matters least on `/session`, where PHP-FPM does the same file I/O.
- **Memory:** PHP-FPM uses the least, 29 to 38 MiB for 4 children and nginx, against 62 to 74 MiB for PAM's master, front and 4 workers (part of that is the 34 extra extensions in PAM's PHP, see above) and 144 to 158 MiB for FrankenPHP's single process. With the ORM and the session loaded, PAM grows by about 12 MiB and PHP-FPM by about 9 MiB; FrankenPHP's figure moves between 144 and 158 MiB from route to route.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5.14. OPcache and JIT settings are the same in all three (table above).
- FrankenPHP runs with `symfony/runtime`'s defaults, as an application that follows the Symfony documentation gets them; the Caddyfile puts the worker inside `php_server` with `match *` and the file server off, as in the worker example of FrankenPHP's performance guide ("send all requests directly to the worker"; `match` overrides `try_files`, per its config reference).
- That static build is linked against musl libc. FrankenPHP's own performance guide says PHP is slower with musl and recommends a glibc build for production; this benchmark used the static release binary, so its FrankenPHP figures may be lower than a glibc build would give.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

Run of 26 December 2026 ([`results/20261226T163446Z.csv`](results/20261226T163446Z.csv)), same settings and the routes `/`, `/users/42?fields=name,email` and `/posts?page=3` (50 records built in PHP, no database): pam-symfony-runtime ÷ FrankenPHP was 1.36× to 2.22× round by round, 1.84×, 1.68× and 1.73× on the medians. On why a warm Symfony kernel makes the server's own per-request work a larger share than with CodeIgniter, and what was ruled out by measuring (the 500-request worker restart of `symfony/runtime`'s FrankenPHP runner, Caddy's file lookup), see that run's notes in [this file's history](https://github.com/push-in/pam-symfony-runtime/blob/daf16a6/benchmarks/README.md#results).

Earlier runs, on 24 December: [`results/20261224T170837Z.csv`](results/20261224T170837Z.csv) had the same settings but the worker in the global `frankenphp` block and `php_server { file_server off; try_files index.php }`, which still opens the script file on every request; pam-symfony-runtime ÷ FrankenPHP was 1.75× to 2.1× on the medians of the ratios, against 1.68× to 1.84× with `match *` here (FrankenPHP's median on `/`: 9,859 then, 12,876 now; the runs had different background load, load average 16 against 13.4). [`results/20261224T164317Z.csv`](results/20261224T164317Z.csv) had Caddy's plain `php_server` with its file server; pam-symfony-runtime ÷ FrankenPHP was 2.1× to 2.8× there. [`results/20261224T144008Z.csv`](results/20261224T144008Z.csv) (plain `php_server`, no `/settings` check) gave 1.85× to 2.35×.
