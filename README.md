# pam-symfony-runtime

A [Symfony Runtime](https://symfony.com/doc/current/components/runtime.html) for
[PAM](https://pamphp.com): serve Symfony applications from PAM's native HTTP
workers. Each worker boots the kernel once and keeps it in memory between
requests, like FrankenPHP's worker mode, with PAM's supervisor, zero-downtime
reloads and worker recycling around it.

```bash
composer require pushinbr/pam-symfony-runtime
vendor/bin/pam-symfony start --workers 4 --port 8000
```

## Status

Unreleased. Tested with Symfony 7.4 and 8.2 on PAM 2.2.29 to 2.2.43.

## Requirements

- PAM 2.2.29 or newer (`curl -fsSL https://github.com/push-in/pam/releases/latest/download/install.sh | sh`),
  on Linux or macOS. The workers run on the PHP inside PAM.
- Symfony 7.4 or 8.x with `symfony/runtime`, which every Symfony skeleton has.
- PHP 8.2 or newer for Composer and the `pam-symfony` command.

## Quick start

In a Symfony project:

```bash
composer require pushinbr/pam-symfony-runtime
APP_ENV=prod APP_DEBUG=0 vendor/bin/pam-symfony start --workers 4 --port 8000
```

Nothing else changes: `public/index.php` stays as Symfony generated it, and
PHP-FPM, `php -S` and the console keep running on `SymfonyRuntime`.

`vendor/bin/pam-symfony start` takes:

| Option | Default | |
|---|---|---|
| `--workers N` | PAM's default | worker processes; each handles one request at a time |
| `--host HOST` | `127.0.0.1` | or `PAM_HOST`, or the `host` runtime option |
| `--port PORT` | `8000` | or `PAM_PORT`, or the `port` runtime option |
| `--front-controller FILE` | `public/index.php` | |

Every other option goes to `pam start` unchanged, for instance
`--max-requests 1000` to recycle each worker after 1,000 requests, or
`--admin-address 127.0.0.1:3010` for health and metrics. The command hands its
process to PAM's master, so `Ctrl+C` and a supervisor's `SIGTERM` stop the
whole cluster, and `SIGHUP` asks it for PAM's zero-downtime reload.

Runtime options are read as Symfony reads them: `APP_RUNTIME_OPTIONS` (JSON)
first, then `extra.runtime` in `composer.json`:

```json
"extra": {
    "runtime": {
        "port": 8080,
        "dotenv_path": ".env.pam"
    }
}
```

## Production

- Pick the worker count from CPU cores and from how long requests wait on I/O:
  a worker handles one request at a time.
- Put a reverse proxy or load balancer in front for TLS, and declare it in
  `framework.trusted_proxies` so that `Request::isSecure()` and the client IP
  are right.
- Warm the cache before starting (`php bin/console cache:warmup`): each worker
  boots the kernel at start, before it takes requests.
- `--max-requests N` bounds what a slow leak can grow to.
- PAM serves the application, not the files in `public/`: a stylesheet, a
  script or an AssetMapper file (`public/assets/`) answers 404 from Symfony.
  Let the proxy serve them and pass the rest to PAM, for instance with nginx:

  ```nginx
  root /srv/app/public;

  location / {
      try_files $uri @pam;
  }

  # public/index.php is the front controller, never a file to send
  location ~ \.php$ {
      return 404;
  }

  location @pam {
      proxy_pass http://127.0.0.1:8000;
      proxy_set_header Host $host;
      proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
      proxy_set_header X-Forwarded-Proto $scheme;
  }
  ```

  or with Caddy:

  ```caddyfile
  example.com {
      root * /srv/app/public
      @static {
          file
          not path *.php
      }
      handle @static {
          file_server
      }
      handle {
          reverse_proxy 127.0.0.1:8000
      }
  }
  ```

- Sessions use PHP's `session.save_path` unless `framework.session.save_path`
  says otherwise. PAM's `php.ini` points it at `/var/lib/php/sessions`; if the
  workers cannot write there, every request that opens a session fails with
  "Failed to start the session". Set
  `framework.session.save_path: '%kernel.project_dir%/var/sessions/%kernel.environment%'`
  or another directory the workers can write to.

## How it works

`pam start` runs `bin/pam-symfony-worker.php` in every worker. The script does
what `vendor/autoload_runtime.php` does for `public/index.php`: it picks the
runtime class and options, resolves the arguments of the closure that
`public/index.php` returns, and runs the runner of the application the closure
returns. A runtime class set in `APP_RUNTIME` or `extra.runtime.class` must
extend `Pam\SymfonyRuntime\Runtime`.

`public/index.php` cannot be given to `pam start` directly: PAM loads the
project's Composer autoloader before any script, and `autoload_runtime.php`
then takes the script for one included by another front controller and
returns at once. The worker would exit before serving anything. The same holds
for `pam bin/console`: run the console with `php`.

In each worker, `Pam\SymfonyRuntime\Runner`:

1. boots the kernel once, before the first request, with
   `APP_RUNTIME_MODE=web=1&worker=1`;
2. registers a PAM HTTP handler limited to one request at a time, since a
   kernel's services (the request stack, the security token storage, Doctrine's
   entity manager) belong to one request;
3. builds a `Request` from the request PAM received. PAM parses multipart
   bodies itself, so uploads reach the application as `UploadedFile` objects
   that are already valid (`is_uploaded_file()` knows uploads of web SAPIs only);
4. sends the `Response` through PAM: headers, cookies, the body, and anything
   the controller echoed before it. `StreamedResponse` and
   `BinaryFileResponse` (with `Range`) are streamed in chunks;
5. runs `kernel.terminate` once the body has been sent.

The kernel resets every `kernel.reset` service when the next request starts,
as under FrankenPHP's worker mode. Between requests, the worker collects
garbage cycles when PHP's root buffer is half full and resets the memory peak,
so `memory_get_peak_usage()` (Monolog's `MemoryPeakUsageProcessor`, the
profiler) reports each request's own peak. It also puts
`session.cookie_secure` back to its value after boot: with
`cookie_secure: auto`, Symfony turns it on for an HTTPS request and relies on
PHP to turn it off when the request ends, so a worker would otherwise send
`Secure` session cookies to every plain HTTP request that follows.

Because the kernel boots before the worker's first request, the package needs
a `symfony/http-kernel` release that resolves the `REMOTE_ADDR` trusted proxy
for each request (7.4.26, 8.1.14, 8.2.1 or newer, the releases the FrankenPHP
runner of `symfony/runtime` needs for the same reason). With older releases,
`trusted_proxies: REMOTE_ADDR` would trust no proxy at all.

## Performance

On one laptop CPU, with 4 workers, the same Symfony 8.2 application and
`vendor/` and the same OPcache and JIT settings (read from a live worker of
each server), pam-symfony-runtime served 1.76× the requests per second of
FrankenPHP's worker mode on a plain JSON route, 1.36× on a Doctrine ORM read
from SQLite and 1.34× on a route that reads and writes the session (medians of
5 rounds; set up as FrankenPHP's performance docs advise for a worker-only app:
the worker inside `php_server` with `match *`), and 3.7× to 9.6× those of
nginx + PHP-FPM, with the lowest p99 latency of the three on every route. It
used 62 to 74 MiB, against 29 to 38 MiB for PHP-FPM and nginx and 144 to
158 MiB for FrankenPHP. FrankenPHP's static build runs PHP 8.6.1, the other two
PHP 8.5.14. Method, raw results, each round's ratios, what was ruled out
and the script are in [`benchmarks/`](benchmarks).

## Writing code that runs in a worker

Services live as long as the worker. The rules are the ones of FrankenPHP's
worker mode, RoadRunner and Swoole:

- Do not keep request data in a service property, a static property or a
  global. If a service has to, implement
  `Symfony\Contracts\Service\ResetInterface`: Symfony resets it before the
  next request.
- Controllers are services too: a property set in one request is still set in
  the next.
- **Doctrine:** after an exception closes the entity manager, DoctrineBundle
  opens it again from the `doctrine` registry's reset. Symfony only resets
  services that were created, so a worker that never used the registry (every
  class injects `EntityManagerInterface`, nothing resolves an entity argument)
  keeps a closed entity manager. Inject `Doctrine\Persistence\ManagerRegistry`
  and call `getManager()`, or make sure something uses the registry. This
  happens with every worker runtime, not only with PAM.

## Known limitations

- One request at a time per worker: PAM can run many requests per worker on
  Fibers, but Symfony's services are not made for that. Add workers to add
  concurrency.
- A controller may wait on PAM's asynchronous APIs (`Pam\Async\delay()`,
  `Pam\Http\Client`): its `Response` is sent whole. Before PAM 2.2.43, output
  it `echo`ed *before* the wait is dropped, because PAM took the output buffers
  away from a suspended request; return the content in the `Response` instead.
  From 2.2.43 on, that output comes before the body, as without a wait.

