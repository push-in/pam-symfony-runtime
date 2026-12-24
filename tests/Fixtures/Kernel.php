<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests\Fixtures;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A small application with what crosses requests in a worker: a resettable
 * service, a session, uploads, streamed and file responses, output echoed
 * by a controller, and kernel.terminate.
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public static int $boots = 0;

    public function boot(): void
    {
        if (!$this->booted) {
            ++self::$boots;
        }

        parent::boot();
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/pam-symfony-runtime-tests/'.$this->environment.'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/pam-symfony-runtime-tests/'.$this->environment.'/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => false,
            'http_method_override' => false,
            'session' => ['handler_id' => null, 'storage_factory_id' => 'session.storage.factory.native'],
            'router' => ['utf8' => true],
            // behind a proxy whose address is not known in advance
            'trusted_proxies' => 'REMOTE_ADDR',
            'trusted_headers' => ['x-forwarded-for'],
        ]);

        $container->services()
            ->defaults()->autowire()->autoconfigure()
            ->set(Visitor::class)->public()
            ->set(TerminateRecorder::class)
            ->set(ProbeController::class)->public()->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(ProbeController::class, 'attribute');
    }
}
