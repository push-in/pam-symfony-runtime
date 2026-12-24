# Contributing

Install dependencies and run the checks:

```bash
composer install
tests/tools/fetch-pam-runtime.sh
composer verify
tests/tools/e2e.sh
```

The PHPUnit suite and the end-to-end test need `pam` on the `PATH` (or
`PAM_BINARY`): the runner tests serve requests inside PAM's embedded PHP. The
end-to-end test also needs `php` with `pdo_sqlite`, `composer` and `curl`.
Before installing dependencies, inspect `composer.json` and run
`composer install --dry-run`.

Changes to request isolation, output buffering or error handling must come
with a regression test that fails without them. Performance claims must use the
same application, PHP version, worker count, response bytes and hardware for
every runtime compared.

File reproducible defects in the main PAM issue tracker, and report
vulnerabilities through private GitHub Security Advisories.
