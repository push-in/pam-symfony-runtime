<?php

declare(strict_types=1);

namespace Pam\SymfonyRuntime\Tests\Fixtures;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

final class ProbeController
{
    public static bool $streamed = false;

    public function __construct(private readonly Visitor $visitor)
    {
    }

    #[Route('/login/{name}')]
    public function login(string $name, Request $request): JsonResponse
    {
        $this->visitor->name = $name;
        $request->getSession()->set('name', $name);

        return new JsonResponse(['me' => $this->visitor->name]);
    }

    #[Route('/me')]
    public function me(Request $request): JsonResponse
    {
        return new JsonResponse([
            'me' => $this->visitor->name,
            'session' => $request->hasPreviousSession() ? $request->getSession()->get('name') : null,
        ]);
    }

    #[Route('/request')]
    public function request(Request $request): JsonResponse
    {
        return new JsonResponse([
            'boots' => Kernel::$boots,
            'mode' => $_SERVER['APP_RUNTIME_MODE'] ?? null,
            'query' => $request->query->all(),
            'host' => $request->getHttpHost(),
            'baseUrl' => $request->getBaseUrl(),
            'pathInfo' => $request->getPathInfo(),
            'method' => $request->getMethod(),
            'content' => $request->getContent(),
            'cookies' => $request->cookies->all(),
            'header' => $request->headers->get('x-probe'),
        ]);
    }

    #[Route('/upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        $files = [];
        foreach ($request->files->all() as $name => $file) {
            foreach (\is_array($file) ? $file : [$file] as $key => $one) {
                \assert($one instanceof UploadedFile || null === $one);
                $files[$name.'/'.$key] = $one ? [$one->isValid(), $one->getClientOriginalName(), (string) file_get_contents($one->getPathname())] : null;
            }
        }

        return new JsonResponse(['files' => $files, 'field' => $request->request->get('field')]);
    }

    #[Route('/stream')]
    public function stream(): StreamedResponse
    {
        self::$streamed = false;

        return new StreamedResponse(static function (): void {
            foreach (['one ', 'two ', 'three'] as $chunk) {
                echo $chunk;
                flush();
            }
            self::$streamed = true;
        }, 200, ['Content-Type' => 'text/plain']);
    }

    #[Route('/file')]
    public function file(): BinaryFileResponse
    {
        return new BinaryFileResponse(__DIR__.'/public/file.txt');
    }

    #[Route('/echo')]
    public function echo(): Response
    {
        echo 'echoed ';

        // a length that the echoed output would make wrong
        return new Response('returned', 200, ['Content-Length' => '8']);
    }

    #[Route('/cookie')]
    public function cookie(): Response
    {
        $response = new Response('', 204);
        $response->headers->setCookie(Cookie::create('a', '1'));
        $response->headers->setCookie(Cookie::create('b', '2'));

        return $response;
    }

    #[Route('/client')]
    public function client(Request $request): JsonResponse
    {
        return new JsonResponse(['client' => $request->getClientIp()]);
    }

    #[Route('/peak')]
    public function peak(Request $request): JsonResponse
    {
        // 16 MiB that only this request needs
        $allocated = $request->query->has('allocate') ? \strlen(str_repeat('x', 16 << 20)) : 0;

        return new JsonResponse(['allocated' => $allocated, 'peak' => memory_get_peak_usage()]);
    }

    #[Route('/boom')]
    public function boom(): Response
    {
        throw new \RuntimeException('boom');
    }
}
