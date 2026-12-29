<?php

namespace App\Command;

use App\Entity\Post;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Creates the SQLite database the /db route reads: run.sh calls it once, before any server starts. */
#[AsCommand(name: 'app:bench-seed')]
final class BenchSeedCommand
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $tool = new SchemaTool($this->em);
        $metadata = [$this->em->getClassMetadata(Post::class)];
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        for ($id = 1; $id <= 1000; ++$id) {
            $this->em->persist(new Post($id, 'Post number '.$id, 'post-number-'.$id, round(sin($id) * 100, 2)));
        }
        $this->em->flush();
        $output->writeln('1000 posts');

        return Command::SUCCESS;
    }
}
