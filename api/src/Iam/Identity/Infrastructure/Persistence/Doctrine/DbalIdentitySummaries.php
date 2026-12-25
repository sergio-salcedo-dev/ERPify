<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\CorruptIdentityRow;
use Erpify\Iam\Identity\Application\Directory\IdentitySummaries;
use Erpify\Iam\Identity\Application\Directory\IdentitySummary;
use JsonException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link IdentitySummaries} over `identity_user` via plain DBAL: one primary-key `IN` probe for the whole
 * batch, selecting the four display columns and nothing else — never a hydration, so the credential and the
 * lockout state are not read at all.
 *
 * `id` is a `uuid` column, so Postgres compares the bound strings canonically and an id spelled in upper case
 * still matches; the result is keyed by the id as the database returns it. The empty batch returns before
 * touching the connection.
 */
#[AsAlias(IdentitySummaries::class)]
final readonly class DbalIdentitySummaries implements IdentitySummaries
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @throws CorruptIdentityRow when a row holds something a summary cannot be built from
     */
    #[Override]
    public function forIds(array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, email, status, roles FROM identity_user WHERE id IN (:ids)',
            ['ids' => $userIds],
            ['ids' => ArrayParameterType::STRING],
        );

        $summaries = [];

        foreach ($rows as $row) {
            $summary = $this->summaryOf($row);
            $summaries[$summary->userId] = $summary;
        }

        return $summaries;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function summaryOf(array $row): IdentitySummary
    {
        $id = $row['id'] ?? null;
        $email = $row['email'] ?? null;
        $status = $row['status'] ?? null;
        $roles = $row['roles'] ?? null;

        if (!\is_string($id) || !\is_string($email) || !\is_string($status) || !\is_string($roles)) {
            throw CorruptIdentityRow::columnIsNotReadable('identity_user.{id,email,status,roles}');
        }

        return new IdentitySummary($id, $email, $status, $this->rolesOf($roles));
    }

    /**
     * An entry that is not a token is dropped, as {@see \Erpify\Iam\Identity\Domain\Entity\User::roles()}
     * drops it: it grants nothing, and refusing it would take the whole page down over one member.
     *
     * @return list<string>
     */
    private function rolesOf(string $json): array
    {
        try {
            $decoded = \json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw CorruptIdentityRow::columnIsNotReadable('identity_user.roles');
        }

        if (!\is_array($decoded)) {
            throw CorruptIdentityRow::columnIsNotReadable('identity_user.roles');
        }

        return \array_values(\array_filter($decoded, \is_string(...)));
    }
}
