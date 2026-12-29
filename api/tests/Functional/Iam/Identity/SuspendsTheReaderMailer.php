<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Override;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends nothing: what it does is suspend somebody at the moment a mail goes out, half-way through a request.
 */
final readonly class SuspendsTheReaderMailer implements MailerInterface
{
    public function __construct(private Connection $owner, private string $userId)
    {
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") the signature is the interface's
     */
    #[Override]
    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->owner->executeStatement(
            "UPDATE membership SET status = 'SUSPENDED' WHERE user_id = CAST(:id AS uuid)",
            ['id' => $this->userId],
        );
    }
}
