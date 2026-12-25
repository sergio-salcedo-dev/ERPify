<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Data only: makes earlier revocations leave what one leaves now, a `REVOKED` identity with no membership.
 *
 * Two kinds of row come in. A `REVOKED` identity that kept its membership. And an `INVITED` one whose every invitation
 * is dead, at least one of them by revocation: it was revoked by a version that pulled the invitation alone, so
 * nobody can accept, resend or revoke it any more. That one is withdrawn first. Its own live invitation excludes a
 * person who is really pending, a lapsed one included, because a lapsed invitation is still `SENT`; an `INVITED`
 * identity with no invitation at all is left alone, since nothing says it was revoked. No event is appended for the
 * withdrawal: the revocation of the invitation is already in the log.
 *
 * `down()` gives every `REVOKED` identity a membership again, which is the state the code it returns to writes and
 * expects. The organization comes from the invitation that granted it. It cannot restore the membership's own id, nor
 * its instant, for which it takes the identity's creation, written in the same transaction; and it leaves the
 * identities withdrawn here `REVOKED`, because nothing tells them from the others. An erased identity is absent
 * from `identity_user`, so no erased person's id comes back.
 */
final class Version20261225223000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Withdraw the identities a revoked invitation left pending, and remove the memberships of revoked people.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE identity_user u
            SET status = 'REVOKED', updated_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'
            WHERE u.status = 'INVITED'
              AND EXISTS (SELECT 1 FROM iam_invitation i WHERE i.invited_user_id = u.id AND i.status = 'REVOKED')
              AND NOT EXISTS (
                  SELECT 1 FROM iam_invitation i
                  WHERE i.invited_user_id = u.id AND i.status IN ('CREATED', 'SENT', 'ACCEPTED')
              )
            SQL);
        $this->addSql(<<<'SQL'
            DELETE FROM membership m
            USING identity_user u
            WHERE u.id = m.user_id
              AND u.status = 'REVOKED'
            SQL);
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            INSERT INTO membership (id, user_id, organization_id, created_at, updated_at)
            SELECT DISTINCT ON (u.id) uuidv7(), u.id, i.organization_id, u.created_at, u.created_at
            FROM identity_user u
            JOIN iam_invitation i ON i.invited_user_id = u.id
            WHERE u.status = 'REVOKED'
            ORDER BY u.id, i.id
            ON CONFLICT (user_id) DO NOTHING
            SQL);
    }
}
