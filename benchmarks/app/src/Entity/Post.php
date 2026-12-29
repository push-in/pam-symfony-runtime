<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A row of the SQLite table the /db route reads through the ORM. */
#[ORM\Entity]
#[ORM\Table(name: 'post')]
class Post
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column(length: 120)]
        public string $title,
        #[ORM\Column(length: 120)]
        public string $slug,
        #[ORM\Column]
        public float $score,
    ) {
    }
}
