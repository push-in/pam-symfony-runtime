<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests\Fixtures;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Who signed in during the current request: kernel.reset must clear it
 * before the next one.
 */
final class Visitor implements ResetInterface
{
    public ?string $name = null;

    public function reset(): void
    {
        $this->name = null;
    }
}
