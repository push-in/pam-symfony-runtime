# Changelog

All notable changes to pam-symfony-runtime will be documented here.

## Unreleased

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
