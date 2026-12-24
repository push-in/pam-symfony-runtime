<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime;

/**
 * The project cannot be served as configured (front controller, runtime
 * class or runtime options); the message says what to change.
 */
final class ConfigurationException extends \RuntimeException
{
}
