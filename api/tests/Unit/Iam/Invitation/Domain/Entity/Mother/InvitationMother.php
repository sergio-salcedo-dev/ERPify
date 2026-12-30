<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;

final class InvitationMother
{
    public const string DEFAULT_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b60';

    public const string DEFAULT_ADDRESS = 'invitee@erpify.test';

    /**
     * A `SENT` invitation with its events drained, as an earlier transaction left it.
     */
    public static function pending(
        string $id = self::DEFAULT_ID,
        string $address = self::DEFAULT_ADDRESS,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
        Role ...$roles,
    ): Invitation {
        return self::pendingWithToken($id, $address, $organizationId, null, ...$roles)[0];
    }

    /**
     * @param DateTimeImmutable|null $expiresAt when the link lapses, which is in its own window unless a test says so
     *
     * @return array{0: Invitation, 1: string} the invitation and the `<id>.<secret>` its mail carried
     */
    public static function pendingWithToken(
        string $id = self::DEFAULT_ID,
        string $address = self::DEFAULT_ADDRESS,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
        ?DateTimeImmutable $expiresAt = null,
        Role ...$roles,
    ): array {
        $generated = SingleUseToken::mint(
            $expiresAt ?? SystemClock::now()->add(new DateInterval(Invitation::TTL_SPEC)),
        );
        $invitation = Invitation::create($id, $organizationId, $address, $generated->token, ...$roles);
        $invitation->markSent();
        $invitation->pullDomainEvents();

        return [$invitation, $id . '.' . $generated->plaintext()];
    }

    /** One a person accepted, which is the state that names them. */
    public static function acceptedBy(
        string $personId,
        ?string $id = null,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): Invitation {
        $invitation = self::pending($id ?? Uuid::generate(), organizationId: $organizationId);
        $invitation->accept($personId);
        $invitation->pullDomainEvents();

        return $invitation;
    }
}
