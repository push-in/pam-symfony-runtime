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
