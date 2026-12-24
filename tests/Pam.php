<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests;

use PHPUnit\Framework\Assert;

final class Pam
{
    /**
     * The pam binary the tests run: PAM_BINARY, or pam on the PATH.
     */
    public static function binary(): string
    {
        $configured = getenv('PAM_BINARY');
        if (\is_string($configured) && '' !== $configured) {
            return $configured;
        }

        foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ('' !== $directory && is_executable($directory.'/pam')) {
                return $directory.'/pam';
            }
        }

        Assert::fail('These tests run PHP inside PAM: put pam on the PATH or set PAM_BINARY.');
    }
}
