<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * An invitation says whom it is for by the address somebody typed, and what they are asked in for by its roles. Nobody
 * exists because they were invited: a person is created, or found, when they accept.
 *
 * A pending invitation takes the address and the roles from the identity and the membership that were created with it.
 * The membership goes, since nobody joined yet. The identity stays without a credential and is the one that accepting
 * activates; the invitation stops naming it and gets an id of its own, so an act on the pending row reaches no account.
 *
 * A pending invitation whose identity is no longer waiting could not be accepted, and one of several that an
 * organization sent to one address is replaced by its newest: both are revoked. One sent to somebody who already had
 * an account kept no roles, so accepting it gives none.
 *
 * The register shows the members and the pending invitations. Whoever had their invitation withdrawn is in it no more,
 * and `identity:membership:missing` lists them.
 *
 * `down()` refuses when it could not give back what it takes: with several organizations, and while an invitation is
 * pending for an address that has no identity waiting for it.
 */
final class Version20261229170000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Keep the address and the roles in the invitation, and list the pending ones in the register.';
    }

    #[Override]
    public function up(Schema $schema): void
    {
        $this->refuseARoleThePoliciesFilter();

        $this->addSql('DROP VIEW organization_people');
        $this->addSql('ALTER TABLE iam_invitation ADD address VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE iam_invitation ADD roles JSON DEFAULT NULL');

        $this->addSql(<<<'SQL'
            UPDATE iam_invitation i
            SET status = 'REVOKED', updated_at = NOW()
            WHERE i.status IN ('CREATED', 'SENT')
              AND (
                  NOT EXISTS (
                      SELECT 1 FROM identity_user u
                      WHERE u.id = i.invited_user_id AND (u.status = 'INVITED' OR NOT i.provisions_identity)
                  )
                  OR EXISTS (
                      SELECT 1 FROM iam_invitation newer
                      WHERE newer.organization_id = i.organization_id
                        AND newer.invited_user_id = i.invited_user_id
                        AND newer.status IN ('CREATED', 'SENT')
                        AND (newer.created_at, newer.id) > (i.created_at, i.id)
                  )
              )
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE iam_invitation i
            SET address = u.email,
                roles = COALESCE(
                    (
                        SELECT m.roles FROM membership m
                        WHERE i.provisions_identity
                          AND m.user_id = i.invited_user_id AND m.organization_id = i.organization_id
                    ),
                    CAST('[]' AS json)
                )
            FROM identity_user u
            WHERE u.id = i.invited_user_id AND i.status IN ('CREATED', 'SENT')
            SQL);
        $this->addSql(<<<'SQL'
            DELETE FROM membership m
            USING identity_user u
            WHERE u.id = m.user_id AND u.status IN ('INVITED', 'REVOKED')
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE iam_invitation SET invited_user_id = uuidv7() WHERE status IN ('CREATED', 'SENT')
            SQL);

        $this->addSql('ALTER TABLE iam_invitation DROP provisions_identity');
        $this->addSql(<<<'SQL'
            ALTER TABLE iam_invitation ADD CONSTRAINT iam_invitation_names_whom_it_is_for_while_pending CHECK (
                (status IN ('CREATED', 'SENT')) = (address IS NOT NULL)
                AND (address IS NULL) = (roles IS NULL)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_iam_invitation_pending_address ON iam_invitation (organization_id, address)
            WHERE ((status)::text = 'SENT'::text)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE VIEW organization_people WITH (security_invoker = true) AS
            SELECT
                m.organization_id,
                m.user_id AS id,
                u.email,
                m.roles,
                CASE WHEN u.status = 'ACTIVE' THEN m.status ELSE u.status END AS status,
                m.created_at,
                m.updated_at,
                u.avatar_image_id IS NOT NULL AS has_avatar
            FROM membership m
            JOIN identity_user u ON u.id = m.user_id
            UNION ALL
            SELECT
                i.organization_id,
                i.invited_user_id,
                i.address,
                i.roles,
                CAST('INVITED' AS VARCHAR(255)),
                i.created_at,
                i.updated_at,
                false
            FROM iam_invitation i
            WHERE i.status = 'SENT'
            SQL);
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->refuseARoleThePoliciesFilter();
        $this->abortIf(
            true === $this->connection->fetchOne('SELECT COUNT(*) > 1 FROM organization'),
            'With more than one organization the previous version would create, for an invitation of one, an account '
            . 'the others are told about.',
        );

        $ofNobody = $this->connection->fetchOne(<<<'SQL'
            SELECT COUNT(*) FROM iam_invitation i
            WHERE i.status IN ('CREATED', 'SENT')
              AND NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.email = i.address AND u.status = 'INVITED')
            SQL);
        $this->abortIf(
            0 !== $ofNobody,
            \sprintf(
                '%s pending invitation(s) are for an address with no identity waiting, which the previous version '
                . 'needs. Revoke them first with iam:invitation:revoke, and invite again afterwards.',
                \is_int($ofNobody) ? $ofNobody : 'An unknown number of',
            ),
        );

        $this->addSql('DROP VIEW organization_people');
        $this->addSql('DROP INDEX uniq_iam_invitation_pending_address');
        $this->addSql('ALTER TABLE iam_invitation DROP CONSTRAINT iam_invitation_names_whom_it_is_for_while_pending');

        $this->addSql(<<<'SQL'
            UPDATE iam_invitation i SET invited_user_id = u.id FROM identity_user u
            WHERE u.email = i.address AND i.status IN ('CREATED', 'SENT')
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO membership (id, organization_id, user_id, roles, status, created_at, updated_at)
            SELECT uuidv7(), i.organization_id, i.invited_user_id, i.roles, 'ACTIVE', i.created_at, i.updated_at
            FROM iam_invitation i
            WHERE i.status IN ('CREATED', 'SENT')
            SQL);

        $this->addSql('ALTER TABLE iam_invitation ADD provisions_identity BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('UPDATE iam_invitation SET provisions_identity = TRUE');
        $this->addSql('ALTER TABLE iam_invitation DROP address');
        $this->addSql('ALTER TABLE iam_invitation DROP roles');

        $this->addSql(<<<'SQL'
            CREATE VIEW organization_people WITH (security_invoker = true) AS
            SELECT
                m.organization_id,
                m.user_id AS id,
                u.email,
                m.roles,
                CASE WHEN u.status = 'ACTIVE' THEN m.status ELSE u.status END AS status,
                m.created_at,
                m.updated_at,
                u.avatar_image_id IS NOT NULL AS has_avatar
            FROM membership m
            JOIN identity_user u ON u.id = m.user_id
            UNION ALL
            SELECT
                w.organization_id,
                u.id,
                u.email,
                CAST('[]' AS json),
                u.status,
                u.created_at,
                u.updated_at,
                u.avatar_image_id IS NOT NULL
            FROM (
                SELECT DISTINCT i.organization_id, i.invited_user_id
                FROM iam_invitation i
                WHERE i.provisions_identity AND i.status = 'REVOKED'
            ) w
            JOIN identity_user u ON u.id = w.invited_user_id AND u.status = 'REVOKED'
            WHERE NOT EXISTS (
                SELECT 1 FROM membership m
                WHERE m.user_id = w.invited_user_id AND m.organization_id = w.organization_id
            )
            SQL);
    }

    private function refuseARoleThePoliciesFilter(): void
    {
        $this->abortIf(
            true !== $this->connection->fetchOne(
                'SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user',
            ),
            'The policies of the tables filter this role, so it would see no invitation and change none. Run the '
            . 'migrations as the owner the deployment declares, who is a superuser or has BYPASSRLS.',
        );
    }
}
