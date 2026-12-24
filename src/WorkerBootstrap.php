<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime;

use Symfony\Component\Runtime\RunnerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

/**
 * Starts a Symfony front controller in a PAM worker, the way the
 * vendor/autoload_runtime.php that symfony/runtime generates does: the same
 * runtime class and options (APP_RUNTIME, APP_RUNTIME_OPTIONS and the
 * "extra.runtime" section of composer.json), resolved arguments, and the
 * runner of the application the front controller returns.
 *
 * @internal used by bin/pam-symfony-worker.php
 */
final class WorkerBootstrap
{
    public static function run(string $frontController, string $composerJson): int
    {
        return self::runner($frontController, $composerJson)->run();
    }

    /**
     * The runner of the application the front controller returns.
     */
    public static function runner(string $frontController, string $composerJson): RunnerInterface
    {
        [$class, $options] = self::runtime($composerJson);

        // what a web server sets for the front controller; requests keep them
        $_SERVER['SCRIPT_FILENAME'] = $frontController;
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/'.basename($frontController);

        $app = (static fn (string $file): mixed => require $file)($frontController);
        if (!\is_object($app) || !\is_callable($app)) {
            throw new ConfigurationException(\sprintf('%s returned "%s"; a front controller served by symfony/runtime returns a closure.', $frontController, get_debug_type($app)));
        }

        // options come untyped from composer.json and APP_RUNTIME_OPTIONS, as in
        // symfony/runtime's autoload_runtime.php; SymfonyRuntime checks those it reads
        // @phpstan-ignore argument.type
        $runtime = new $class($options);
        [$app, $arguments] = $runtime->getResolver($app)->resolve();

        $application = $app(...$arguments);
        if (null !== $application && !\is_object($application)) {
            throw new ConfigurationException(\sprintf('The closure of %s returned "%s"; PAM serves an HttpKernelInterface or a Response.', $frontController, get_debug_type($application)));
        }

        return $runtime->getRunner($application);
    }

    /**
     * The runtime class and options symfony/runtime would use for this project.
     *
     * @return array{class-string<Runtime>, array<string, mixed>}
     */
    public static function runtime(string $composerJson): array
    {
        $extra = self::extra($composerJson);

        $class = $_SERVER['APP_RUNTIME'] ?? $_ENV['APP_RUNTIME'] ?? $extra['class'] ?? null;
        if (null === $class || (\is_string($class) && SymfonyRuntime::class === ltrim($class, '\\'))) {
            $class = Runtime::class;
        }
        if (!\is_string($class) || !is_a($class, Runtime::class, true)) {
            throw new ConfigurationException(\sprintf('The runtime class "%s" (APP_RUNTIME or "extra.runtime.class" in composer.json) does not extend %s, so it cannot serve requests from PAM workers.', \is_string($class) ? $class : get_debug_type($class), Runtime::class));
        }
        $_SERVER['APP_RUNTIME'] = $class;

        $options = $_SERVER['APP_RUNTIME_OPTIONS'] ?? $_ENV['APP_RUNTIME_OPTIONS'] ?? [];
        if (\is_string($options)) {
            try {
                $options = json_decode($options, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new ConfigurationException('APP_RUNTIME_OPTIONS is not valid JSON: '.$e->getMessage(), 0, $e);
            }
        }
        if (!\is_array($options)) {
            throw new ConfigurationException(\sprintf('APP_RUNTIME_OPTIONS must be a JSON object, "%s" given.', get_debug_type($options)));
        }

        $relative = $extra['project_dir'] ?? '';
        $projectDir = \is_string($relative) ? realpath(\dirname($composerJson).'/'.$relative) : false;
        if (false === $projectDir) {
            throw new ConfigurationException(\sprintf('The "extra.runtime.project_dir" of %s does not exist.', $composerJson));
        }
        unset($extra['class'], $extra['autoload_template'], $extra['project_dir']);

        /** @var array<string, mixed> $options */
        $options += $extra + ['project_dir' => $projectDir];
        $_SERVER['APP_RUNTIME_OPTIONS'] = $options;

        return [$class, $options];
    }

    /**
     * @return array<string, mixed>
     */
    private static function extra(string $composerJson): array
    {
        if (!is_file($composerJson)) {
            return [];
        }

        try {
            $manifest = json_decode((string) file_get_contents($composerJson), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ConfigurationException(\sprintf('%s is not valid JSON: %s', $composerJson, $e->getMessage()), 0, $e);
        }

        $extra = \is_array($manifest) && \is_array($manifest['extra'] ?? null) ? ($manifest['extra']['runtime'] ?? []) : [];

        // "extra.runtime": false turns the generated autoload_runtime.php off, not the runtime
        /** @var array<string, mixed> */
        return \is_array($extra) ? $extra : [];
    }
}
