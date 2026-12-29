<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Runtime\RunnerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

/**
 * Symfony's runtime, serving HTTP applications from PAM workers.
 *
 * Under PAM (`pam start public/index.php`), an application that is an
 * HttpKernelInterface or a Response is served by a {@see Runner}: each worker
 * boots the kernel once and handles one request at a time. Everything else
 * (the console, a plain PHP process, `php -S`) goes to SymfonyRuntime.
 *
 * On top of SymfonyRuntime's options, it reads:
 *  - "host": the address to listen on; falls back to the "PAM_HOST" env var, defaults to 127.0.0.1;
 *  - "port": the port to listen on; falls back to the "PAM_PORT" env var, defaults to 8000.
 */
class Runtime extends SymfonyRuntime
{
    /**
     * @param array{
     *   debug?: ?bool,
     *   env?: ?string,
     *   disable_dotenv?: ?bool,
     *   project_dir?: ?string,
     *   prod_envs?: ?string[],
     *   dotenv_path?: ?string,
     *   test_envs?: ?string[],
     *   use_putenv?: ?bool,
     *   runtimes?: ?array<mixed>,
     *   error_handler?: string|false,
     *   env_var_name?: string,
     *   debug_var_name?: string,
     *   project_dir_var?: string|false,
     *   dotenv_overload?: ?bool,
     *   dotenv_extra_paths?: ?string[],
     *   worker_loop_max?: int,
     *   host?: mixed,
     *   port?: mixed,
     * } $options SymfonyRuntime's options, and "host" and "port"
     */
    public function __construct(array $options = [])
    {
        $options['host'] = self::host($options['host'] ?? $_SERVER['PAM_HOST'] ?? $_ENV['PAM_HOST'] ?? '127.0.0.1');
        $options['port'] = self::port($options['port'] ?? $_SERVER['PAM_PORT'] ?? $_ENV['PAM_PORT'] ?? 8000);

        parent::__construct($options);
    }

    public function getRunner(?object $application): RunnerInterface
    {
        if (($application instanceof HttpKernelInterface || $application instanceof Response) && self::insidePam()) {
            /** @var string $host */
            $host = $this->options['host'];
            /** @var int $port */
            $port = $this->options['port'];

            return new Runner($application, $host, $port);
        }

        return parent::getRunner($application);
    }

    /**
     * Whether this script runs in a PAM worker, which serves HTTP through
     * the handler it registers.
     */
    public static function insidePam(): bool
    {
        return self::isPamSapi(\PHP_SAPI) && class_exists(\Pam\Http\Server::class);
    }

    /**
     * The SAPI names PAM runs PHP under: `pam` in the HTTP workers of
     * `pam start` (PAM after 2.2.44), `embed` in older releases and in
     * `pam <script>`.
     *
     * @internal
     */
    public static function isPamSapi(string $sapi): bool
    {
        return 'pam' === $sapi || 'embed' === $sapi;
    }

    private static function host(mixed $host): string
    {
        if (!\is_string($host) || '' === $host) {
            throw new \LogicException(\sprintf('The "host" runtime option must be a non-empty string, "%s" given.', get_debug_type($host)));
        }

        return $host;
    }

    private static function port(mixed $port): int
    {
        $value = filter_var($port, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (false === $value) {
            throw new \LogicException(\sprintf('The "port" runtime option must be an integer between 1 and 65535, "%s" given.', \is_scalar($port) ? (string) $port : get_debug_type($port)));
        }

        return $value;
    }
}
