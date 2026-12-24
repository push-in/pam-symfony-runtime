<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BenchController
{
    /** How the runtime serves this request: run.sh checks it before measuring. */
    #[Route('/mode')]
    public function mode(): Response
    {
        return new Response((string) ($_SERVER['APP_RUNTIME_MODE'] ?? ''));
    }

    /** The framework's own cost: routing, the kernel events, a JSON response. */
    #[Route('/hello')]
    public function hello(): JsonResponse
    {
        return new JsonResponse(['hello' => 'world']);
    }

    /** Some application work per request: 200 records built, sorted and encoded. */
    #[Route('/work')]
    public function work(Request $request): JsonResponse
    {
        $seed = (int) $request->query->get('seed', 7);
        $records = [];
        for ($i = 0; $i < 200; ++$i) {
            $records[] = ['id' => $i, 'name' => 'item-'.(($i * 7919 + $seed) % 1000), 'score' => ($i * 31 + $seed) % 97, 'tags' => ['a', 'b', (string) ($i % 5)]];
        }
        usort($records, static fn (array $a, array $b): int => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);

        return new JsonResponse(['count' => \count($records), 'top' => \array_slice($records, 0, 20)]);
    }
}
