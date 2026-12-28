<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Membership;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Organization\Membership\Infrastructure\MembershipAdministratorMailboxes;
use Erpify\Shared\Mailer\Application\NotificationRecipient;
use Erpify\Shared\Mailer\Application\OrganizationAdministratorMailboxes;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Functional\SeatsAnOrganization;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Who a notice about an organization's rows goes to: its administrators who can sign in, and nobody else's.
 *
 * @internal
 */
#[CoversClass(MembershipAdministratorMailboxes::class)]
final class MembershipAdministratorMailboxesFunctionalTest extends KernelTestCase
{
    use SeatsAnOrganization;

    #[Test]
    public function onlyTheActiveAdministratorsOfTheOrganizationAreTold(): void
    {
        self::bootKernel();
        $connection = $this->service(Connection::class);
        $connection->beginTransaction();

        try {
            $mine = $this->seatOrganization(Uuid::generate());
            $theirs = $this->seatOrganization(Uuid::generate());

            $first = $this->member($mine, 'first', ['ADMIN']);
            $second = $this->member($mine, 'second', ['ADMIN']);
            $this->member($mine, 'colleague', ['MANAGER']);
            $this->member($mine, 'suspended', ['ADMIN'], 'SUSPENDED');
            $stranger = $this->member($theirs, 'stranger', ['ADMIN']);

            $this->assertEqualsCanonicalizing([$first, $second], $this->mailboxesOf($mine));
            $this->assertSame([$stranger], $this->mailboxesOf($theirs));
            $this->assertSame([], $this->mailboxesOf(Uuid::generate()));
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @param list<string> $roles
     */
    private function member(string $organizationId, string $name, array $roles, string $status = 'ACTIVE'): string
    {
        $userId = Uuid::generate();
        $email = $name . '-' . \substr($userId, -12) . '@erpify.test';
        $this->service(UserRepository::class)->save(
            UserFixtureFactory::createWithPasswordHash($userId, $email, 'unusable', $roles, $status),
        );
        $this->service(MembershipRepository::class)->save(
            Membership::grant(Uuid::generate(), $userId, $organizationId),
        );

        return $email;
    }

    /**
     * @return list<string>
     */
    private function mailboxesOf(string $organizationId): array
    {
        return \array_map(
            static fn (NotificationRecipient $recipient): string => $recipient->email,
            $this->service(OrganizationAdministratorMailboxes::class)->of($organizationId),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        $this->assertInstanceOf($id, $service);

        return $service;
    }
}
