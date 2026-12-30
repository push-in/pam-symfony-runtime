# Changelog

All notable changes to pam-symfony-runtime will be documented here.

## 0.1.1 - 2026-12-30

### Changed

- Benchmark: FrankenPHP now runs the worker inside `php_server` with
  `match *` and the file server off (`benchmarks/conf/Caddyfile`), the setup
  FrankenPHP's performance docs show for an app served by one worker script.
  The previous `try_files index.php` setup opened the script file on every
  request. README and `benchmarks/README.md` carry the new run
  (20261226T163446Z): pam-symfony-runtime ÷ FrankenPHP is 1.36× to 2.22×
  round by round (medians 1.68× to 1.84×), down from 1.5× to 2.5×.
- Benchmark: the default routes are now `/`, `/db?page=3` (Doctrine ORM on
  SQLite) and `/session` (a session read and written per request, with
  cookies opened and checked before timing); `ROUTES` picks others. The run
  records the load average at every server start, the memory per worker and
  the FrankenPHP binary's sha256, says when the runtimes' PHP versions
  differ, and does 5 rounds by default. PHP-FPM loads shared extensions from
  `PHP_FPM_EXTENSIONS`. Run 20261228T224644Z: pam-symfony-runtime ÷
  FrankenPHP is 1.76×, 1.36× and 1.34× on the medians of the three routes.

### Fixed

- `Runtime::insidePam()` also recognises the `pam` SAPI, the name the HTTP
  workers of `pam start` report after PAM 2.2.44. With the 0.1.0 check
  (`embed` only), such a worker fell back to Symfony's default runner and
  exited before it listened. `embed` (older PAM and `pam <script>`) still
  counts.

## 0.1.0 - 2026-12-24

### Added

- `Pam\SymfonyRuntime\Runtime`, a `SymfonyRuntime` that serves an
  `HttpKernelInterface` or `Response` application from PAM workers, and hands
  everything else (the console, PHP-FPM, `php -S`) to `SymfonyRuntime`. Options
  `host` and `port` (`PAM_HOST`, `PAM_PORT`).
- `vendor/bin/pam-symfony start`: serves the Symfony application in the
  current directory from a foreground `pam start` cluster, with `--workers`,
  `--host`, `--port` and `--front-controller`. Other options go to `pam start`
  unchanged.
- The kernel boots once per worker, before the first request, and handles one
  request at a time; `kernel.reset` services are reset when the next request
  starts. Uploads parsed by PAM reach the application as valid `UploadedFile`
  objects, `StreamedResponse` and `BinaryFileResponse` are streamed, and
  `kernel.terminate` runs once the body has been sent.
- Between requests, the worker collects garbage cycles when PHP's root buffer
  is half full, resets the memory peak and puts `session.cookie_secure` back to
  its value after boot (`cookie_secure: auto` turns it on for HTTPS requests).
- Conflicts with `symfony/http-kernel` releases that resolve the
  `REMOTE_ADDR` trusted proxy at boot only (before 7.4.26, 8.1.14 and 8.2.1):
  the kernel boots before the worker's first request.
- `benchmarks/run.sh` compares pam-symfony-runtime with FrankenPHP's worker
  mode (`symfony/runtime`'s own runner) and nginx + PHP-FPM on the same
  application, with the PHP settings of a `pam start` worker (tracing JIT, no
  timestamp checks) for all three, alternating the runtimes round by round.
  It checks each runtime's `APP_RUNTIME_MODE`, stops when two runtimes answer
  a route with different bytes or a binary that is set cannot run, keeps the
  raw CSV in `benchmarks/results/`, prints each round's ratios, and stops its
  servers on Ctrl-C or `SIGTERM`.
  Before timing, it reads the PHP settings of a live worker of each runtime
  (a `/settings` route that is not timed), records them with the run and
  stops if the OPcache or JIT settings differ.
  FrankenPHP runs with Caddy's file server off and every request sent to
  `index.php`, as FrankenPHP's performance guide recommends.
