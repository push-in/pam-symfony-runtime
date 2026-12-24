<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests\Fixtures;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records kernel.terminate, and whether the streamed body had been sent by then.
 */
final class TerminateRecorder
{
    /** @var list<string> */
    public static array $events = [];

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        self::$events[] = $event->getRequest()->getPathInfo().(ProbeController::$streamed ? ' after the body' : '');
    }
}
