<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Infrastructure\Messenger;

use Erpify\Documents\Document\Infrastructure\Messenger\AnnounceDocumentVersionHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\AnnounceDocumentVersionMessage;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\NotificationMailer;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Support\RepositoryRoot;
use Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Messenger\InMemoryAdministratorMailboxes;
use Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Messenger\RecordingNotificationMailer;
use Erpify\Tests\Unit\Shared\Event\Application\RecordingDomainEventHandlerDeduplicator;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What a filed version tells the administrators of its organization, and that nobody else hears it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the handler with the sender it hands its notice to
 */
#[CoversClass(AnnounceDocumentVersionHandler::class)]
final class AnnounceDocumentVersionHandlerTest extends TestCase
{
    private const string DOCUMENT = '0190e9c2-7b5a-7d40-9c8f-aabbccddeeff';

    private const string PREDECESSOR = '0190e9c2-7b5a-7d40-9c8f-aabbccddee00';

    #[DataProvider('provideTheMailNamesTheTwoVersionsByIdAndLinksToThePreviewCases')]
    public function testTheMailNamesTheTwoVersionsByIdAndLinksToThePreview(
        Locale $locale,
        string $subject,
        string $body,
    ): void {
        $mailer = new CapturingMailer();

        $this->announce(
            MailBench::notifications($mailer, $locale),
            RecordingDomainEventHandlerDeduplicator::granting(),
        );

        $this->assertSame($subject, $mailer->lastEmail?->getSubject());
        $this->assertSame($body, $mailer->lastEmail->getTextBody());
    }

    /**
     * @return iterable<string, array{Locale, string, string}>
     */
    public static function provideTheMailNamesTheTwoVersionsByIdAndLinksToThePreviewCases(): iterable
    {
        $preview = 'https://erp.test/backoffice/documents/' . self::DOCUMENT . '/preview';

        yield 'en' => [Locale::EN, '[ERPify] New version of a document', <<<TEXT
            Event: erpify.documents.document.version_filed

            Document: 0190e9c2-7b5a-7d40-9c8f-aabbccddeeff
            New version of: 0190e9c2-7b5a-7d40-9c8f-aabbccddee00
            Preview, once it has been scanned: {$preview}
            TEXT];
        yield 'es' => [Locale::ES, '[ERPify] Nueva versión de un documento', <<<TEXT
            Evento: erpify.documents.document.version_filed

            Documento: 0190e9c2-7b5a-7d40-9c8f-aabbccddeeff
            Nueva versión de: 0190e9c2-7b5a-7d40-9c8f-aabbccddee00
            Vista previa, cuando se haya analizado: {$preview}
            TEXT];
    }

    /** The link of the mail is a page of the client, which asks for the permission to read the document. */
    public function testThePageTheMailLinksToIsInTheClient(): void
    {
        $root = RepositoryRoot::path();
        $this->assertNotNull($root, 'Cannot find the repository root (the /app/repo mount in compose.dev.yaml).');
        $page = $root . '/pwa/src/app/backoffice/documents/[id]/preview/page.tsx';

        $this->assertFileExists($page);
        $this->assertStringContainsString(
            'permission={Permission.DOCUMENT_DOWNLOAD}',
            (string) \file_get_contents($page),
        );
    }

    public function testOnlyTheAdministratorsOfTheOrganizationInContextAreTold(): void
    {
        $mailer = new RecordingNotificationMailer();

        $this->announce($mailer, RecordingDomainEventHandlerDeduplicator::granting());

        $this->assertSame(['one@erpify.test', 'two@erpify.test'], $mailer->mailboxes);
    }

    public function testASecondDeliveryTellsNobodyAgain(): void
    {
        $mailer = new RecordingNotificationMailer();

        $this->announce($mailer, RecordingDomainEventHandlerDeduplicator::rejecting());

        $this->assertSame([], $mailer->mailboxes);
    }

    private function announce(
        NotificationMailer $mailer,
        RecordingDomainEventHandlerDeduplicator $deduplicator,
    ): void {
        $notices = new SendAdministratorNotice(
            $deduplicator,
            $mailer,
            InMemoryAdministratorMailboxes::holding('one@erpify.test', 'two@erpify.test'),
            new NullLogger(),
        );

        (new AnnounceDocumentVersionHandler($notices, new FixedTenantContext(), 'https://erp.test/'))(
            new AnnounceDocumentVersionMessage(self::DOCUMENT, self::PREDECESSOR),
        );
    }
}
