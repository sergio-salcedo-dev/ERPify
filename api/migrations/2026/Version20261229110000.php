<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Moves what a person may do, and whether they may work, from the person to their membership of an organization.
 *
 * `identity_user.roles` is dropped with the copy and not one release later: a version that still read it would go on
 * answering with a role somebody has lost since, and one that found every identity `ACTIVE` would let in a person whose
 * organization suspended them. Without the column that version cannot read an identity at all, so it refuses everybody
 * instead.
 *
 * A membership written by somebody who does not name them has no role. One of a person who does not exist is suspended.
 * A suspended person who is a member of nothing has nowhere to keep the suspension, so they are deactivated: they could
 * not work before and cannot after.
 *
 * The lockouts are counted for everybody from here on, because who is an administrator is a question about an
 * organization and the failed sign-in that counts one names none. An alert owed says to which organization, or none
 * while nobody has worked it out yet.
 *
 * `organization_people` is who an organization's register shows. It runs as whoever reads it, so the policies of the
 * tables under it hold.
 *
 * `down()` refuses with more than one organization: a role held in one of them would become a role in all. The previous
 * version sends the alert of a lockout from the counters and reads no owed row of one, so a lockout whose alert waits is
 * owed again and its row goes. It counts for administrators alone, so everybody else owes nothing.
 *
 * Both need a role no policy filters. The tables force their policies on their own owner, so for any other role a copy
 * would match no row, report nothing, and be followed by the end of the only place the roles were in. Both also check
 * the copy before they drop what it came from.
 */
final class Version20261229110000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Hold the roles and the suspension of a person in their membership of an organization.';
    }

    #[Override]
    public function up(Schema $schema): void
    {
        $this->refuseARoleThePoliciesFilter();

        $ofNoOrganization = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM identity_user u WHERE u.status <> 'REVOKED' "
            . 'AND NOT EXISTS (SELECT 1 FROM membership m WHERE m.user_id = u.id)',
        );
        $this->warnIf(
            0 !== $ofNoOrganization,
            \sprintf(
                '%s account(s) belong to no organization, so their roles have nowhere to go and are lost, and those that '
                . 'were suspended become deactivated. None of them could sign in. List them with '
                . 'identity:membership:missing, and give one its roles again with identity:membership:grant --role.',
                \is_int($ofNoOrganization) ? $ofNoOrganization : 'An unknown number of',
            ),
        );

        $this->addSql("ALTER TABLE membership ADD roles JSON DEFAULT '[]' NOT NULL");
        $this->addSql("ALTER TABLE membership ADD status VARCHAR(255) DEFAULT 'ACTIVE' NOT NULL");
        $this->addSql(<<<'SQL'
            UPDATE membership m
            SET roles = u.roles, status = CASE WHEN u.status = 'SUSPENDED' THEN 'SUSPENDED' ELSE 'ACTIVE' END
            FROM identity_user u
            WHERE u.id = m.user_id
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE membership m
            SET status = 'SUSPENDED'
            WHERE NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = m.user_id)
            SQL);

        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (
                    SELECT 1 FROM membership m JOIN identity_user u ON u.id = m.user_id
                    WHERE CAST(m.roles AS jsonb) <> CAST(u.roles AS jsonb)
                       OR (m.status = 'SUSPENDED') <> (u.status = 'SUSPENDED')
                ) THEN
                    RAISE EXCEPTION 'A membership does not say what the account said; the roles were not dropped.';
                END IF;
            END $$
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE identity_user u
            SET status = CASE
                WHEN EXISTS (SELECT 1 FROM membership m WHERE m.user_id = u.id) THEN 'ACTIVE'
                ELSE 'DEACTIVATED'
            END
            WHERE u.status = 'SUSPENDED'
            SQL);
        $this->addSql('ALTER TABLE identity_user DROP roles');

        $this->addSql('ALTER TABLE identity_user RENAME privileged_lockout_seq TO lockout_seq');
        $this->addSql('ALTER TABLE identity_user RENAME privileged_lockout_reported_seq TO lockout_reported_seq');
        $this->addSql('ALTER TABLE identity_user RENAME privileged_lockout_alerted_at TO lockout_alerted_at');
        $this->addSql('ALTER TABLE identity_owed_administrator_alert ADD organization_id UUID DEFAULT NULL');

        $this->addSql("ALTER TABLE event_store ADD CONSTRAINT event_store_membership_has_organization CHECK (aggregate_type <> 'Organization.Membership' OR tenant_id IS NOT NULL)");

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

    #[Override]
    public function down(Schema $schema): void
    {
        $this->refuseARoleThePoliciesFilter();
        $this->abortIf(
            true === $this->connection->fetchOne('SELECT COUNT(*) > 1 FROM organization'),
            'With more than one organization the previous version would give a person, in every one of them, the roles '
            . 'they hold in one.',
        );

        $this->addSql('DROP VIEW organization_people');
        $this->addSql('ALTER TABLE event_store DROP CONSTRAINT event_store_membership_has_organization');

        $this->addSql(<<<'SQL'
            UPDATE identity_user
            SET lockout_reported_seq = lockout_seq - 1, lockout_alerted_at = NULL
            WHERE lockout_seq > 0
              AND id IN (SELECT user_id FROM identity_owed_administrator_alert WHERE kind = 'sign-in-lock')
            SQL);
        $this->addSql("DELETE FROM identity_owed_administrator_alert WHERE kind = 'sign-in-lock'");
        $this->addSql('ALTER TABLE identity_owed_administrator_alert DROP organization_id');
        $this->addSql('ALTER TABLE identity_user RENAME lockout_seq TO privileged_lockout_seq');
        $this->addSql('ALTER TABLE identity_user RENAME lockout_reported_seq TO privileged_lockout_reported_seq');
        $this->addSql('ALTER TABLE identity_user RENAME lockout_alerted_at TO privileged_lockout_alerted_at');

        $this->addSql('ALTER TABLE identity_user ADD roles JSON');
        $this->addSql(<<<'SQL'
            UPDATE identity_user u
            SET roles = m.roles,
                status = CASE WHEN u.status = 'ACTIVE' AND m.status = 'SUSPENDED' THEN 'SUSPENDED' ELSE u.status END
            FROM membership m
            WHERE m.user_id = u.id
            SQL);
        $this->addSql("UPDATE identity_user SET roles = '[]' WHERE roles IS NULL");
        $this->addSql('ALTER TABLE identity_user ALTER roles SET NOT NULL');
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (
                    SELECT 1 FROM membership m JOIN identity_user u ON u.id = m.user_id
                    WHERE CAST(m.roles AS jsonb) <> CAST(u.roles AS jsonb)
                       OR (m.status = 'SUSPENDED' AND u.status = 'ACTIVE')
                ) THEN
                    RAISE EXCEPTION 'An account does not say what the membership said; the roles were not dropped.';
                END IF;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE identity_user
            SET privileged_lockout_reported_seq = privileged_lockout_seq
            WHERE NOT CAST(roles AS jsonb) @> '["ADMIN"]'
            SQL);

        $this->addSql('ALTER TABLE membership DROP status');
        $this->addSql('ALTER TABLE membership DROP roles');
    }

    private function refuseARoleThePoliciesFilter(): void
    {
        $this->abortIf(
            true !== $this->connection->fetchOne(
                'SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user',
            ),
            'The policies of the tables filter this role, so it would copy nobody and then drop the only copy. Run the '
            . 'migrations as the owner the deployment declares, who is a superuser or has BYPASSRLS.',
        );
    }
}
