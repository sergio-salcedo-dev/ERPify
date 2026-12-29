<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Messenger;

use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Projection\DocumentListRow;
use Erpify\Documents\Document\Domain\Repository\DocumentListingRepository;
use Erpify\Shared\Mailer\Application\AdministratorNotice;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Mails the administrators of the organization that a new version was filed. They are who may read any document
 * (`document.download`, held by ADMIN alone), so the mail tells nobody of a document they could not open.
 *
 * The mail names documents by id: a file name is sealed, and who filed the version is in its custody trail. A version
 * erased before the mail is made is not told: there is nothing left to look at.
 */
#[AsMessageHandler]
#[TenantBound]
final readonly class AnnounceDocumentVersionHandler
{
    public function __construct(
        private SendAdministratorNotice $administrators,
        private TenantContext $tenant,
        private DocumentListingRepository $documents,
        private MailedPreviewLink $previewLink,
    ) {
    }

    public function __invoke(AnnounceDocumentVersionMessage $message): void
    {
        $organizationId = $this->tenant->organizationId();
        $version = $this->documents->find($organizationId, $message->documentId);

        if (!$version instanceof DocumentListRow || DocumentState::Erased === $version->state) {
            return;
        }

        $fields = [
            new NotificationField(new MailPhrase('document_version.document'), $message->documentId),
            new NotificationField(new MailPhrase('document_version.follows'), $message->predecessorId),
        ];
        $link = $this->previewLink->to($version);

        if (null !== $link) {
            $fields[] = new NotificationField(new MailPhrase('document_version.preview'), $link);
        }

        $this->administrators->send(new AdministratorNotice(
            // A version is filed once, so its own id is what makes the notice one.
            $message->documentId,
            self::class,
            $organizationId,
            'erpify.documents.document.version_filed',
            new MailPhrase('document_version.subject'),
            $fields,
        ));
    }
}
