# Benchmark

`run.sh` serves one Symfony application with each runtime below and loads every route with [wrk](https://github.com/wg/wrk). The application is `symfony/skeleton` (8.2) in production mode, deployed the way Symfony's deployment guide says (`composer dump-env prod`, an authoritative class map, a warm cache), with the controller in [`app/`](app) on top.

| Runtime | How the app runs |
|---|---|
| pam-symfony-runtime | `pam vendor/bin/pam-symfony start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | worker mode with `public/index.php` as the worker script, 4 workers and 4 threads ([`conf/Caddyfile`](conf/Caddyfile)). `symfony/runtime` picks its own `FrankenPhpWorkerRunner`, with its defaults: the kernel is not reset between requests, and the worker script restarts every 500 requests (`FRANKENPHP_LOOP_MAX`) |
| nginx + PHP-FPM | `public/index.php`, `pm = static` with 4 children over a Unix socket ([`conf/`](conf)), PHP 8.5 built from php.net |

All of them run the same `vendor/` and the same compiled container. Before timing, the script asks each runtime for `APP_RUNTIME_MODE` (`/mode`): the two worker modes must answer `web=1&worker=1`, PHP-FPM nothing.

PHP-FPM and FrankenPHP get the PHP settings a `pam start` worker runs with ([`conf/php.ini`](conf/php.ini), and `php_ini` in the Caddyfile): OPcache with the tracing JIT and no timestamp checks, as `pam start` sets for its workers.

The PHP-FPM build carries only 20 extensions. PAM's PHP loads 56 (`intl`, `gd`, `curl`, PDO drivers and so on), so its memory figure includes extensions this app never uses.

## Method

- The server runs on CPUs `0-3` and wrk on `4-5` (`taskset`), so they never share a core.
- Each route gets 5 s of warm-up, then `wrk -t2 -c64 -d20s --latency`.
- Before timing a route, the script checks that it answers `200` with `application/json`, and the same bytes as the first runtime. A misrouted server answers fast too.
- Before timing, the script reads the PHP settings of a live worker of each runtime from the app's `/settings` route, which is never timed (PHP version, SAPI, OPcache, JIT mode and buffer, timestamp checks, `memory_limit`, `realpath_cache_size`, number of extensions). It writes them to the run's `.env` file, prints them as a table and stops if the OPcache and JIT settings of a runtime differ from the first one's.
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The first table shows the median of the rounds (`ROUNDS`, 3 by default); the second, each round's ratio of requests per second between two runtimes.

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime whose binary is not set is skipped, with a line saying so; a binary that is set but cannot be run stops the script. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 24 December 2026 ([raw CSV](results/20261224T170837Z.csv), [machine details and settings](results/20261224T170837Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, Symfony 8.2 (`http-kernel` 8.2.2, `runtime` 8.2.1), 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 16 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 18,939 | 18,191–19,356 | 3.15 | 12.67 | 61.6 | 6 | none |
| `/users/42?fields=name,email` | pam | 14,749 | 11,836–16,901 | 3.73 | 12.76 | 62.9 | 6 | none |
| `/posts?page=3` | pam | 11,024 | 10,380–11,369 | 4.63 | 17.55 | 63.1 | 6 | none |
| `/` | frankenphp | 9,859 | 7,601–10,117 | 5.95 | 21.73 | 143.6 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 8,250 | 5,833–9,678 | 7.08 | 23.35 | 143.9 | 1 | none |
| `/posts?page=3` | frankenphp | 5,239 | 4,196–6,871 | 11.22 | 30.10 | 144.7 | 1 | none |
| `/` | fpm | 2,084 | 1,403–2,357 | 28.93 | 51.03 | 27.0 | 8 | none |
| `/users/42?fields=name,email` | fpm | 2,106 | 1,874–2,217 | 28.26 | 50.79 | 27.3 | 8 | none |
| `/posts?page=3` | fpm | 1,798 | 1,607–1,962 | 33.08 | 62.81 | 27.4 | 8 | none |

Requests per second of one runtime over another, in the same round:

| Route | Ratio of req/s | per round | median |
|---|---|---|---:|
| `/` | pam ÷ frankenphp | 1.99×, 2.44×, 1.84×, 1.93×, 1.87× | 1.93× |
| `/` | pam ÷ fpm | 10.05×, 13.23×, 7.72×, 9.14×, 8.53× | 9.14× |
| `/` | frankenphp ÷ fpm | 5.04×, 5.42×, 4.18×, 4.73×, 4.56× | 4.73× |
| `/users/42?fields=name,email` | pam ÷ frankenphp | 1.51×, 2.53×, 1.72×, 1.98×, 1.75× | 1.75× |
| `/users/42?fields=name,email` | pam ÷ fpm | 5.34×, 7.87×, 6.92×, 7.75×, 8.58× | 7.75× |
| `/users/42?fields=name,email` | frankenphp ÷ fpm | 3.55×, 3.11×, 4.03×, 3.92×, 4.92× | 3.92× |
| `/posts?page=3` | pam ÷ frankenphp | 2.18×, 2.48×, 1.60×, 2.10×, 1.65× | 2.10× |
| `/posts?page=3` | pam ÷ fpm | 5.96×, 6.48×, 5.77×, 5.62×, 6.61× | 5.96× |
| `/posts?page=3` | frankenphp ÷ fpm | 2.74×, 2.61×, 3.60×, 2.67×, 3.99× | 2.74× |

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
| `extensions` | 56 | 79 | 20 |

- **pam-symfony-runtime and FrankenPHP** both boot the kernel once per worker. Round by round, pam-symfony-runtime served 1.8× to 2.4× the requests per second of FrankenPHP on the plain JSON route, 1.5× to 2.5× on `/users/42` and 1.6× to 2.5× on `/posts`. Its p99 latency was lower than FrankenPHP's in 14 of the 15 route-rounds.
- **FrankenPHP and PHP-FPM:** FrankenPHP served 2.6× to 5.4× the requests of PHP-FPM, round by round. Booting the kernel once instead of per request is most of the gain for both worker modes.
- **pam-symfony-runtime and PHP-FPM:** 5.3× to 13.2×. On every route, the slowest round of each worker mode served more requests per second than PHP-FPM's fastest round, and pam-symfony-runtime's slowest beat FrankenPHP's fastest.
- **Memory:** PHP-FPM uses the least, about 27 MiB for 4 children and nginx, against about 63 MiB for PAM's master, front and 4 workers (part of that is the 36 extra extensions in PAM's PHP, see above) and about 144 MiB for FrankenPHP's single process.
- **Why the gap is wider than with CodeIgniter**, where the two worker modes are within noise of each other ([pam-codeigniter's benchmark](https://github.com/push-in/pam-codeigniter/tree/main/benchmarks)): a warm Symfony kernel does little per request. Under pam-symfony-runtime, the 4 server cores spent about 0.2 to 0.4 ms per request (4 cores ÷ req/s), against 1 to 2.5 ms inside `CodeIgniter::run()` alone for CodeIgniter. What the server itself does per request (HTTP, handing the request to PHP, building `$_SERVER` and the `Request`) is therefore a much larger share here. What we ruled out, by measuring: the PHP settings (the same in all three, table above); the 500-request worker restart of `symfony/runtime`'s FrankenPHP runner (with `FRANKENPHP_LOOP_MAX=0` and a request counter that proved the worker no longer restarted, pam ÷ FrankenPHP was 1.5× to 2.6× in two rounds, against 1.8× to 2.6× with the default 500 in the two rounds next to them: no consistent change); and Caddy's file server (this run turns it off, see below). We did not profile inside FrankenPHP, so we do not say which part of its request path costs the difference.
- FrankenPHP runs with `symfony/runtime`'s defaults, as an application that follows the Symfony documentation gets them; the Caddyfile turns off the file server and sends every request to `index.php` (`php_server { file_server off; try_files index.php }`), as FrankenPHP's performance guide recommends.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5. OPcache and JIT settings are the same in all three (table above).
- That static build is linked against musl libc. FrankenPHP's own performance guide says PHP is slower with musl and recommends a glibc build for production; this benchmark used the static release binary, so its FrankenPHP figures may be lower than a glibc build would give.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

Earlier runs, the same day: [`results/20261224T164317Z.csv`](results/20261224T164317Z.csv) had the same settings, checked through `/settings`, but Caddy's plain `php_server` with its file server; pam-symfony-runtime ÷ FrankenPHP was 2.1× to 2.8× on the medians of the ratios. Turning the file server off narrowed that to 1.75× to 2.1× here. [`results/20261224T144008Z.csv`](results/20261224T144008Z.csv) (plain `php_server`, no `/settings` check) gave 1.85× to 2.35×.
