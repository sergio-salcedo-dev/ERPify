<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Doctrine\ORM\Mapping\Entity;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\OrganizationPerson;
use ReflectionClass;

/**
 * Tells the mapped classes that hold rows from those that do not: an abstract class backs no table, and a view holds
 * nothing of its own.
 *
 * @internal test support
 */
final readonly class TableEntities
{
    /**
     * The classes mapped over a view, each with the view. Nobody's id rests in one: the tables it reads are classified
     * on their own. The gate asks the migrations that each is one.
     */
    public const array MAPPED_VIEWS = [OrganizationPerson::class => OrganizationPerson::VIEW];

    /** @param ReflectionClass<object> $class */
    public static function includes(ReflectionClass $class): bool
    {
        return !$class->isAbstract()
            && !\array_key_exists($class->getName(), self::MAPPED_VIEWS)
            && [] !== $class->getAttributes(Entity::class);
    }
}
