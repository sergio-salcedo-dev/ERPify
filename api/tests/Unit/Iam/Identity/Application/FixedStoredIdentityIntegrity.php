<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\StoredIdentityIntegrity;
use Override;

/**
 * A {@see StoredIdentityIntegrity} that answers with whatever the test seeded, so the control's three
 * outcomes can be exercised without a database.
 *
 * @internal
 */
final readonly class FixedStoredIdentityIntegrity implements StoredIdentityIntegrity
{
    public function __construct(
        private int $unreadableCredentials,
        private int $admittedWithoutCredential = 0,
    ) {
    }

    #[Override]
    public function identitiesWithAnUnreadableCredential(): int
    {
        return $this->unreadableCredentials;
    }

    #[Override]
    public function admittedIdentitiesWithoutACredential(): int
    {
        return $this->admittedWithoutCredential;
    }
}
