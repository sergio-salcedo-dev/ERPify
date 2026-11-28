<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application\Evidence;

use DateTimeImmutable;
use Erpify\Backoffice\BankAccount\Application\Evidence\AttachBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Application\Evidence\DescribeEvidence;
use Erpify\Backoffice\BankAccount\Application\Evidence\ListedEvidence;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceDocumentErased;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceDocumentNotAdmissible;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceDocumentNotFound;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceRetentionMismatch;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which documents the attach admits: one that exists, is neither erased nor quarantined, and was filed under exactly
 * the retention terms its kind fixes. Every refusal writes nothing.
 *
 * @internal
 */
#[CoversClass(AttachBankAccountEvidence::class)]
#[CoversClass(DescribeEvidence::class)]
final class AttachBankAccountEvidenceAdmissionTest extends TestCase
{
    use AttachesBankAccountEvidence;

    #[Test]
    public function anUnknownDocumentIsRefusedAndNothingIsWritten(): void
    {
        $this->assertRefusedWith(
            BankAccountEvidenceDocumentNotFound::class,
            fn (): ListedEvidence => $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command()),
        );
    }

    #[Test]
    public function anErasedDocumentIsRefusedAndNothingIsWritten(): void
    {
        $this->documents->file(self::DOCUMENT_ID, state: 'erased');

        $this->assertRefusedWith(
            BankAccountEvidenceDocumentErased::class,
            fn (): ListedEvidence => $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command()),
        );
    }

    /**
     * @param array{?string, ?string, ?DateTimeImmutable} $terms
     */
    #[Test]
    #[DataProvider('provideADocumentFiledUnderOtherTermsIsRefusedCases')]
    public function aDocumentFiledUnderOtherTermsIsRefused(array $terms): void
    {
        $this->documents->file(self::DOCUMENT_ID, 'ready', ...$terms);

        $this->assertRefusedWith(
            BankAccountEvidenceRetentionMismatch::class,
            fn (): ListedEvidence => $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command()),
        );
    }

    /**
     * @return iterable<string, array{array{?string, ?string, ?DateTimeImmutable}}>
     */
    public static function provideADocumentFiledUnderOtherTermsIsRefusedCases(): iterable
    {
        yield 'another retention reason' => [['tax-and-accounting', 'legitimate-interests', null]];
        yield 'another legal basis' => [['contract-execution', 'contract', null]];
        yield 'a review date the kind does not carry' => [
            ['contract-execution', 'legitimate-interests', new DateTimeImmutable('2031-01-01T00:00:00+00:00')],
        ];
        yield 'no terms at all' => [[null, null, null]];
    }

    #[Test]
    public function aQuarantinedDocumentIsNotAdmissibleWhileAFailedScanStaysAttachable(): void
    {
        $this->documents->file(self::DOCUMENT_ID, 'quarantined');

        $this->assertRefusedWith(
            BankAccountEvidenceDocumentNotAdmissible::class,
            fn (): ListedEvidence => $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command()),
        );

        $this->documents->file(self::DOCUMENT_ID, 'scan_failed');
        $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command());

        $this->assertCount(1, $this->evidence->links);
    }
}
