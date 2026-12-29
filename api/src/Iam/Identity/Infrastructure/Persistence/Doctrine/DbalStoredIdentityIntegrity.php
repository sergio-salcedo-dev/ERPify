<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Erpify\Iam\Identity\Application\StoredIdentityIntegrity;
use Erpify\Iam\Identity\Application\StoredIdentityProbeFailed;
use Override;

/**
 * {@link StoredIdentityIntegrity} over `identity_user` via plain DBAL — two counts, never a mutation and never
 * a hydration.
 */
final readonly class DbalStoredIdentityIntegrity implements StoredIdentityIntegrity
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function identitiesWithAnUnreadableCredential(): int
    {
        // The empty string and not `IS NULL`: null is the credential-less INVITED state the aggregate models
        // on purpose, while '' is the one value HashedPassword refuses. A null hash on an identity that is
        // past INVITED is a different fault with a different repair, counted separately below.
        return $this->count(
            "SELECT COUNT(*) FROM identity_user WHERE password_hash = ''",
            'identity_user.password_hash',
        );
    }

    #[Override]
    public function admittedIdentitiesWithoutACredential(): int
    {
        // `HashedPassword` never sees a null, so nothing raises and nothing is refused loudly: the firewall's
        // credentials check reads a null password as "cannot authenticate" and answers the same uniform 401 a
        // wrong password gets. The owner is locked out with no signal to distinguish it, and every other
        // control stays green — which is exactly the silence this command exists to break.
        return $this->count(
            "SELECT COUNT(*) FROM identity_user WHERE password_hash IS NULL AND status NOT IN ('INVITED', 'REVOKED')",
            'identity_user.password_hash',
        );
    }

    private function count(string $sql, string $column): int
    {
        try {
            $count = $this->connection->fetchOne($sql);
        } catch (Exception $exception) {
            throw StoredIdentityProbeFailed::reading($column, $exception);
        }

        // PostgreSQL's COUNT is a bigint, which the driver hands back as a string on some builds and an int
        // on others; anything else means the read returned something that is not a count at all.
        if (!\is_numeric($count)) {
            throw StoredIdentityProbeFailed::uncountableResultFrom($column);
        }

        return (int) $count;
    }
}
