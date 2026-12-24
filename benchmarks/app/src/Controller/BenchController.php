<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The controller benchmarks/run.sh serves with every runtime it compares: the
 * same code runs under PHP-FPM, FrankenPHP's worker mode and pam-symfony-runtime.
 */
final class BenchController
{
    /** How the runtime serves this request: run.sh checks it before measuring. */
    #[Route('/mode')]
    public function mode(): Response
    {
        return new Response((string) ($_SERVER['APP_RUNTIME_MODE'] ?? ''));
    }

    /**
     * Not timed: the PHP settings this worker really runs with, which run.sh
     * records for every runtime and requires to match before timing anything.
     */
    #[Route('/settings')]
    public function settings(): JsonResponse
    {
        $status = \function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        $flag = static fn (string $name): bool => filter_var(\ini_get($name), \FILTER_VALIDATE_BOOLEAN);

        return new JsonResponse([
            'php' => \PHP_VERSION,
            'sapi' => \PHP_SAPI,
            'opcache' => $status['opcache_enabled'] ?? false,
            'jit' => \ini_get('opcache.jit'),
            'jit_on' => $status['jit']['on'] ?? false,
            'jit_buffer_size' => $status['jit']['buffer_size'] ?? 0,
            'validate_timestamps' => $flag('opcache.validate_timestamps'),
            'memory_limit' => \ini_get('memory_limit'),
            'realpath_cache_size' => \ini_get('realpath_cache_size'),
            'extensions' => \count(get_loaded_extensions()),
        ]);
    }

    /** Plain JSON, the floor of what a Symfony route costs. */
    #[Route('/')]
    public function hello(): JsonResponse
    {
        return new JsonResponse(['hello' => 'world']);
    }

    /** A route parameter, a query parameter and a header. */
    #[Route('/users/{id}', requirements: ['id' => '\d+'])]
    public function user(int $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'id' => $id,
            'fields' => $request->query->get('fields'),
            'agent' => $request->headers->get('User-Agent'),
        ]);
    }

    /** A page of 50 records built and encoded per request, like an API listing. */
    #[Route('/posts')]
    public function posts(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page'));
        $posts = [];
        for ($i = 1; $i <= 50; ++$i) {
            $id = ($page - 1) * 50 + $i;
            $posts[] = [
                'id' => $id,
                'title' => 'Post number '.$id,
                'slug' => 'post-number-'.$id,
                'tags' => ['symfony', 'php', 'benchmark'],
                'score' => round(sin($id) * 100, 2),
            ];
        }

        return new JsonResponse(['page' => $page, 'data' => $posts]);
    }
}
