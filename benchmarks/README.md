# Benchmark

`run.sh` serves one Symfony application with each runtime below and loads every route with [wrk](https://github.com/wg/wrk). The application is `symfony/skeleton` (8.2) in production mode, deployed the way Symfony's deployment guide says (`composer dump-env prod`, an authoritative class map, a warm cache), with the controller in [`app/`](app) on top.

| Runtime | How the app runs |
|---|---|
| pam-symfony-runtime | `pam vendor/bin/pam-symfony start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | worker mode with `public/index.php` as the worker script, 4 workers and 4 threads, inside `php_server` with `match *` and the file server off ([`conf/Caddyfile`](conf/Caddyfile)), so every request goes straight to the worker without a file lookup, as in the worker example of FrankenPHP's [performance docs](https://frankenphp.dev/docs/performance/). `symfony/runtime` picks its own `FrankenPhpWorkerRunner`, with its defaults: the kernel is not reset between requests, and the worker script restarts every 500 requests (`FRANKENPHP_LOOP_MAX`) |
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

Run of 26 December 2026 ([raw CSV](results/20261226T163446Z.csv), [machine details and settings](results/20261226T163446Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, Symfony 8.2 (`http-kernel` 8.2.2, `runtime` 8.2.1), 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 13.4 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 23,667 | 19,434–26,065 | 2.33 | 9.45 | 61.5 | 6 | none |
| `/users/42?fields=name,email` | pam | 18,905 | 17,184–19,546 | 2.94 | 9.94 | 62.5 | 6 | none |
| `/posts?page=3` | pam | 13,849 | 13,654–14,756 | 4.11 | 11.57 | 62.9 | 6 | none |
| `/` | frankenphp | 12,876 | 11,534–14,802 | 4.52 | 15.54 | 149.8 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 10,744 | 9,642–12,134 | 5.33 | 19.29 | 152.0 | 1 | none |
| `/posts?page=3` | frankenphp | 8,138 | 6,654–8,427 | 7.45 | 19.20 | 152.0 | 1 | none |
| `/` | fpm | 2,431 | 1,952–2,505 | 25.21 | 45.99 | 27.1 | 8 | none |
| `/users/42?fields=name,email` | fpm | 2,209 | 2,084–2,709 | 27.90 | 44.48 | 27.5 | 8 | none |
| `/posts?page=3` | fpm | 2,262 | 1,914–2,458 | 26.84 | 45.52 | 27.6 | 8 | none |

Requests per second of one runtime over another, in the same round:

| Route | Ratio of req/s | per round | median |
|---|---|---|---:|
| `/` | pam ÷ frankenphp | 1.60×, 2.06×, 1.36×, 1.96×, 1.84× | 1.84× |
| `/` | pam ÷ fpm | 9.45×, 13.35×, 7.99×, 10.69×, 9.70× | 9.70× |
| `/` | frankenphp ÷ fpm | 5.91×, 6.50×, 5.87×, 5.47×, 5.27× | 5.87× |
| `/users/42?fields=name,email` | pam ÷ frankenphp | 1.42×, 1.87×, 1.66×, 2.03×, 1.68× | 1.68× |
| `/users/42?fields=name,email` | pam ÷ fpm | 7.83×, 8.46×, 8.58×, 8.85×, 7.01× | 8.46× |
| `/users/42?fields=name,email` | frankenphp ÷ fpm | 5.53×, 4.53×, 5.16×, 4.37×, 4.18× | 4.53× |
| `/posts?page=3` | pam ÷ frankenphp | 1.62×, 2.22×, 1.64×, 1.80×, 1.73× | 1.73× |
| `/posts?page=3` | pam ÷ fpm | 6.04×, 7.71×, 7.10×, 6.04×, 5.71× | 6.04× |
| `/posts?page=3` | frankenphp ÷ fpm | 3.72×, 3.48×, 4.32×, 3.35×, 3.31× | 3.48× |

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

- **pam-symfony-runtime and FrankenPHP** both boot the kernel once per worker. Round by round, pam-symfony-runtime served 1.4× to 2.1× the requests per second of FrankenPHP on the plain JSON route, 1.4× to 2.0× on `/users/42` and 1.6× to 2.2× on `/posts`. Its p99 latency was lower than FrankenPHP's in all 15 route-rounds.
- **FrankenPHP and PHP-FPM:** FrankenPHP served 3.3× to 6.5× the requests of PHP-FPM, round by round. Booting the kernel once instead of per request is most of the gain for both worker modes.
- **pam-symfony-runtime and PHP-FPM:** 5.7× to 13.4×. On every route, the slowest round of each worker mode served more requests per second than PHP-FPM's fastest round, and pam-symfony-runtime's slowest beat FrankenPHP's fastest.
- **Memory:** PHP-FPM uses the least, about 27 MiB for 4 children and nginx, against about 63 MiB for PAM's master, front and 4 workers (part of that is the 36 extra extensions in PAM's PHP, see above) and about 150 MiB for FrankenPHP's single process.
- **Why the gap is wider than with CodeIgniter**, where the two worker modes are within noise of each other ([pam-codeigniter's benchmark](https://github.com/push-in/pam-codeigniter/tree/main/benchmarks)): a warm Symfony kernel does little per request. Under pam-symfony-runtime, the 4 server cores spent about 0.2 to 0.3 ms per request (4 cores ÷ req/s), against 1 to 2.5 ms inside `CodeIgniter::run()` alone for CodeIgniter. What the server itself does per request (HTTP, handing the request to PHP, building `$_SERVER` and the `Request`) is therefore a much larger share here. What we ruled out, by measuring: the PHP settings (the same in all three, table above); the 500-request worker restart of `symfony/runtime`'s FrankenPHP runner (with `FRANKENPHP_LOOP_MAX=0` and a request counter that proved the worker no longer restarted, pam ÷ FrankenPHP was 1.5× to 2.6× in two rounds, against 1.8× to 2.6× with the default 500 in the two rounds next to them: no consistent change); and Caddy's file lookup (this run hands every request to the worker with `match *`, see below). We did not profile inside FrankenPHP, so we do not say which part of its request path costs the difference.
- FrankenPHP runs with `symfony/runtime`'s defaults, as an application that follows the Symfony documentation gets them; the Caddyfile puts the worker inside `php_server` with `match *` and the file server off, as in the worker example of FrankenPHP's performance guide ("send all requests directly to the worker"; `match` overrides `try_files`, per its config reference).
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5. OPcache and JIT settings are the same in all three (table above).
- That static build is linked against musl libc. FrankenPHP's own performance guide says PHP is slower with musl and recommends a glibc build for production; this benchmark used the static release binary, so its FrankenPHP figures may be lower than a glibc build would give.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

Earlier runs, on 24 December: [`results/20261224T170837Z.csv`](results/20261224T170837Z.csv) had the same settings but the worker in the global `frankenphp` block and `php_server { file_server off; try_files index.php }`, which still opens the script file on every request; pam-symfony-runtime ÷ FrankenPHP was 1.75× to 2.1× on the medians of the ratios, against 1.68× to 1.84× with `match *` here (FrankenPHP's median on `/`: 9,859 then, 12,876 now; the runs had different background load, load average 16 against 13.4). [`results/20261224T164317Z.csv`](results/20261224T164317Z.csv) had Caddy's plain `php_server` with its file server; pam-symfony-runtime ÷ FrankenPHP was 2.1× to 2.8× there. [`results/20261224T144008Z.csv`](results/20261224T144008Z.csv) (plain `php_server`, no `/settings` check) gave 1.85× to 2.35×.
