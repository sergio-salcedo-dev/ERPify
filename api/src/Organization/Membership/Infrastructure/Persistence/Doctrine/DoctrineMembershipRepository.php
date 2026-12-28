<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Membership persistence by COMPOSITION: implements its domain port with an injected
 * {@see EntityManagerInterface} — no `ServiceEntityRepository` inheritance.
 */
#[AsAlias(MembershipRepository::class)]
final readonly class DoctrineMembershipRepository implements MembershipRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Translates the `user_id` UNIQUE breach into the domain {@see UserAlreadyMember} — the backstop for the
     * grant-duplicate race the application-level pre-check cannot close (two concurrent grants both pass the
     * "already a member?" read, then collide on INSERT). Mirroring how the session adapter maps a DBAL failure
     * to its domain exception, this keeps DBAL confined to Infrastructure while the caller sees one meaning.
     *
     * @throws UserAlreadyMember when the user already has a membership (unique-constraint violation)
     */
    #[Override]
    public function save(Membership $membership): void
    {
        try {
            $this->entityManager->persist($membership);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new UserAlreadyMember($membership->userId());
        }
    }

    #[Override]
    public function remove(Membership $membership): void
    {
        $this->entityManager->remove($membership);
        $this->entityManager->flush();
    }

    #[Override]
    public function deleteAllForUser(string $userId): int
    {
        $affected = $this->entityManager->createQueryBuilder()
            ->delete(Membership::class, 'm')
            ->where('m.userId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute()
        ;

        return AffectedRows::from($affected);
    }

    /**
     * Unbounded and unordered on purpose. `findOneBy()` adds `LIMIT 1`, which turns a second row into a
     * silent pick of whichever the scan meets first; reading every match is what lets the ORM see the
     * second one and refuse.
     *
     * @throws MembershipCardinalityViolated when the user resolves to more than one membership
     */
    #[Override]
    public function findByUserId(string $userId): ?Membership
    {
        try {
            $membership = $this->entityManager->createQueryBuilder()
                ->select('m')
                ->from(Membership::class, 'm')
                ->where('m.userId = :userId')
                ->setParameter('userId', $userId)
                ->getQuery()
                ->getOneOrNullResult()
            ;
        } catch (NonUniqueResultException $nonUniqueResultException) {
            throw MembershipCardinalityViolated::severalForOneUser($nonUniqueResultException);
        }

        \assert(null === $membership || $membership instanceof Membership);

        return $membership;
    }

    #[Override]
    public function findByOrganizationId(string $organizationId): array
    {
        /** @var list<Membership> */
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('m.organizationId = :organizationId')
            ->setParameter('organizationId', $organizationId, Types::GUID)
            ->getQuery()
            ->getResult()
        ;
    }
}
