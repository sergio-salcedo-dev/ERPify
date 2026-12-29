<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Application;

use Erpify\Organization\Organization\Application\FirstAdministratorInvitation;
use Erpify\Organization\Organization\Application\ProvisionedOrganization;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Exception\FirstAdministratorRequired;
use Erpify\Organization\Organization\Domain\Exception\InstallationNotIsolated;
use Erpify\Organization\Organization\Domain\Exception\OrganizationNameTaken;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Validation\Application\Validator;
use Erpify\Tests\Double\Tenancy\FixedIsolationDebts;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Persistence\Double\ImmediateTransactionManager;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a double for each port of a use case that writes in three contexts
 */
#[CoversClass(ProvisionOrganization::class)]
#[CoversClass(ProvisionedOrganization::class)]
#[CoversClass(FirstAdministratorInvitation::class)]
#[CoversClass(FirstAdministratorRequired::class)]
#[CoversClass(InstallationNotIsolated::class)]
#[CoversClass(OrganizationNameTaken::class)]
final class ProvisionOrganizationTest extends TestCase
{
    private const string ADDRESS = 'first-admin@erpify.test';

    private InMemoryOrganizationRepository $organizations;

    private RecordingOrganizationScope $scope;

    private RecordingAuditLogger $audit;

    private ImmediateTransactionManager $transactions;

    private RecordingFirstAdministrator $administrators;

    #[Override]
    protected function setUp(): void
    {
        $this->organizations = new InMemoryOrganizationRepository();
        $this->scope = new RecordingOrganizationScope();
        $this->audit = new RecordingAuditLogger();
        $this->transactions = new ImmediateTransactionManager();
        $this->administrators = new RecordingFirstAdministrator($this->scope, $this->transactions);
    }

    /**
     * An installation is set up before it can send a mail, and there is nobody yet to keep its rows apart from.
     */
    #[Test]
    public function theFirstOneNeedsNoAdministratorAndIsNotHeldToWhatTheInstallationOwes(): void
    {
        $debts = new FixedIsolationDebts('bank is not isolated yet.');

        $organization = $this->provisioner($debts)->provision('ACME Corp');

        $this->assertSame(0, $debts->asked);
        $this->assertSame([], $this->administrators->invited);
        $this->assertSame('ACME Corp', $organization->name);
        $this->assertNull($organization->invitationId);
        $this->assertFalse($organization->mailerAccepted);
        $this->assertSame([$organization->id], $this->savedIds());
    }

    #[Test]
    public function theTrailOfTheNewOrganizationSaysItWasProvisioned(): void
    {
        $organization = $this->provisioner()->provision('ACME Corp');

        $this->assertSame([$organization->id], $this->scope->entered);
        $this->assertCount(1, $this->audit->records);
        $this->assertSame('ORGANIZATION_PROVISIONED', $this->audit->records[0]['action']);
        $this->assertSame(AuditLevel::SECURITY, $this->audit->records[0]['level']);
        $this->assertSame('Organization', $this->audit->records[0]['resource']?->type);
        $this->assertSame($organization->id, $this->audit->records[0]['resource']->id);
        $this->assertSame([], $this->audit->records[0]['metadata']);
    }

    /**
     * The invitation is written with the organization or not at all, and its mail cannot be taken back, so it waits
     * for the commit. Both act for the new organization, the only one that can see the invitation.
     */
    #[Test]
    public function theAdministratorIsInvitedInsideTheUnitOfWorkAndMailedOnceItIsCommitted(): void
    {
        $this->provisioner()->provision('ACME Corp');

        $organization = $this->provisioner()->provision('Other Corp', self::ADDRESS);

        $this->assertSame([[self::ADDRESS, $organization->id, true]], $this->administrators->invited);
        $this->assertSame([[$organization->id, false]], $this->administrators->mailed);
        $this->assertSame(RecordingFirstAdministrator::INVITATION_ID, $organization->invitationId);
        $this->assertTrue($organization->mailerAccepted);
        $this->assertCount(2, $this->savedIds());
    }

    #[Test]
    public function anInvitationTheMailerRefusedIsSaidToBe(): void
    {
        $this->administrators = new RecordingFirstAdministrator($this->scope, $this->transactions, false);

        $organization = $this->provisioner()->provision('ACME Corp', self::ADDRESS);

        $this->assertSame(RecordingFirstAdministrator::INVITATION_ID, $organization->invitationId);
        $this->assertFalse($organization->mailerAccepted);
    }

    #[Test]
    public function aFurtherOneIsRefusedWhileTheInstallationOwesAnything(): void
    {
        $this->provisioner()->provision('ACME Corp');

        try {
            $this->provisioner(new FixedIsolationDebts('one', 'two'))->provision('Other Corp', self::ADDRESS);
            $this->fail('a second organization was created over an installation that owes its isolation');
        } catch (InstallationNotIsolated $refusal) {
            $this->assertSame(['one', 'two'], $refusal->debts);
        }

        $this->assertOnlyTheFirstOneWasWritten();
    }

    #[Test]
    public function aFurtherOneIsRefusedWithNobodyToAdministerIt(): void
    {
        $this->provisioner()->provision('ACME Corp');

        try {
            $this->provisioner()->provision('Other Corp');
            $this->fail('an organization nobody can enter was created');
        } catch (FirstAdministratorRequired) {
            $this->assertOnlyTheFirstOneWasWritten();
        }
    }

    #[Test]
    #[DataProvider('provideANameThatReadsAsAnotherOnesIsRefusedCases')]
    public function aNameThatReadsAsAnotherOnesIsRefused(string $name): void
    {
        $this->provisioner()->provision('Construcciones Peña');

        try {
            $this->provisioner()->provision($name, self::ADDRESS);
            $this->fail('two organizations go by one name');
        } catch (OrganizationNameTaken) {
            $this->assertOnlyTheFirstOneWasWritten();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideANameThatReadsAsAnotherOnesIsRefusedCases(): iterable
    {
        yield 'the same' => ['Construcciones Peña'];
        yield 'another case' => ['CONSTRUCCIONES PEÑA'];
        yield 'no accents' => ['Construcciones Pena'];
        yield 'spaces around and between' => ["  Construcciones \u{00A0} Peña "];
    }

    private function provisioner(?FixedIsolationDebts $debts = null): ProvisionOrganization
    {
        $validator = $this->createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());

        return new ProvisionOrganization(
            $this->organizations,
            $debts ?? new FixedIsolationDebts(),
            $this->administrators,
            $this->scope,
            $this->audit,
            new Validator($validator),
            $this->transactions,
        );
    }

    /**
     * @return list<?string>
     */
    private function savedIds(): array
    {
        return \array_map(
            static fn (Organization $organization): ?string => $organization->getId(),
            $this->organizations->saved,
        );
    }

    private function assertOnlyTheFirstOneWasWritten(): void
    {
        $this->assertCount(1, $this->organizations->saved);
        $this->assertCount(1, $this->audit->records);
        $this->assertSame([], $this->administrators->invited);
        $this->assertSame([], $this->administrators->mailed);
        $this->assertSame(1, $this->transactions->abandoned);
    }
}
