<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\PhpSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Static gate over who may choose the organization a unit of work acts for.
 *
 * The behavioural tests prove that each entry point takes it from the server: the admitted session row, an
 * operator's option checked against the installation, the stamp this application wrote. What they cannot see is a
 * SECOND site that puts one in context from somewhere else, a header or a request body, which is green under every
 * suite and hands one company's data to another. So the files that can choose are listed here, and a new one is
 * a review decision.
 *
 * It matches the NAME of the writable context, and of the stamp, rather than the call, for the reason
 * {@see CorrelationIdOwnershipGateTest} measured: a call has many spellings and a file cannot use the class
 * without naming it. A reader that needs only the answer depends on the port and is not on the list.
 *
 * **What a green does not prove:** where a listed file takes the value from, which is its own test's question; a
 * class name composed at runtime; or a stamp on an envelope written into the queue table by hand.
 *
 * @internal
 */
#[CoversNothing]
final class TenantContextOwnershipGateTest extends TestCase
{
    /** The files that name the writable context, and whether they open it. */
    private const array NAMES_THE_CONTEXT = [
        'Iam/Session/Infrastructure/Security/AdmittedTenantListener.php' => true,
        'Organization/Organization/Infrastructure/Cli/CommandTenantListener.php' => true,
        'Shared/Monitoring/Infrastructure/Sentry/SentryBeforeSend.php' => false,
        'Shared/Monitoring/Infrastructure/Sentry/SentryBeforeSendTransaction.php' => false,
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => false,
        'Shared/Tenancy/Infrastructure/Messenger/RefuseTenantlessDeliveryMiddleware.php' => false,
        'Shared/Tenancy/Infrastructure/Messenger/StampTenantMiddleware.php' => false,
        'Shared/Tenancy/Infrastructure/Messenger/TenantWorkerDeliveryListener.php' => true,
        'Shared/Tenancy/Infrastructure/Monolog/OrganizationIdProcessor.php' => false,
        'Shared/Tenancy/Infrastructure/ScopedTenantContext.php' => false,
        'Shared/Tenancy/Infrastructure/ScopedTenantOrganizationScope.php' => true,
    ];

    /**
     * The files that name the port which puts another organization in context for a block of work: the port, its
     * adapter, and each caller with the server's own row it takes the organization from.
     */
    private const array NAMES_THE_SCOPE = [
        'Backoffice/Bank/Infrastructure/Messenger/RefreshRealtimeOnBankChanged.php' => 'the event being told',
        'Documents/Document/Application/Erasure/DeleteErasedObjects.php' => 'the erased document it cleans up',
        'Documents/Document/Application/Erasure/ReleaseErasedDerivatives.php' => 'the erased document it releases',
        'Documents/Document/Application/Erasure/ReplayErasure.php' => 'the row that holds the scope of a ledger entry',
        'Documents/Document/Application/Scanning/ExpireScanLeases.php' => 'the document whose lease lapsed',
        'Documents/Document/Application/Scanning/ScanDueDocuments.php' => 'the document that is due',
        'Documents/Document/Application/Scanning/SweepCappedDocuments.php' => 'the document that spent its attempts',
        'Documents/Document/Application/Upload/PruneCommittedIntents.php' => 'the committed upload intents it deletes',
        'Documents/Document/Application/Upload/ReapUploadIntents.php' => 'the upload intent it ends',
        'Documents/Document/Application/Upload/RollForwardPromotions.php' => 'the document it promotes',
        'Iam/Identity/Application/RecordIdentityAudit.php' => 'the only membership of the person the row is about',
        'Shared/Tenancy/Application/OrganizationScope.php' => 'the port',
        'Shared/Tenancy/Infrastructure/ScopedTenantOrganizationScope.php' => 'its adapter',
    ];

    /** The files that name the stamp: its class, the middleware that writes it and the listener that reads it. */
    private const array NAMES_THE_STAMP = [
        'Shared/Tenancy/Infrastructure/Messenger/StampTenantMiddleware.php',
        'Shared/Tenancy/Infrastructure/Messenger/TenantStamp.php',
        'Shared/Tenancy/Infrastructure/Messenger/TenantWorkerDeliveryListener.php',
    ];

    /**
     * The methods that may run a statement on the rows of an organization the unit of work does not act for. The
     * read model's `total()` is not one: it answers for whoever is in context, so the policy can contradict it. A class
     * that holds `EachOrganization` is listed by its constructor as well as by the methods that use it.
     */
    private const array ACTS_FOR_A_NAMED_ORGANIZATION = [
        'Backoffice/Bank/Infrastructure/Projection/DbalBankCountReadModel.php' => ['execute'],
        'Documents/Document/Infrastructure/Persistence/Doctrine/DoctrineDocumentCustodyRepository.php' => [
            '__construct',
            'anonymiseActor',
        ],
        'Documents/Document/Infrastructure/Persistence/Doctrine/DoctrineDocumentRepository.php' => [
            '__construct',
            'anonymiseUploader',
        ],
        'Documents/Document/Infrastructure/Persistence/Doctrine/DoctrineUploadIntentRepository.php' => [
            '__construct',
            'liveStreams',
            'anonymiseActor',
        ],
        'Shared/Tenancy/Infrastructure/Dbal/EachOrganization.php' => ['sum'],
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => ['actingFor'],
    ];

