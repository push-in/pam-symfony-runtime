<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Serves requests with Pam\SymfonyRuntime\Runner inside PAM's embedded PHP,
 * through tests/Fixtures/serve.php: the fixture application boots once and
 * handles every request of a case in the same process, as in a PAM worker.
 *
 * @phpstan-type Response array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>, error: ?string, terminated: list<string>, level: int}
 * @phpstan-type Report array{sapi: string, runner: string, bootsBeforeRequests?: int, boots?: int, runtime?: ?string, responses?: list<Response>, stdout: string, stderr: string}
 */
final class RunnerTest extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        // the fixture kernel's cache and logs, and the sessions of serve.php
        $directory = sys_get_temp_dir().'/pam-symfony-runtime-tests';
        if (!is_dir($directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }

    public function testTheKernelBootsOnceAndEachRequestIsItsOwn(): void
    {
        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/request?a=1', 'headers' => ['Host' => 'example.test', 'X-Probe' => 'one']],
            ['method' => 'POST', 'uri' => '/request', 'headers' => ['Host' => 'example.test:8080', 'Content-Type' => 'text/plain'], 'body' => 'payload'],
        ]);

        self::assertContains($report['sapi'], ['embed', 'pam']);
        self::assertSame('Pam\SymfonyRuntime\Runner', $report['runner']);
        // booted before the first request, not by it
        self::assertSame(1, $report['bootsBeforeRequests'] ?? null);
        self::assertSame(1, $report['boots'] ?? null);

        self::assertSame([
            'boots' => 1,
            'mode' => 'web=1&worker=1',
            'query' => ['a' => '1'],
            'host' => 'example.test',
            'baseUrl' => '',
            'pathInfo' => '/request',
            'method' => 'GET',
            'content' => '',
            'cookies' => [],
            'header' => 'one',
        ], $this->json($report, 0));
        self::assertSame([
            'boots' => 1,
            'mode' => 'web=1&worker=1',
            'query' => [],
            'host' => 'example.test:8080',
            'baseUrl' => '',
            'pathInfo' => '/request',
            'method' => 'POST',
            'content' => 'payload',
            'cookies' => [],
            'header' => null,
        ], $this->json($report, 1));
        self::assertSame('', $report['stdout']);
    }

    public function testResettableServicesAreResetBetweenRequests(): void
    {
        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/login/ada'],
            ['method' => 'GET', 'uri' => '/me'],
        ]);

        self::assertSame(['me' => 'ada'], $this->json($report, 0));
        self::assertSame(['me' => null, 'session' => null], $this->json($report, 1));
    }

    public function testTheSessionFollowsItsCookieOnly(): void
    {
        $first = $this->serve([['method' => 'GET', 'uri' => '/login/ada']]);
        $cookie = $this->response($first, 0)['headers']['set-cookie'][0] ?? '';
        self::assertMatchesRegularExpression('/^PHPSESSID=([a-z0-9]+);/', $cookie);
        $session = explode(';', $cookie)[0];

        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/me', 'headers' => ['Cookie' => $session]],
            ['method' => 'GET', 'uri' => '/me'],
        ]);

        self::assertSame(['me' => null, 'session' => 'ada'], $this->json($report, 0));
        self::assertSame(['me' => null, 'session' => null], $this->json($report, 1));
    }

    public function testUploadsReachTheApplicationAsValidFiles(): void
    {
        $directory = sys_get_temp_dir();
        $one = (string) tempnam($directory, 'pam-upload');
        $two = (string) tempnam($directory, 'pam-upload');
        file_put_contents($one, 'first');
        file_put_contents($two, 'second');

        try {
            // what PAM puts in $_FILES: a single file and a field with []
            $report = $this->serve([[
                'method' => 'POST',
                'uri' => '/upload',
                'post' => ['field' => 'value'],
                'files' => [
                    'doc' => ['name' => 'a.txt', 'full_path' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => $one, 'error' => 0, 'size' => 5],
                    'many' => [
                        'name' => ['b.txt', ''],
                        'full_path' => ['b.txt', ''],
                        'type' => ['text/plain', ''],
                        'tmp_name' => [$two, ''],
                        'error' => [0, \UPLOAD_ERR_NO_FILE],
                        'size' => [6, 0],
                    ],
                ],
            ]]);
        } finally {
            @unlink($one);
            @unlink($two);
        }

        self::assertSame([
            'files' => [
                'doc/0' => [true, 'a.txt', 'first'],
                // the empty slot is dropped by Symfony's FileBag, as under PHP-FPM
                'many/0' => [true, 'b.txt', 'second'],
            ],
            'field' => 'value',
        ], $this->json($report, 0));
    }

    public function testStreamedResponsesAreStreamedAndTerminateRunsAfterTheBody(): void
    {
        $report = $this->serve([['method' => 'GET', 'uri' => '/stream']]);
        $response = $this->response($report, 0);

        self::assertSame(200, $response['status']);
        self::assertSame(['text/plain; charset=UTF-8'], $response['headers']['content-type'] ?? null);
        self::assertSame('', $response['body']);
        self::assertSame('one two three', implode('', $response['chunks']));
        self::assertSame(['/stream after the body'], $response['terminated']);
        self::assertSame(0, $response['level']);
    }

    public function testFilesAreStreamedAndHeadHasNoBody(): void
    {
        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/file'],
            ['method' => 'HEAD', 'uri' => '/file'],
            ['method' => 'GET', 'uri' => '/file', 'headers' => ['Range' => 'bytes=5-']],
        ]);

        self::assertSame("file body\n", implode('', $this->response($report, 0)['chunks']));
        self::assertSame(['10'], $this->response($report, 0)['headers']['content-length'] ?? null);

        $head = $this->response($report, 1);
        self::assertSame(200, $head['status']);
        self::assertSame(['10'], $head['headers']['content-length'] ?? null);
        self::assertSame('', $head['body']);
        self::assertSame([], $head['chunks']);

        $range = $this->response($report, 2);
        self::assertSame(206, $range['status']);
        self::assertSame("body\n", implode('', $range['chunks']));
    }

    public function testOutputEchoedByAControllerPrecedesTheBody(): void
    {
        $report = $this->serve([['method' => 'GET', 'uri' => '/echo']]);
        $response = $this->response($report, 0);

        self::assertSame('echoed returned', $response['body']);
        self::assertArrayNotHasKey('content-length', $response['headers']);
    }

    public function testCookiesAndEmptyResponses(): void
    {
        $response = $this->response($this->serve([['method' => 'GET', 'uri' => '/cookie']]), 0);

        self::assertSame(204, $response['status']);
        self::assertSame(['a=1; path=/; httponly; samesite=lax', 'b=2; path=/; httponly; samesite=lax'], $response['headers']['set-cookie'] ?? null);
        self::assertSame('', $response['body']);
    }

    public function testSessionSettingsOfOneRequestDoNotReachTheNext(): void
    {
        // cookie_secure: auto sets session.cookie_secure for an HTTPS request
        // only, counting on PHP to restore the ini setting when it ends
        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/login/ada'],
            ['method' => 'GET', 'uri' => '/login/ada', 'https' => true],
            ['method' => 'GET', 'uri' => '/login/ada'],
        ]);

        $cookies = [];
        foreach ([0, 1, 2] as $index) {
            $cookie = $this->response($report, $index)['headers']['set-cookie'][0] ?? '';
            self::assertStringStartsWith('PHPSESSID=', $cookie);
            $cookies[] = 1 === preg_match('/;\s*secure(;|$)/i', $cookie);
        }
        self::assertSame([false, true, false], $cookies, 'an HTTP request after an HTTPS one got a Secure session cookie');
    }

    public function testAnExceptionIsTheApplicationsErrorPageAndTheWorkerGoesOn(): void
    {
        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/boom'],
            ['method' => 'GET', 'uri' => '/missing'],
            ['method' => 'GET', 'uri' => '/me'],
        ]);

        $error = $this->response($report, 0);
        self::assertSame(500, $error['status']);
        self::assertNull($error['error']);
        self::assertStringContainsString('Internal Server Error', $error['body']);
        self::assertStringNotContainsString('boom', $error['body']);
        self::assertSame(['/boom'], $error['terminated']);

        self::assertSame(404, $this->response($report, 1)['status']);
        self::assertSame(['me' => null, 'session' => null], $this->json($report, 2));
        self::assertSame(1, $report['boots'] ?? null);
    }

    public function testDebugModeShowsTheException(): void
    {
        $report = $this->serve([['method' => 'GET', 'uri' => '/boom']], ['APP_ENV' => 'dev', 'APP_DEBUG' => '1']);

        self::assertSame(500, $this->response($report, 0)['status']);
        self::assertStringContainsString('boom', $this->response($report, 0)['body']);
    }

    public function testTheRemoteAddrTrustedProxyIsEachRequestsPeer(): void
    {
        // trusted_proxies: REMOTE_ADDR with a kernel booted before any request
        // has a peer: Symfony resolves it again for each main request
        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/client', 'remote' => '10.0.0.1', 'headers' => ['X-Forwarded-For' => '203.0.113.7']],
            ['method' => 'GET', 'uri' => '/client', 'remote' => '10.0.0.2', 'headers' => ['X-Forwarded-For' => '198.51.100.9']],
            ['method' => 'GET', 'uri' => '/client', 'remote' => '192.0.2.4'],
        ]);

        self::assertSame(1, $report['bootsBeforeRequests'] ?? null);
        self::assertSame(['client' => '203.0.113.7'], $this->json($report, 0));
        self::assertSame(['client' => '198.51.100.9'], $this->json($report, 1));
        self::assertSame(['client' => '192.0.2.4'], $this->json($report, 2));
    }

    public function testEachRequestHasItsOwnMemoryPeak(): void
    {
        $report = $this->serve([
            ['method' => 'GET', 'uri' => '/peak?allocate=1'],
            ['method' => 'GET', 'uri' => '/peak'],
        ]);

        /** @var array{allocated: int, peak: int} $big */
        $big = $this->json($report, 0);
        /** @var array{allocated: int, peak: int} $small */
        $small = $this->json($report, 1);
        self::assertSame(16 << 20, $big['allocated']);
        self::assertGreaterThan(16 << 20, $big['peak']);
        self::assertLessThan($big['peak'] - (8 << 20), $small['peak'], 'the peak of the previous request leaked into the next one');
    }

    /**
     * @param list<array<string, mixed>> $requests
     * @param array<string, string>      $environment
     *
     * @return Report
     */
    private function serve(array $requests, array $environment = []): array
    {
        $variables = getenv();
        unset($variables['APP_RUNTIME'], $variables['APP_RUNTIME_OPTIONS']);
        $variables = array_merge($variables, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0'], $environment);

        $command = [Pam::binary(), __DIR__.'/Fixtures/serve.php', json_encode($requests, \JSON_THROW_ON_ERROR)];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__), $variables);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $errors.$output);

        // the report is the last line; before it, what reached the worker's stdout
        $split = strrpos($output, "\n");
        self::assertNotFalse($split, $output);

        /** @var Report $report */
        $report = json_decode(substr($output, $split + 1), true, 512, \JSON_THROW_ON_ERROR);
        $report['stdout'] = substr($output, 0, $split);
        $report['stderr'] = $errors;

        return $report;
    }

    /**
     * @param Report $report
     *
     * @return Response
     */
    private function response(array $report, int $index): array
    {
        $response = $report['responses'][$index] ?? null;
        self::assertIsArray($response, $report['stderr']);

        return $response;
    }

    /**
     * @param Report $report
     */
    private function json(array $report, int $index): mixed
    {
        $response = $this->response($report, $index);
        self::assertNull($response['error'], (string) $response['error']);

        return json_decode($response['body'], true, 512, \JSON_THROW_ON_ERROR);
    }
}