## Evaluated packages

| Package | Version | Licence | Decision |
|---|---|---|---|
| [`symfony/runtime`](https://packagist.org/packages/symfony/runtime) | 8.2.1 | MIT | Required (Symfony). `Runtime` extends its `SymfonyRuntime`, which keeps dotenv, the error handler, the argument resolver and every non-HTTP application |
| [`symfony/http-kernel`](https://packagist.org/packages/symfony/http-kernel), [`symfony/http-foundation`](https://packagist.org/packages/symfony/http-foundation) | 8.2.2 | MIT | Required (Symfony): the kernel the runner drives, and its request and response |
| [`runtime/frankenphp-symfony`](https://packagist.org/packages/runtime/frankenphp-symfony) | 1.0.0 | MIT | Not used. FrankenPHP's runner, now inside `symfony/runtime` (`FrankenPhpWorkerRunner`); it waits on `frankenphp_handle_request()`, a pull loop, where PAM calls a registered handler. Its lifecycle (boot once, `APP_RUNTIME_MODE`, cycle collection between requests) is followed here |
| [`runtime/swoole`](https://packagist.org/packages/runtime/swoole), [`runtime/roadrunner-symfony-nyholm`](https://packagist.org/packages/runtime/roadrunner-symfony-nyholm) | 1.0.0 | MIT | Not used: each drives its own server |

No Packagist or GitHub package runs Symfony on PAM.

## Development

```bash
composer install
tests/tools/fetch-pam-runtime.sh   # PAM's runtime classes, for PHPStan
composer verify                    # PHPStan (level max) and PHPUnit
tests/tools/e2e.sh                 # a fresh Symfony application served by pam start
```

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

Apache License 2.0. See [LICENSE](LICENSE).
