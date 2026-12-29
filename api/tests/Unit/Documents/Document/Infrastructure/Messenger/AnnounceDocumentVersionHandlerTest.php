<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Infrastructure\Messenger;

use Erpify\Documents\Document\Application\Listing\DocumentNameOpener;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Projection\DocumentListRow;
use Erpify\Documents\Document\Domain\Repository\DocumentListingRepository;
use Erpify\Documents\Document\Infrastructure\Messenger\AnnounceDocumentVersionHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\AnnounceDocumentVersionMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\MailedPreviewLink;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Application\EnvelopeEncryptor;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\NotificationMailer;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Shared\Mailer\Infrastructure\AppBaseUrl;
use Erpify\Tests\Double\Mailer\InMemoryAdministratorMailboxes;
use Erpify\Tests\Double\Mailer\RecordingNotificationMailer;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\RecordingLogger;
use Erpify\Tests\Support\RepositoryRoot;
use Erpify\Tests\Unit\Shared\Event\Application\RecordingDomainEventHandlerDeduplicator;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use Override;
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
#[CoversClass(MailedPreviewLink::class)]
#[CoversClass(AppBaseUrl::class)]
final class AnnounceDocumentVersionHandlerTest extends TestCase
{
    private const string DOCUMENT = '0190e9c2-7b5a-7d40-9c8f-aabbccddeeff';

    private const string PREDECESSOR = '0190e9c2-7b5a-7d40-9c8f-aabbccddee00';

    private RecordingDomainEventHandlerDeduplicator $deduplicator;

    private RecordingLogger $logger;

    private ?DocumentState $state = DocumentState::Received;

    private ?string $name = 'invoice.pdf';

    private bool $readEnabled = true;

    private string $appBaseUrl = 'https://erp.test/';

    #[Override]
    protected function setUp(): void
    {
        $this->deduplicator = RecordingDomainEventHandlerDeduplicator::granting();
        $this->logger = new RecordingLogger();
    }

    #[DataProvider('provideTheMailNamesTheTwoVersionsByIdAndLinksToThePreviewCases')]
    public function testTheMailNamesTheTwoVersionsByIdAndLinksToThePreview(
        Locale $locale,
        string $subject,
        string $body,
    ): void {
        $mailer = new CapturingMailer();

        $this->announce(MailBench::notifications($mailer, $locale));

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
            Preview, once the scan finds it clean: {$preview}
            TEXT];
        yield 'es' => [Locale::ES, '[ERPify] Nueva versión de un documento', <<<TEXT
            Evento: erpify.documents.document.version_filed

            Documento: 0190e9c2-7b5a-7d40-9c8f-aabbccddeeff
            Nueva versión de: 0190e9c2-7b5a-7d40-9c8f-aabbccddee00
            Vista previa, cuando el análisis lo dé por limpio: {$preview}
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

    /**
     * @param list<string> $labels
     * @param list<string> $said
     */
    #[DataProvider('provideTheMailLinksOnlyWhereThereIsAPreviewCases')]
    public function testTheMailLinksOnlyWhereThereIsAPreview(
        ?string $name,
        bool $readEnabled,
        string $appBaseUrl,
        array $labels,
        array $said = [],
    ): void {
        $this->name = $name;
        $this->readEnabled = $readEnabled;
        $this->appBaseUrl = $appBaseUrl;
        $mailer = new RecordingNotificationMailer();

        $this->announce($mailer);

        $this->assertSame(['one@erpify.test', 'two@erpify.test'], $mailer->mailboxes);
        $this->assertSame(
            $labels,
            \array_map(static fn (NotificationField $field): string => $field->label->key, $mailer->lastFields),
        );
        $this->assertSame($said, \array_column($this->logger->records, 'message'));
    }

    /**
     * @return iterable<string, array{0: string|null, 1: bool, 2: string, 3: list<string>, 4?: list<string>}>
     */
    public static function provideTheMailLinksOnlyWhereThereIsAPreviewCases(): iterable
    {
        $ids = ['document_version.document', 'document_version.follows'];
        $https = 'https://erp.test';

        yield 'a PDF' => ['Invoice.PDF', true, $https, [...$ids, 'document_version.preview']];

        yield 'another kind of file' => ['photo.jpg', true, $https, $ids];

        yield 'a name that only mentions it' => ['about.pdf.zip', true, $https, $ids];

        yield 'a document without a name' => [null, true, $https, $ids];

        yield 'a deployment that serves no document' => ['invoice.pdf', false, $https, $ids];

        yield 'an application without an https address' => ['invoice.pdf', true, 'http://localhost', $ids, [
            'The mail about a document has no link: DEFAULT_URI is not an https address.',
        ]];
    }

    #[DataProvider('provideAVersionThatIsGoneIsNotToldAndNotClaimedCases')]
    public function testAVersionThatIsGoneIsNotToldAndNotClaimed(?DocumentState $state): void
    {
        $this->state = $state;
        $mailer = new RecordingNotificationMailer();

        $this->announce($mailer);

        $this->assertSame([], $mailer->mailboxes);
        $this->assertSame([], $this->deduplicator->claims);
    }

    /**
     * @return iterable<string, array{DocumentState|null}>
     */
    public static function provideAVersionThatIsGoneIsNotToldAndNotClaimedCases(): iterable
    {
        yield 'erased' => [DocumentState::Erased];

        yield 'absent' => [null];
    }

    public function testTheNoticeIsOnePerVersion(): void
    {
        $this->announce(new RecordingNotificationMailer());

        $this->assertSame([[self::DOCUMENT, AnnounceDocumentVersionHandler::class]], $this->deduplicator->claims);
    }

    public function testASecondDeliveryTellsNobodyAgain(): void
    {
        $this->deduplicator = RecordingDomainEventHandlerDeduplicator::rejecting();
        $mailer = new RecordingNotificationMailer();

        $this->announce($mailer);

        $this->assertSame([], $mailer->mailboxes);
    }

    private function announce(NotificationMailer $mailer): void
    {
        $documents = $this->createStub(DocumentListingRepository::class);
        $documents->method('find')->willReturnMap([
            [FixedTenantContext::ORGANIZATION_ID, self::DOCUMENT, $this->document()],
        ]);
        $sealer = $this->createStub(EnvelopeEncryptor::class);
        $sealer->method('decryptMany')->willReturn([self::DOCUMENT => $this->name]);

        (new AnnounceDocumentVersionHandler(
            new SendAdministratorNotice(
                $this->deduplicator,
                $mailer,
                InMemoryAdministratorMailboxes::holding('one@erpify.test', 'two@erpify.test'),
                new NullLogger(),
            ),
            new FixedTenantContext(),
            $documents,
            new MailedPreviewLink(
                new DocumentNameOpener($sealer),
                new AppBaseUrl($this->appBaseUrl, 'prod'),
                $this->readEnabled,
                $this->logger,
            ),
        ))(new AnnounceDocumentVersionMessage(self::DOCUMENT, self::PREDECESSOR));
    }

    private function document(): ?DocumentListRow
    {
        return $this->state instanceof DocumentState ? new DocumentListRow(
            self::DOCUMENT,
            self::PREDECESSOR,
            self::PREDECESSOR,
            $this->state,
            \str_repeat('0', 64),
            1,
            'scope',
            null === $this->name ? null : 'sealed',
            null,
            null,
            null,
            SystemClock::now(),
        ) : null;
    }
}
