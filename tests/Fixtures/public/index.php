<?php

use Pam\SymfonyRuntime\Tests\Fixtures\Kernel;

require_once dirname(__DIR__, 3).'/vendor/autoload_runtime.php';

return static function (array $context): Kernel {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
