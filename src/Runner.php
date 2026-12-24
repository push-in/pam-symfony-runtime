<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime;

use Pam\Http\Request as PamRequest;
use Pam\Http\Response as PamResponse;
use Pam\Http\Server;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Runtime\RunnerInterface;

/**
 * Serves a Symfony application from a PAM worker.
 *
 * The kernel boots once per worker; PAM hands each request to handle(), one
 * at a time, because a kernel's services (the request stack, the security
 * token, Doctrine's entity manager) belong to one request. The kernel resets
 * its resettable services (`kernel.reset`) when the next request starts, like
 * under FrankenPHP's worker mode. Scale with `pam start --workers N` and
 * recycle workers with `--max-requests N`.
 *
 * "APP_RUNTIME_MODE" is set to "web=1&worker=1".
 */
final class Runner implements RunnerInterface
{
    private const OUTPUT_CHUNK_BYTES = 64 * 1024;

    /**
     * @var array<mixed> the process environment, given to every request
     */
    private array $server = [];

    /**
     * @var string|false session.cookie_secure after boot
     */
    private string|false $cookieSecure = false;

    public function __construct(
        private readonly HttpKernelInterface|Response $application,
        private readonly string $host,
        private readonly int $port,
    ) {
    }

    public function run(): int
    {
        $this->boot();

        Server::create($this->handle(...))->listen($this->port, $this->host, ['maxConcurrentRequests' => 1]);

        return 0;
    }

    /**
     * @internal what run() does before it registers the handler
     */
    public function boot(): void
    {
        $this->server = array_filter($_SERVER, static fn (string|int $key): bool => !str_starts_with((string) $key, 'HTTP_'), \ARRAY_FILTER_USE_KEY);
        $this->server['APP_RUNTIME_MODE'] = 'web=1&worker=1';

        if ($this->application instanceof KernelInterface) {
            // Code running while booting must see the same environment as during requests
            $_SERVER += $this->server;

            try {
                $this->application->boot();
            } catch (\Throwable $e) {
                if (!$this->application->isDebug()) {
                    throw $e;
                }
                // handle() boots again and reports the failure in the response
            }
        }

        $this->cookieSecure = ini_get('session.cookie_secure');
    }

    /**
     * @internal called by PAM for each request
     */
    public function handle(PamRequest $pamRequest, PamResponse $pamResponse): PamResponse
    {
        $this->restoreCookieSecure();
        $request = $this->createRequest($pamRequest);
        $response = null;
        $level = ob_get_level();
        ob_start();

        try {
            $response = $this->application instanceof HttpKernelInterface
                ? $this->application->handle($request)
                : $this->application;

            // what the application echoed instead of returning it
            $output = (string) ob_get_clean();

            try {
                return $this->emit($request, $response, $pamResponse, $output);
            } finally {
                // after the body: a streamed response has been sent by now
                if ($this->application instanceof TerminableInterface) {
                    $this->application->terminate($request, $response);
                }
            }
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if (($gc = gc_status())['roots'] >= $gc['threshold'] / 2) {
                // Collect cycles between requests, before PHP does it in the middle of one
                gc_collect_cycles();
            }
            // memory_get_peak_usage() in the next request (Monolog, the profiler) is its own
            memory_reset_peak_usage();
        }
    }

    /**
     * PHP restores ini settings when a request ends, and Symfony counts on
     * it: with cookie_secure "auto", the session storage factory sets
     * session.cookie_secure for an HTTPS request and never unsets it. In a
     * worker the setting would stay, and every later plain HTTP request would
     * get a Secure session cookie, which browsers drop. Other session settings
     * are left alone: the storage sets its configured options again for each
     * request, and the file handler sets session.save_path once, when it is
     * built.
     */
    private function restoreCookieSecure(): void
    {
        if (false === $this->cookieSecure || \PHP_SESSION_ACTIVE === session_status()) {
            // no session extension, or a session left open: PHP refuses the change
            return;
        }
        if (ini_get('session.cookie_secure') !== $this->cookieSecure) {
            ini_set('session.cookie_secure', $this->cookieSecure);
        }
    }

