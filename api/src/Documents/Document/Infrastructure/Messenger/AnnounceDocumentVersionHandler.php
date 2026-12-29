<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Messenger;

use Erpify\Shared\Mailer\Application\AdministratorNotice;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Mails the administrators of the organization that a new version was filed. They are who may read any document
 * (`document.download`, held by ADMIN alone), so the mail tells nobody of a document they could not open.
 *
 * The mail names documents by id: a file name is sealed, and who filed the version is in its custody trail.
 */
#[AsMessageHandler]
#[TenantBound]
final readonly class AnnounceDocumentVersionHandler
{
    /** The client's page for one document. */
    private const string PREVIEW_PATH = '/backoffice/documents/%s/preview';

    public function __construct(
        private SendAdministratorNotice $administrators,
        private TenantContext $tenant,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $appBaseUrl,
    ) {
    }

    public function __invoke(AnnounceDocumentVersionMessage $message): void
    {
        $this->administrators->send(new AdministratorNotice(
            // A version is filed once, so its own id is what makes the notice one.
            $message->documentId,
            self::class,
            $this->tenant->organizationId(),
            'erpify.documents.document.version_filed',
            new MailPhrase('document_version.subject'),
            [
                new NotificationField(new MailPhrase('document_version.document'), $message->documentId),
                new NotificationField(new MailPhrase('document_version.follows'), $message->predecessorId),
                new NotificationField(
                    new MailPhrase('document_version.preview'),
                    \rtrim($this->appBaseUrl, '/') . \sprintf(self::PREVIEW_PATH, $message->documentId),
                ),
            ],
        ));
    }
}
