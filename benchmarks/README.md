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
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The first table shows the median of the rounds (`ROUNDS`, 3 by default); the second, each round's ratio of requests per second between two runtimes.

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime whose binary is not set is skipped, with a line saying so; a binary that is set but cannot be run stops the script. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 24 December 2026 ([raw CSV](results/20261224T144008Z.csv), [machine details](results/20261224T144008Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, Symfony 8.2 (`http-kernel` 8.2.2, `runtime` 8.2.1), 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 23 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 22,639 | 17,640–24,068 | 2.35 | 9.41 | 61.2 | 6 | none |
| `/users/42?fields=name,email` | pam | 18,806 | 14,039–19,593 | 2.75 | 11.28 | 62.3 | 6 | none |
| `/posts?page=3` | pam | 13,372 | 11,576–13,605 | 4.06 | 13.94 | 62.7 | 6 | none |
| `/` | frankenphp | 9,351 | 7,947–9,972 | 6.42 | 20.60 | 142.3 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 9,350 | 9,312–10,973 | 6.28 | 19.42 | 143.9 | 1 | none |
| `/posts?page=3` | frankenphp | 7,176 | 6,574–7,867 | 8.28 | 22.65 | 143.9 | 1 | none |
| `/` | fpm | 2,800 | 2,599–2,914 | 20.83 | 40.42 | 27.1 | 8 | none |
| `/users/42?fields=name,email` | fpm | 2,495 | 2,181–2,674 | 23.53 | 44.40 | 27.4 | 8 | none |
| `/posts?page=3` | fpm | 2,132 | 1,776–2,597 | 28.52 | 48.71 | 27.5 | 8 | none |

Requests per second of one runtime over another, in the same round:

| Route | Ratio of req/s | per round | median |
|---|---|---|---:|
| `/` | pam ÷ frankenphp | 2.19×, 2.22×, 2.35×, 2.91×, 2.55× | 2.35× |
| `/` | pam ÷ fpm | 7.80×, 6.79×, 7.98×, 9.18×, 8.19× | 7.98× |
| `/` | frankenphp ÷ fpm | 3.56×, 3.06×, 3.39×, 3.16×, 3.21× | 3.21× |
| `/users/42?fields=name,email` | pam ÷ frankenphp | 1.87×, 1.51×, 1.71×, 2.07×, 2.10× | 1.87× |
| `/users/42?fields=name,email` | pam ÷ fpm | 6.72×, 6.30×, 7.54×, 8.88×, 7.60× | 7.54× |
| `/users/42?fields=name,email` | frankenphp ÷ fpm | 3.59×, 4.18×, 4.40×, 4.28×, 3.62× | 4.18× |
| `/posts?page=3` | pam ÷ frankenphp | 1.91×, 1.62×, 1.86×, 1.85×, 1.73× | 1.85× |
| `/posts?page=3` | pam ÷ fpm | 7.06×, 5.60×, 6.27×, 5.86×, 5.24× | 5.86× |
| `/posts?page=3` | frankenphp ÷ fpm | 3.70×, 3.45×, 3.37×, 3.17×, 3.03× | 3.37× |

- **pam-symfony-runtime and FrankenPHP** both boot the kernel once per worker. Round by round, pam-symfony-runtime served 2.2× to 2.9× the requests per second of FrankenPHP on the plain JSON route, 1.5× to 2.1× on `/users/42` and 1.6× to 1.9× on `/posts`, where building and encoding 50 records per request takes a larger share. Its p99 latency was lower than FrankenPHP's on every route in every round.
- **FrankenPHP and PHP-FPM:** FrankenPHP served 3.0× to 4.4× the requests of PHP-FPM, round by round, on all three routes. Booting the kernel once instead of per request is most of the gain for both worker modes.
- **pam-symfony-runtime and PHP-FPM:** 5.2× to 9.2×. On every route, the slowest round of each worker mode served more requests per second than PHP-FPM's fastest round, and pam-symfony-runtime's slowest beat FrankenPHP's fastest.
- **Memory:** PHP-FPM uses the least, about 27 MiB for 4 children and nginx, against about 62 MiB for PAM's master, front and 4 workers (part of that is the 36 extra extensions in PAM's PHP, see above) and about 143 MiB for FrankenPHP's single process.
- FrankenPHP ran with `symfony/runtime`'s defaults, as an application that follows the Symfony documentation gets them. Its worker script restarts every 500 requests (`FRANKENPHP_LOOP_MAX`), which boots the kernel again; pam-symfony-runtime does not recycle workers unless `--max-requests` is given. This run did not measure FrankenPHP with a higher limit.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.
