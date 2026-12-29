<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Entity;

use Doctrine\ORM\Mapping as ORM;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The tenant aggregate: a company that uses this installation. Its id is what every row that belongs to it carries.
 *
 * One use case creates it and keeps its name apart from every other one's.
 */
#[ORM\Entity]
#[ORM\Table(name: 'organization')]
final class Organization extends AggregateRoot
{
    private const int MAX_NAME_LENGTH = 255;

    /** One character somebody can see: no space, control, format or filler, nor the blank braille pattern. */
    private const string VISIBLE = '/[^\s\p{Z}\p{C}\p{DI}\x{2800}]/u';

    private function __construct(
        string $id,
        #[ORM\Column]
        #[Assert\NotBlank]
        #[Assert\Length(max: self::MAX_NAME_LENGTH)]
        #[Assert\Regex(pattern: self::VISIBLE, message: 'The name has nothing in it that can be seen.')]
        private readonly string $name,
    ) {
        parent::__construct();

        $this->id = $id;
    }

    public static function provision(string $id, string $name): self
    {
        return new self($id, \trim($name));
    }

    public function name(): string
    {
        return $this->name;
    }
}
