<?php

declare(strict_types=1);

/*
 * Starts tests/Fixtures/public/index.php the way bin/pam-symfony-worker.php
 * does, and serves the requests given as JSON in argv[1] the way a PAM worker
 * does, one after the other in this process. Prints what each request
 * produced as JSON, on the last line: what comes before it reached the
 * worker's stdout.
 */

use Pam\SymfonyRuntime\Runner;
use Pam\SymfonyRuntime\Tests\Fixtures\Kernel;
use Pam\SymfonyRuntime\Tests\Fixtures\TerminateRecorder;
use Pam\SymfonyRuntime\WorkerBootstrap;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

/** @var list<string> $argv */
/** @var list<array{method: string, uri: string, headers?: array<string, string>, body?: string, remote?: string, https?: bool, post?: array<string, string>, files?: array<string, array<string, mixed>>}> $requests */
$requests = json_decode($argv[1] ?? '[]', true, 512, JSON_THROW_ON_ERROR);

$report = ['sapi' => PHP_SAPI];

$runner = WorkerBootstrap::runner(__DIR__.'/public/index.php', dirname(__DIR__, 2).'/composer.json');
$report['runner'] = $runner::class;
if (!$runner instanceof Runner) {
    echo "\n".json_encode($report, JSON_THROW_ON_ERROR);

    exit(0);
}

$environment = $_SERVER;
// what PAM's worker has: somewhere writable for sessions, set before the
// runner boots, like a php.ini setting
$sessions = sys_get_temp_dir().'/pam-symfony-runtime-tests/sessions';
if (!is_dir($sessions)) {
    mkdir($sessions, 0o700, true);
}
ini_set('session.save_path', $sessions);
$runner->boot();
$report['bootsBeforeRequests'] = Kernel::$boots;

$responses = [];
foreach ($requests as $request) {
    // PAM builds each request's superglobals from scratch: no process environment
    $uri = $request['uri'];
    $parsed = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $parsed);
    $query = array_filter($parsed, 'is_string', ARRAY_FILTER_USE_KEY);
    $headers = $request['headers'] ?? [];
    $_SERVER = [
        'REQUEST_METHOD' => $request['method'],
        'REQUEST_URI' => $uri,
        'QUERY_STRING' => (string) parse_url($uri, PHP_URL_QUERY),
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'REMOTE_ADDR' => $request['remote'] ?? '127.0.0.1',
        'REQUEST_SCHEME' => ($request['https'] ?? false) ? 'https' : 'http',
        'HTTPS' => ($request['https'] ?? false) ? 'on' : 'off',
        'REQUEST_TIME_FLOAT' => microtime(true),
        'REQUEST_TIME' => time(),
    ];
    $pamHeaders = [];
    foreach ($headers as $name => $value) {
        $_SERVER['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        $pamHeaders[strtolower($name)] = [$value];
    }
    $_GET = $query;
    $_POST = $request['post'] ?? [];
    $_FILES = $request['files'] ?? [];
    $_COOKIE = [];
    parse_str(strtr($headers['Cookie'] ?? '', ['; ' => '&']), $_COOKIE);
    if (PHP_SESSION_ACTIVE === session_status()) {
        session_write_close();
    }
    $_SESSION = [];
    TerminateRecorder::$events = [];
    \Pam\SymfonyRuntime\Tests\Fixtures\ProbeController::$streamed = false;

    $response = new \Pam\Http\Response();
    try {
        $runner->handle(new \Pam\Http\Request($request['method'], (string) parse_url($uri, PHP_URL_PATH), $query, $pamHeaders, $request['body'] ?? ''), $response);
        $error = null;
    } catch (Throwable $throwable) {
        $error = $throwable::class.': '.$throwable->getMessage();
    }

    $responses[] = $response->export() + ['error' => $error, 'terminated' => TerminateRecorder::$events, 'level' => ob_get_level()];
}

$report['responses'] = $responses;
$report['boots'] = Kernel::$boots;
$report['runtime'] = $environment['APP_RUNTIME'] ?? null;
echo "\n".json_encode($report, JSON_THROW_ON_ERROR);
