<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use Erpify\Iam\Invitation\Application\InvitationEmailSender;
use Override;

/**
 * Spy {@see InvitationEmailSender} capturing the recipient and the raw accept token, so a test can assert the
 * invite/resend flow delivers the token to the invitee once. Kept local to the Invitation module's tests.
 *
 * @internal
 */
final class SpyInvitationEmailSender implements InvitationEmailSender
{
    /** @var list<array{recipient: string, token: string}> */
    public array $sent = [];

    /** @var list<string> the organization each mail said it was from, in the order of {@see} */
    public array $organizations = [];

    public function sentCount(): int
    {
        return \count($this->sent);
    }

    #[Override]
    public function send(string $recipientEmail, string $organizationName, string $acceptToken): void
    {
        $this->organizations[] = $organizationName;
        $this->sent[] = ['recipient' => $recipientEmail, 'token' => $acceptToken];
    }
}
