<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests;

use Pam\SymfonyRuntime\Runtime;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Runtime\Runner\Symfony\HttpKernelRunner;
use Symfony\Component\Runtime\Runner\Symfony\ResponseRunner;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[BackupGlobals(true)]
final class RuntimeTest extends TestCase
{
    public function testOutsidePamSymfonysRunnersServeTheApplication(): void
    {
        $runtime = new Runtime(['disable_dotenv' => true, 'error_handler' => false]);

        self::assertFalse(Runtime::insidePam());
        self::assertInstanceOf(HttpKernelRunner::class, $runtime->getRunner($this->createStub(HttpKernelInterface::class)));
        self::assertInstanceOf(ResponseRunner::class, $runtime->getRunner(new Response()));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function sapis(): iterable
    {
        yield 'pam start worker' => ['pam', true];
        yield 'pam <script> and PAM up to 2.2.44' => ['embed', true];
        yield 'cli' => ['cli', false];
        yield 'php-fpm' => ['fpm-fcgi', false];
        yield 'frankenphp' => ['frankenphp', false];
    }

    #[DataProvider('sapis')]
    public function testPamIsRecognisedByItsSapiNames(string $sapi, bool $pam): void
    {
        self::assertSame($pam, Runtime::isPamSapi($sapi));
    }

    public function testHostAndPortComeFromTheEnvironment(): void
    {
        $_SERVER['PAM_HOST'] = '0.0.0.0';
        $_SERVER['PAM_PORT'] = '9000';

        $options = (new \ReflectionProperty(Runtime::class, 'options'))->getValue(new Runtime(['disable_dotenv' => true, 'error_handler' => false]));

        self::assertIsArray($options);
        self::assertSame('0.0.0.0', $options['host']);
        self::assertSame(9000, $options['port']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'port zero' => [['port' => 0], 'The "port" runtime option must be an integer between 1 and 65535, "0" given.'];
        yield 'port text' => [['port' => 'http'], 'The "port" runtime option must be an integer between 1 and 65535, "http" given.'];
        yield 'port too big' => [['port' => 65536], 'The "port" runtime option must be an integer between 1 and 65535, "65536" given.'];
        yield 'empty host' => [['host' => ''], 'The "host" runtime option must be a non-empty string, "string" given.'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsAreRefused(array $options, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        // invalid on purpose
        // @phpstan-ignore argument.type
        new Runtime($options + ['disable_dotenv' => true]);
    }
}
