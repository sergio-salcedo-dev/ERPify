<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\IdentityAddressLock;
use Erpify\Iam\Identity\Domain\Email;
use Override;
use SensitiveParameter;

/**
 * @internal
 */
final class RecordingIdentityAddressLock implements IdentityAddressLock
{
    /** @var list<string> */
    public array $held = [];

    #[Override]
    public function hold(#[SensitiveParameter] Email $email): void
    {
        $this->held[] = $email->toString();
    }
}
