<?php

namespace App\Controller;

use App\Entity\Note;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

final class E2eController
{
    /**
     * The registry, not EntityManagerInterface: Symfony's services_resetter
     * only resets services already created, and DoctrineBundle reopens a
     * closed entity manager from the registry's reset (see the README).
     */
    public function __construct(private readonly ManagerRegistry $doctrine)
    {
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->doctrine->getManager();
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }

    #[Route('/notes', methods: ['POST'])]
    public function add(Request $request): JsonResponse
    {
        $this->entityManager()->persist(new Note($request->getContent()));
        try {
            $this->entityManager()->flush();
        } catch (UniqueConstraintViolationException) {
            // the entity manager is closed now; kernel.reset must give the next request a new one
            return new JsonResponse(['error' => 'duplicate', 'open' => $this->entityManager()->isOpen()], 409);
        }

        return new JsonResponse(['count' => $this->entityManager()->getRepository(Note::class)->count()], 201);
    }

    #[Route('/notes', methods: ['GET'])]
    public function count(): JsonResponse
    {
        return new JsonResponse(['count' => $this->entityManager()->getRepository(Note::class)->count(), 'open' => $this->entityManager()->isOpen(), 'managed' => $this->entityManager()->getUnitOfWork()->size()]);
    }

    #[Route('/whoami')]
    public function whoami(Security $security): JsonResponse
    {
        return new JsonResponse(['user' => $security->getUser()?->getUserIdentifier(), 'pid' => getmypid()]);
    }

    #[Route('/session/{value}', defaults: ['value' => null])]
    public function session(Request $request, ?string $value): JsonResponse
    {
        $session = $request->getSession();
        if (null !== $value) {
            $session->set('value', $value);
        }

        return new JsonResponse(['value' => $session->get('value')]);
    }

    #[Route('/upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        $file = $request->files->get('file');

        return new JsonResponse(['valid' => $file?->isValid(), 'name' => $file?->getClientOriginalName(), 'sha1' => $file ? sha1_file($file->getPathname()) : null]);
    }

    #[Route('/stream')]
    public function stream(): StreamedResponse
    {
        return new StreamedResponse(static function (): void {
            for ($i = 1; $i <= 3; ++$i) {
                echo "line {$i}\n";
                flush();
            }
        }, 200, ['Content-Type' => 'text/plain']);
    }

    /** A controller that waits on PAM's asynchronous API (the request Fiber suspends). */
    #[Route('/async')]
    public function async(): JsonResponse
    {
        echo 'echoed ';
        $started = microtime(true);
        \Pam\Async\delay(0.05);

        // microtime() is the wall clock, not the loop's timer clock: a 50 ms
        // wait has read as 49.x ms on CI. Anything near 50 ms still proves the
        // Fiber was suspended rather than the wait skipped.
        return new JsonResponse(['waited' => microtime(true) - $started >= 0.04]);
    }

    #[Route('/boom')]
    public function boom(): Response
    {
        throw new \RuntimeException('boom');
    }
}
