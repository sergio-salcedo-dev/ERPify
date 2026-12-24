<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Erpify\Shared\Audit\Application\AuditChangeDiff;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use LogicException;
use Stringable;

/**
 * The field-level changeset a `change` row records, as `field => [old, new]`. An insert or update reuses the
 * changeset Doctrine has already computed; a delete has none — Doctrine computes no changeset for a removed
 * entity — so its final state is read off the class metadata as a `[value, null]` snapshot, preserving the
 * diff's "before" that would otherwise be gone once the row is removed.
 *
 * Whatever the operation, a to-one association the entity owns is recorded as the referenced id alone, never
 * the related object: the trail records what the aggregate pointed at without pulling another module's graph
 * into it, and a re-pointed association reads as two ids rather than as the same class name twice. The
 * inverse side of a one-to-one is a column of somebody else's row and is no part of this entity's state;
 * to-many sides are out of field-level scalar scope, like {@see AuditChangeDiff} skips a collection change.
 */
final readonly class AuditedEntityChangeSet
{
    /**
     * @return array<string, mixed>
     */
    public function of(EntityManagerInterface $entityManager, object $entity, AuditWriteOperation $operation): array
    {
        $metadata = $entityManager->getClassMetadata($entity::class);
        $changes = AuditWriteOperation::DELETED === $operation
            ? $this->finalState($metadata, $entity)
            : $entityManager->getUnitOfWork()->getEntityChangeSet($entity);

        foreach ($metadata->getAssociationNames() as $association) {
            if (!$metadata->getAssociationMapping($association)->isToOneOwningSide()) {
                unset($changes[$association]);

                continue;
            }

            if (!\is_array($changes[$association] ?? null)) {
                continue;
            }

            $changes[$association] = \array_map(
                fn (mixed $related): ?string => $this->referencedId($entityManager, $entity, $association, $related),
                $changes[$association],
            );
        }

        return $changes;
    }

    /**
     * The mapped scalar fields and the single-valued associations of an entity about to be removed, each as
     * `[value, null]`.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return array<string, array{mixed, null}>
     */
    private function finalState(ClassMetadata $metadata, object $entity): array
    {
        $state = [];

        foreach ([...$metadata->getFieldNames(), ...$metadata->getAssociationNames()] as $name) {
            if ($metadata->hasField($name) || $metadata->isSingleValuedAssociation($name)) {
                $state[$name] = [$metadata->getFieldValue($entity, $name), null];
            }
        }

        return $state;
    }

    /**
     * The single id of the entity an association points at, `null` when it points at nothing.
     *
     * @throws LogicException when the related entity has no identifier yet at flush time (one generated on
     *                        insert), or has one that is not a single scalar value: recording `null` for
     *                        either would state that the aggregate pointed at nothing
     */
    private function referencedId(
        EntityManagerInterface $entityManager,
        object $entity,
        string $association,
        mixed $related,
    ): ?string {
        if (!\is_object($related)) {
            return null;
        }

        $identifiers = $entityManager->getClassMetadata($related::class)->getIdentifierValues($related);

        if ([] === $identifiers) {
            throw new LogicException(\sprintf(
                'Cannot audit %s::$%s: the %s it points at has no identifier at flush time, so there is no id to '
                . 'record. Give it one before the flush that writes the association.',
                $entity::class,
                $association,
                $related::class,
            ));
        }

        $id = 1 === \count($identifiers) ? \reset($identifiers) : null;

        if (\is_scalar($id) || $id instanceof Stringable) {
            return (string) $id;
        }

        throw new LogicException(\sprintf(
            'Cannot audit %s::$%s: %s is not identified by one scalar value, and the trail records an association '
            . 'as the id it points at.',
            $entity::class,
            $association,
            $related::class,
        ));
    }
}
