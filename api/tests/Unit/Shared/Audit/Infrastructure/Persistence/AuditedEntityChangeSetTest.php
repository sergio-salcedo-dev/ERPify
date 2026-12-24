<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Audit\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToOneAssociationMapping;
use Doctrine\ORM\UnitOfWork;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use Erpify\Shared\Audit\Infrastructure\Persistence\AuditedEntityChangeSet;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;

/**
 * The identifier shapes of a related entity that no mapped fixture reaches cheaply: an id held as an object,
 * and an id that does not exist yet when the flush is captured. The shapes a real mapping does reach are held
 * by `AuditWriteCaptureToOneAssociationFunctionalTest`, through the listener and against Postgres.
 *
 * @internal
 */
#[CoversClass(AuditedEntityChangeSet::class)]
final class AuditedEntityChangeSetTest extends TestCase
{
    public function testAnIdentifierHeldAsAStringableObjectIsRecordedAsItsString(): void
    {
        $id = new class implements Stringable {
            #[Override]
            public function __toString(): string
            {
                return '0198c1f0-0000-7000-8000-000000000001';
            }
        };

        $changes = (new AuditedEntityChangeSet())->of(
            $this->managerWhereTheRelatedEntityIsIdentifiedBy(['id' => $id]),
            new PlainAuditedFake('0198c1f0-0000-7000-8000-000000000002'),
            AuditWriteOperation::CREATED,
        );

        $this->assertSame(['referenced' => [null, '0198c1f0-0000-7000-8000-000000000001']], $changes);
    }

    public function testARelatedEntityWithNoIdentifierYetIsRefusedAndSaysSo(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/has no identifier at flush time/');

        (new AuditedEntityChangeSet())->of(
            $this->managerWhereTheRelatedEntityIsIdentifiedBy([]),
            new PlainAuditedFake('0198c1f0-0000-7000-8000-000000000002'),
            AuditWriteOperation::CREATED,
        );
    }

    /**
     * An entity manager for one insert of {@see PlainAuditedFake} whose `referenced` association has just
     * been pointed at an entity with the given identifier values.
     *
     * @param array<string, mixed> $identifier
     */
    private function managerWhereTheRelatedEntityIsIdentifiedBy(array $identifier): EntityManagerInterface
    {
        $related = new stdClass();

        $owner = $this->createStub(ClassMetadata::class);
        $owner->method('getAssociationNames')->willReturn(['referenced']);
        $owner->method('getAssociationMapping')->willReturn(new ManyToOneAssociationMapping(
            'referenced',
            PlainAuditedFake::class,
            stdClass::class,
        ));

        $target = $this->createStub(ClassMetadata::class);
        $target->method('getIdentifierValues')->willReturn($identifier);

        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturn(['referenced' => [null, $related]]);

        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getUnitOfWork')->willReturn($unitOfWork);
        $manager->method('getClassMetadata')->willReturnMap([
            [PlainAuditedFake::class, $owner],
            [stdClass::class, $target],
        ]);

        return $manager;
    }
}