    /**
     * The methods that may reach the rows of the audit trail that name a person, whoever those rows belong to. They are
     * the three steps of an erasure of that person, and a fourth is a way past the policy of the table.
     */
    private const array REACHES_THE_ROWS_OF_A_PERSON = [
        'Shared/Audit/Infrastructure/Persistence/DbalAuditActorAnonymiser.php' => ['countFor', 'anonymise'],
        'Shared/Audit/Infrastructure/Persistence/DbalAuditResourceAnonymiser.php' => ['anonymise'],
        'Shared/Audit/Infrastructure/Persistence/DbalAuditSubjectRowLock.php' => ['lock'],
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => ['reachingRowsNaming'],
    ];

    #[Test]
    public function onlyReviewedFilesNameTheWritableContextAndOnlyTheEntryPointsOpenIt(): void
    {
        $found = [];

        foreach ($this->code() as $file => $code) {
            if (1 === \preg_match('/\bScopedTenantContext\b/', $code)) {
                $found[$file] = 1 === \preg_match('/->\s*enter\s*\(/', $code);
            }
        }

        \ksort($found);

        $this->assertSame(self::NAMES_THE_CONTEXT, $found, 'The files able to choose, or choosing, the '
            . 'organization in context have changed. Code that only needs the answer depends on TenantContext; one '
            . 'that opens it decides whose data the rest of the unit of work acts on.');
    }

    #[Test]
    public function onlyReviewedFilesNameTheStamp(): void
    {
        $found = [];

        foreach ($this->code() as $file => $code) {
            if (1 === \preg_match('/\bTenantStamp\b/', $code)) {
                $found[] = $file;
            }
        }

        \sort($found);

        $this->assertSame(self::NAMES_THE_STAMP, $found, 'A delivery acts for the organization its envelope '
            . 'names, so a file that can stamp one can choose it.');
    }

    #[Test]
    public function onlyReviewedFilesPutAnotherOrganizationInContext(): void
    {
        $found = [];

        foreach ($this->code() as $file => $code) {
            if (1 === \preg_match('/\b(?:ScopedTenant)?OrganizationScope\b/', $code)) {
                $found[] = $file;
            }
        }

        \sort($found);

        $this->assertSame(\array_keys(self::NAMES_THE_SCOPE), $found, 'A caller of OrganizationScope chooses whose '
            . 'data the work inside acts on. Its line says which row the organization is read from, and a value a '
            . 'client sent is never one.');
    }

    #[Test]
    public function onlyReviewedMethodsActForAnOrganizationTheyName(): void
    {
        $this->assertSame(
            self::ACTS_FOR_A_NAMED_ORGANIZATION,
            $this->methodsMatching('/\bactingFor\b|\bEachOrganization\s+\$|\$this->eachOrganization\b/'),
            'The policies of the database believe whatever organization RowSecurityOrganization names, so a method '
            . 'that names one reads and writes its rows whoever the unit of work acts for.',
        );
    }

    #[Test]
    public function onlyTheErasureOfAPersonReachesTheirRowsInEveryOrganization(): void
    {
        $this->assertSame(self::REACHES_THE_ROWS_OF_A_PERSON, $this->methodsMatching('/\breachingRowsNaming\b/'), 'The '
            . 'policy of audit_log opens the rows that name whoever this is given, in every organization, for reading '
            . 'and for rewriting. A request that lists or shows the trail never needs it.');
    }

    /**
     * @return array<string, list<string>> the methods whose signature or body matches, by path under `src`
     */
    private function methodsMatching(string $pattern): array
    {
        $found = [];

        foreach ($this->code() as $file => $code) {
            // Each piece is one method: its name, its parameters and its body.
            foreach (\preg_split('/\bfunction\s+(?=\w)/', $code) ?: [] as $piece) {
                if (1 === \preg_match($pattern, $piece)) {
                    $found[$file][] = 1 === \preg_match('/^\w+(?=\s*\()/', $piece, $method) ? $method[0] : '';
                }
            }
        }

        \ksort($found);

        return $found;
    }

    /**
     * @return iterable<string, string> the code of every source file, comments removed, by path under `src`
     */
    private function code(): iterable
    {
        $prefix = \strlen(ApiSourceFiles::root()) + 1;

        foreach (ApiSourceFiles::phpFiles() as $file) {
            yield \substr($file->getPathname(), $prefix) => PhpSource::withoutComments(
                (string) \file_get_contents($file->getPathname()),
            );
        }
    }
}
