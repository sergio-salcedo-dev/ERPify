<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Messenger;

use Erpify\Documents\Document\Application\Listing\DocumentNameOpener;
use Erpify\Documents\Document\Application\Listing\NameSource;
use Erpify\Documents\Document\Domain\Projection\DocumentListRow;
use Erpify\Shared\Mailer\Infrastructure\AppBaseUrl;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The link a mail may carry to the client's preview page of a document, or none: only a PDF has a preview, and only
 * while the deployment serves documents at all.
 *
 * A PDF is told by the end of its opened name, as the client tells it (`isPreviewable`). The name stays here.
 */
final readonly class MailedPreviewLink
{
    private const string PATH = '/backoffice/documents/%s/preview';

    public function __construct(
        private DocumentNameOpener $names,
        private AppBaseUrl $appBaseUrl,
        #[Autowire(param: 'documents.read_enabled')]
        private bool $readEnabled,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
    ) {
    }

    public function to(DocumentListRow $document): ?string
    {
        if (!$this->readEnabled || !$this->isPdf($document)) {
            return null;
        }

        $link = $this->appBaseUrl->linkTo(\sprintf(self::PATH, $document->id));

        if (null === $link) {
            $this->logger->error('The mail about a document has no link: DEFAULT_URI is not an https address.', [
                'documentId' => $document->id,
            ]);
        }

        return $link;
    }

    private function isPdf(DocumentListRow $document): bool
    {
        $opened = $this->names->open([NameSource::fromRow($document)])[$document->id] ?? null;

        return 1 === \preg_match('/\.pdf$/iD', \trim($opened->name ?? ''));
    }
}
