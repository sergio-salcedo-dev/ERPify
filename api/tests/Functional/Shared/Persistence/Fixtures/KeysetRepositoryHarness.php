<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds a keyset repository as the container would wire it, except that the manager or connection it
 * authors its base query on records the first text read off every query builder it creates, and drives the
 * repository's one search method. Shared by the gates that read what a keyset repository asks of its store.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class KeysetRepositoryHarness
{
    public function __construct(
        private ContainerInterface $container,
        private QueryTextReads $reads,
        private ReadRecordingConnection $connection,
    ) {
    }

    /**
     * The repository as the container would wire it, except that the manager or connection it authors its
     * base query on is the recording one.
     *
     * @param class-string $class
     */
    public function build(string $class): object
    {
        $arguments = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $this->classOf($parameter);

            $arguments[] = match (true) {
                EntityManagerInterface::class === $type => new ReadRecordingEntityManager(
                    $this->entityManager(),
                    $this->reads,
                ),
                Connection::class === $type => $this->connection,
                $this->container->has($type) => $this->container->get($type),
                default => $this->build($type),
            };
        }

        return new $class(...$arguments);
    }

    public function searchMethodOf(object $repository): ReflectionMethod
    {
        $searches = \array_values(\array_filter(
            (new ReflectionClass($repository))->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $method): bool => \in_array(
                SearchCriteria::class,
                \array_map($this->typeOf(...), $method->getParameters()),
                true,
            ),
        ));

        Assert::assertCount(
            1,
            $searches,
            \sprintf('%s must expose exactly one public method taking the search criteria.', $repository::class),
        );

        return $searches[0];
    }

    /**
     * The criteria, and a fresh id, or list of them, for every scope the method is keyed by: two scopes of one
     * route share a base query, so its text may hold the placeholder and never the value.
     *
     * @return list<mixed>
     */
    public function argumentsFor(ReflectionMethod $search, SearchCriteria $criteria): array
    {
        return \array_map(
            fn (ReflectionParameter $parameter): mixed => match ($this->typeOf($parameter)) {
                SearchCriteria::class => $criteria,
                'string' => Uuid::generate(),
                'array' => [Uuid::generate(), Uuid::generate()],
                default => Assert::fail(\sprintf(
                    '%s::%s() takes $%s, which this gate does not know how to vary.',
                    $search->class,
                    $search->name,
                    $parameter->name,
                )),
            },
            $search->getParameters(),
        );
    }

    private function typeOf(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType ? $type->getName() : null;
    }

    /**
     * @return class-string
     */
    private function classOf(ReflectionParameter $parameter): string
    {
        $type = $this->typeOf($parameter);

        if (null === $type || (!\class_exists($type) && !\interface_exists($type))) {
            Assert::fail(\sprintf('Cannot wire $%s: it is not typed by a single class.', $parameter->name));
        }

        return $type;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->container->get(EntityManagerInterface::class);
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
