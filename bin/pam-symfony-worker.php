<?php

declare(strict_types=1);

/*
 * The script `pam start` runs in every PAM worker: it does what Symfony's
 * vendor/autoload_runtime.php does for public/index.php, with this package's
 * runtime. PAM loads the project's Composer autoloader before any script, and
 * autoload_runtime.php then returns at once (it takes an autoloader already
 * loaded for an include from another front controller), so the front
 * controller cannot be given to `pam start` itself.
 */

use Pam\SymfonyRuntime\WorkerBootstrap;

if (!class_exists(\Pam\Http\Server::class)) {
    fwrite(STDERR, "pam-symfony: run this script with PAM (vendor/bin/pam-symfony start).\n");

    exit(64);
}

$environment = static function (string $name): ?string {
    $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

    return is_string($value) && $value !== '' ? $value : null;
};

$project = $environment('PAM_SYMFONY_PROJECT_DIR') ?? getcwd();
$frontController = $environment('PAM_SYMFONY_FRONT_CONTROLLER') ?? $project.'/public/index.php';
if (!is_string($project) || !is_file($frontController)) {
    fwrite(STDERR, "pam-symfony: cannot find the front controller {$frontController}; run from the project directory or set PAM_SYMFONY_FRONT_CONTROLLER.\n");

    exit(66);
}

// PAM loads the Composer autoloader nearest to this script, which is the
// project's when the package is installed in its vendor/. Loading the
// project's here in every case keeps the front controller's
// autoload_runtime.php from booting the application itself (and exiting) when
// another one was loaded, as with a symlinked path repository.
$manifest = is_file($project.'/composer.json') ? json_decode((string) file_get_contents($project.'/composer.json'), true) : null;
$vendor = is_array($manifest) && is_array($manifest['config'] ?? null) && is_string($manifest['config']['vendor-dir'] ?? null)
    ? $manifest['config']['vendor-dir']
    : 'vendor';
$autoload = (str_starts_with($vendor, '/') ? $vendor : $project.'/'.$vendor).'/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "pam-symfony: Composer's autoloader was not found at {$autoload}. Did you run composer install?\n");

    exit(66);
}

require_once $autoload;

try {
    exit(WorkerBootstrap::run((string) realpath($frontController), $project.'/composer.json'));
} catch (\Pam\SymfonyRuntime\ConfigurationException $e) {
    fwrite(STDERR, 'pam-symfony: '.$e->getMessage()."\n");

    exit(78);
}
