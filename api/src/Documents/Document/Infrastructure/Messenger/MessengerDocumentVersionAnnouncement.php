<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Messenger;

use Erpify\Documents\Document\Application\Upload\DocumentVersionAnnouncement;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Dispatches {@see AnnounceDocumentVersionMessage} on the default bus, which stamps it with the organization in context
 * and routes it to `async`: the message commits with the version, and the mail is sent afterwards.
 */
#[AsAlias(DocumentVersionAnnouncement::class)]
final readonly class MessengerDocumentVersionAnnouncement implements DocumentVersionAnnouncement
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    #[Override]
    public function announce(string $documentId, string $predecessorId): void
    {
        $this->messageBus->dispatch(new AnnounceDocumentVersionMessage($documentId, $predecessorId));
    }
}
