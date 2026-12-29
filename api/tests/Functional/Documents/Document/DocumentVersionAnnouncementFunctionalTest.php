<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\Upload\ClaimedUpload;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Exception\VersionSlotTaken;
use Erpify\Documents\Document\Domain\OriginalFilename;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Documents\Document\Infrastructure\Messenger\AnnounceDocumentVersionMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\MessengerDocumentVersionAnnouncement;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantStamp;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What the commit of an upload leaves on the queue for the administrators of its organization: one message for a new
 * version, and none for a first version or a refused one.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it drives the real commit and reads the real transport
 */
#[CoversClass(AnnounceDocumentVersionMessage::class)]
#[CoversClass(MessengerDocumentVersionAnnouncement::class)]
final class DocumentVersionAnnouncementFunctionalTest extends KernelTestCase
{
    use PlantsVersionSeries;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();
        $this->emptyDocumentTables();
    }

    protected function tearDown(): void
    {
        $this->emptyDocumentTables();
        parent::tearDown();
    }

    #[Test]
    public function aFiledVersionIsAnnouncedForItsOrganizationWithTwoDocumentIdsAndNothingElse(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);

        $second = $this->commitVersion($this->streamingVersionOf($first));

        $queued = $this->announcements();
        $this->assertCount(1, $queued);
        $this->assertSame(
            ['documentId' => $second->documentId(), 'predecessorId' => $first],
            \get_object_vars($queued[0]->getMessage()),
        );
        $this->assertSame(
            FixedTenantContext::ORGANIZATION_ID,
            $queued[0]->last(TenantStamp::class)?->organizationId,
        );
    }

    #[Test]
    public function aFirstVersionIsNotAnnounced(): void
    {
        $intent = $this->plantIntent(Uuid::generate(), UploadIntentState::Streaming);
        $this->mintKey($intent->scopeId);

        $this->commitVersion(new ClaimedUpload(
            $intent->id,
            $intent->scopeId,
            10,
            null,
            OriginalFilename::fromString('first.pdf'),
        ));

        $this->assertSame([], $this->announcements());
    }

    #[Test]
    public function aRefusedVersionIsNotAnnounced(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $this->plantVersion(DocumentState::Received, $first);
        $refused = false;

        try {
            $this->commitVersion($this->streamingVersionOf($first));
        } catch (VersionSlotTaken) {
            $refused = true;
        }

        $this->assertTrue($refused);
        $this->assertSame([], $this->announcements());
    }

    /**
     * @return list<Envelope>
     */
    private function announcements(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        $this->assertInstanceOf(InMemoryTransport::class, $transport);

        return \array_values(\array_filter(
            [...$transport->getSent()],
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof AnnounceDocumentVersionMessage,
        ));
    }
}
