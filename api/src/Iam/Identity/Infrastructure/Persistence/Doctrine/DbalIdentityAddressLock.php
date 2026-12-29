<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\IdentityAddressLock;
use Erpify\Iam\Identity\Domain\Email;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see IdentityAddressLock} as an advisory lock keyed by the address. There may be no row to lock, and two addresses
 * whose hashes meet only wait for each other.
 */
#[AsAlias(IdentityAddressLock::class)]
final readonly class DbalIdentityAddressLock implements IdentityAddressLock
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function hold(#[SensitiveParameter] Email $email): void
    {
        $this->connection->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtextextended(:address, 0))',
            ['address' => 'identity-address:' . $email->toString()],
        );
    }
}
