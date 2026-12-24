<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests;

use Pam\SymfonyRuntime\ConfigurationException;
use Pam\SymfonyRuntime\Runtime;
use Pam\SymfonyRuntime\WorkerBootstrap;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Runtime\GenericRuntime;
use Symfony\Component\Runtime\SymfonyRuntime;

/**
 * The runtime class and options are the ones vendor/autoload_runtime.php
 * would use (symfony/runtime's Composer plugin and template).
 */
#[BackupGlobals(true)]
final class WorkerBootstrapTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        unset($_SERVER['APP_RUNTIME'], $_ENV['APP_RUNTIME'], $_SERVER['APP_RUNTIME_OPTIONS'], $_ENV['APP_RUNTIME_OPTIONS']);
        $this->directory = sys_get_temp_dir().'/pam-symfony-runtime-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/app', 0o777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/composer.json');
        @rmdir($this->directory.'/app');
        @rmdir($this->directory);
    }

    public function testWithoutConfigurationThisPackagesRuntimeServesTheProjectDirectory(): void
    {
        $this->manifest(['name' => 'acme/app']);

        self::assertSame([Runtime::class, ['project_dir' => realpath($this->directory)]], WorkerBootstrap::runtime($this->directory.'/composer.json'));
        self::assertSame(Runtime::class, $_SERVER['APP_RUNTIME']);
    }

    public function testExtraRuntimeOptionsAndProjectDirAreRead(): void
    {
        $this->manifest(['extra' => ['runtime' => ['project_dir' => 'app', 'dotenv_path' => '.env.local', 'autoload_template' => 'x.template', 'port' => 9000]]]);

        self::assertSame(
            [Runtime::class, ['dotenv_path' => '.env.local', 'port' => 9000, 'project_dir' => realpath($this->directory.'/app')]],
            WorkerBootstrap::runtime($this->directory.'/composer.json'),
        );
    }

    public function testTheEnvironmentWinsOverComposerJson(): void
    {
        $this->manifest(['extra' => ['runtime' => ['port' => 9000, 'host' => '0.0.0.0']]]);
        $_SERVER['APP_RUNTIME_OPTIONS'] = '{"port": 9100}';

        [, $options] = WorkerBootstrap::runtime($this->directory.'/composer.json');

        self::assertSame(9100, $options['port']);
        self::assertSame('0.0.0.0', $options['host']);
    }

    public function testSymfonysDefaultRuntimeMeansThisOne(): void
    {
        $this->manifest(['extra' => ['runtime' => ['class' => SymfonyRuntime::class]]]);

        self::assertSame(Runtime::class, WorkerBootstrap::runtime($this->directory.'/composer.json')[0]);
    }

    public function testASubclassIsKept(): void
    {
        $_SERVER['APP_RUNTIME'] = Fixtures\CustomRuntime::class;
        $this->manifest([]);

        self::assertSame(Fixtures\CustomRuntime::class, WorkerBootstrap::runtime($this->directory.'/composer.json')[0]);
    }

    public function testAnotherRuntimeIsRefused(): void
    {
        $this->manifest(['extra' => ['runtime' => ['class' => GenericRuntime::class]]]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('The runtime class "Symfony\Component\Runtime\GenericRuntime" (APP_RUNTIME or "extra.runtime.class" in composer.json) does not extend Pam\SymfonyRuntime\Runtime');

        WorkerBootstrap::runtime($this->directory.'/composer.json');
    }

    public function testInvalidOptionsAreReported(): void
    {
        $this->manifest([]);
        $_SERVER['APP_RUNTIME_OPTIONS'] = '{port';

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('APP_RUNTIME_OPTIONS is not valid JSON');

        WorkerBootstrap::runtime($this->directory.'/composer.json');
    }

    public function testAMissingProjectDirIsReported(): void
    {
        $this->manifest(['extra' => ['runtime' => ['project_dir' => 'missing']]]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('The "extra.runtime.project_dir" of');

        WorkerBootstrap::runtime($this->directory.'/composer.json');
    }

    public function testAFrontControllerThatReturnsNoClosureIsReported(): void
    {
        $this->manifest([]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('returned "int"; a front controller served by symfony/runtime returns a closure.');

        WorkerBootstrap::runner(__DIR__.'/Fixtures/project/returns-int.php', $this->directory.'/composer.json');
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function manifest(array $manifest): void
    {
        file_put_contents($this->directory.'/composer.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
    }
}
