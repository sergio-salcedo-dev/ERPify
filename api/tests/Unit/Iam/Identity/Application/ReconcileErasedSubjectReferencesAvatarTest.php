<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\ReconcileErasedSubjectReferences;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\TypeKeyedPersonResourceReferences;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The avatar half of the audit axis: an id the identity's own rows no longer hold but an avatar row still names in the
 * clear is a missed erasure like any other. The avatar type is a second reader of the same column, not a second axis,
 * so the finding reads exactly as the identity's does.
 *
 * @internal
 */
#[CoversClass(ReconcileErasedSubjectReferences::class)]
final class ReconcileErasedSubjectReferencesAvatarTest extends TestCase
{
    #[Test]
    public function itAsksForTheAvatarRowsOfTheAuditTrailAndReportsAnIdHeldOnlyThere(): void
    {
        $references = new TypeKeyedPersonResourceReferences([
            FulfilIdentityErasure::AVATAR_RESOURCE_TYPE => [UserMother::DEFAULT_ID],
        ]);
        $reconciler = new ReconcileErasedSubjectReferences($references, [], new InMemoryLiveIdentityDirectory());

        $verdict = $reconciler->unreconciledReferences();

        $this->assertSame(
            [FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, FulfilIdentityErasure::AVATAR_RESOURCE_TYPE],
            $references->asked,
        );
        $this->assertFalse($verdict->isEmpty());
        $this->assertSame(['audit_log.resource_id'], \array_map(
            static fn (object $finding): string => $finding->axis->key(),
            $verdict->findings(),
        ));
    }

    #[Test]
    public function aLiveIdentityHoldingAnAvatarRowIsNotADivergence(): void
    {
        $references = new TypeKeyedPersonResourceReferences([
            FulfilIdentityErasure::AVATAR_RESOURCE_TYPE => [UserMother::DEFAULT_ID],
        ]);
        $reconciler = new ReconcileErasedSubjectReferences(
            $references,
            [],
            new InMemoryLiveIdentityDirectory([UserMother::DEFAULT_ID]),
        );

        $this->assertTrue($reconciler->unreconciledReferences()->isEmpty());
    }
}
