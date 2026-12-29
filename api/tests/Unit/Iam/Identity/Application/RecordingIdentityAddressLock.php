<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\IdentityAddressLock;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use Override;
use SensitiveParameter;

/**
 * @internal
 */
final class RecordingIdentityAddressLock implements IdentityAddressLock
{
    /** @var list<string> */
    public array $held = [];

    /** Set when a test is asserting WHERE the address falls among the other locks. */
    public ?LockOrderJournal $lockOrderJournal = null;

    #[Override]
    public function hold(#[SensitiveParameter] Email $email): void
    {
        $this->lockOrderJournal?->locked(LockOrderJournal::IDENTITY_ADDRESS);
        $this->held[] = $email->toString();
    }
}
