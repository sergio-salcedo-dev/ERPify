<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application\Evidence;

use Erpify\Backoffice\BankAccount\Application\BankAccountFinder;
use Erpify\Backoffice\BankAccount\Application\Evidence\AttachedEvidence;
use Erpify\Backoffice\BankAccount\Application\Evidence\ListBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountNotFoundException;
use Erpify\Documents\Document\Domain\Exception\DocumentGone;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\EvidenceDocumentsDouble;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\InMemoryBankAccountEvidenceRepository;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\InMemoryBankAccountRepository;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ListBankAccountEvidence::class)]
#[CoversClass(AttachedEvidence::class)]
final class ListBankAccountEvidenceTest extends TestCase
{
    private const string DOCUMENT = '0196f0a0-0000-7000-8000-00000000d001';

    private const string PURGED_DOCUMENT = '0196f0a0-0000-7000-8000-00000000d002';

    private const string OTHER_ACCOUNTS_DOCUMENT = '0196f0a0-0000-7000-8000-00000000d003';

    private const string OTHER_ORGANIZATIONS_DOCUMENT = '0196f0a0-0000-7000-8000-00000000d004';

    #[Test]
    public function itListsTheEvidenceOfTheAccountInItsOrganizationAlone(): void
    {
        $documents = (new EvidenceDocumentsDouble())
            ->withDocument(self::DOCUMENT)
            ->withDocument(self::OTHER_ACCOUNTS_DOCUMENT)
            ->withDocument(self::OTHER_ORGANIZATIONS_DOCUMENT)
        ;

        $listed = $this->useCase($documents)->list(BankAccountMother::DEFAULT_ID);

        $this->assertSame(
            [self::DOCUMENT => 'ready', self::PURGED_DOCUMENT => null],
            \array_combine(
                \array_map(static fn (AttachedEvidence $evidence): string => $evidence->link->documentId(), $listed),
                \array_map(static fn (AttachedEvidence $evidence): ?string => $evidence->document?->state, $listed),
            ),
        );
        $this->assertSame([FixedTenantContext::ORGANIZATION_ID], $documents->askedFor());
    }

    #[Test]
    public function anAccountOfAnotherOrganizationIsNotFound(): void
    {
        $this->expectException(BankAccountNotFoundException::class);

        $this->useCase(new EvidenceDocumentsDouble(), FixedTenantContext::OTHER_ORGANIZATION_ID)
            ->list(BankAccountMother::DEFAULT_ID)
        ;
    }

    #[Test]
    public function itAnswersGoneWhileTheErasureLedgerOverrideIsSet(): void
    {
        $this->expectException(DocumentGone::class);

        $this->useCase((new EvidenceDocumentsDouble())->withOverrideActive())->list(BankAccountMother::DEFAULT_ID);
    }

    private function useCase(
        EvidenceDocumentsDouble $documents,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): ListBankAccountEvidence {
        return new ListBankAccountEvidence(
            new BankAccountFinder(
                new InMemoryBankAccountRepository(BankAccountMother::drained()),
                new FixedTenantContext($organizationId),
            ),
            new InMemoryBankAccountEvidenceRepository(
                $this->link(self::DOCUMENT),
                $this->link(self::PURGED_DOCUMENT),
                $this->link(self::OTHER_ACCOUNTS_DOCUMENT, account: '0196f0a0-0000-7000-8000-0000000000bb'),
                $this->link(
                    self::OTHER_ORGANIZATIONS_DOCUMENT,
                    organization: FixedTenantContext::OTHER_ORGANIZATION_ID,
                ),
            ),
            $documents->seam(),
        );
    }

    private function link(
        string $documentId,
        string $organization = FixedTenantContext::ORGANIZATION_ID,
        string $account = BankAccountMother::DEFAULT_ID,
    ): BankAccountEvidence {
        return BankAccountEvidence::attach(
            $documentId,
            $organization,
            $account,
            $documentId,
            EvidenceKind::OwnershipCertificate,
        );
    }
}