    private function createRequest(PamRequest $pamRequest): Request
    {
        $_SERVER += $this->server;

        $request = new Request(
            query: $pamRequest->query(),
            request: $_POST,
            cookies: $_COOKIE,
            files: self::uploadedFiles($_FILES),
            server: $_SERVER,
            content: $pamRequest->body(),
        );

        // Without a Host header (an HTTP/1.0 health check), Symfony takes
        // the port from SERVER_PORT, which PAM does not set.
        if (null === $request->getPort() || '' === $request->getPort()) {
            $request->server->set('SERVER_PORT', $request->isSecure() ? 443 : 80);
        }

        return $request;
    }

    private function emit(Request $request, Response $source, PamResponse $target, string $output): PamResponse
    {
        // the kernel prepared it (ResponseListener), as for every other runner
        $target->status($source->getStatusCode());

        // lowercase names, as PAM sends them
        foreach ($source->headers->all() as $name => $values) {
            // PHP stores a numeric name ("123", a valid token) as an int key
            $name = (string) $name;
            // cookies below, from the Cookie objects
            if ('set-cookie' === $name || 'connection' === $name || 'transfer-encoding' === $name) {
                continue;
            }
            if ('content-length' === $name && '' !== $output) {
                continue;
            }
            foreach ($values as $value) {
                if (null !== $value) {
                    $target->addHeader($name, $value);
                }
            }
        }
        foreach ($source->headers->getCookies() as $cookie) {
            $target->addHeader('set-cookie', (string) $cookie);
        }

        if ($request->isMethod('HEAD') || $source->isInformational() || \in_array($source->getStatusCode(), [204, 304], true)) {
            return $target->send('');
        }

        if ($source instanceof StreamedResponse || $source instanceof BinaryFileResponse) {
            $contentType = $source->headers->get('Content-Type');
            $target->header('content-type', \is_string($contentType) && '' !== $contentType ? $contentType : 'application/octet-stream');
            if ('' !== $output) {
                $target->writeChunk($output);
            }
            $target->streamOutput(static function () use ($source): void {
                $source->sendContent();
            }, self::OUTPUT_CHUNK_BYTES);

            return $target;
        }

        $content = $source->getContent();

        return $target->send($output.(false === $content ? '' : $content));
    }

    /**
     * PAM parses multipart bodies itself and owns the temporary files:
     * is_uploaded_file() only knows uploads of a web SAPI, so the files are
     * given to Symfony as already validated ($test = true), in PHP's nested
     * shape.
     *
     * @param array<array-key, mixed> $files
     *
     * @return array<array-key, mixed>
     */
    private static function uploadedFiles(array $files): array
    {
        $normalized = [];
        foreach ($files as $name => $file) {
            if (\is_array($file) && \array_key_exists('tmp_name', $file) && \array_key_exists('error', $file)) {
                $normalized[$name] = self::uploadedFile($file);
            } elseif (\is_array($file)) {
                $normalized[$name] = self::uploadedFiles($file);
            } else {
                $normalized[$name] = $file;
            }
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $file
     *
     * @return UploadedFile|array<array-key, mixed>|null
     */
    private static function uploadedFile(array $file): UploadedFile|array|null
    {
        $path = $file['tmp_name'];
        if (\is_array($path)) {
            $files = [];
            foreach (array_keys($path) as $key) {
                $child = [];
                foreach (['name', 'full_path', 'type', 'tmp_name', 'error', 'size'] as $field) {
                    $values = $file[$field] ?? null;
                    $child[$field] = \is_array($values) ? ($values[$key] ?? null) : $values;
                }
                $files[$key] = self::uploadedFile($child);
            }

            return $files;
        }

        $error = $file['error'];
        if (!\is_int($error) || !\is_string($path)) {
            throw new \UnexpectedValueException('PAM gave an upload without a valid path or error code.');
        }
        if (\UPLOAD_ERR_NO_FILE === $error) {
            return null;
        }

        $name = $file['full_path'] ?? $file['name'] ?? '';

        return new UploadedFile(
            $path,
            \is_string($name) ? $name : '',
            \is_string($file['type'] ?? null) ? $file['type'] : null,
            $error,
            true,
        );
    }
}
