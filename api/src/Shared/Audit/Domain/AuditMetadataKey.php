<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Domain;

/**
 * The closed vocabulary of `audit_log.metadata`: every top-level key an entry may carry, with the shape its
 * value must have. `AuditLogEntry::create()` refuses any other key, so a new one is a reviewed edit here and
 * never a literal somebody added at a call site.
 *
 * **Enforced where every row is built, not where its keys are written.** Producers assemble their keys in
 * places a source sweep cannot read — a method returning the array, a ternary choosing between two, a
 * listener forwarding a parameter, a diff appended by the change-capture listener without passing through
 * the logger at all. All of them converge on one constructor, so that is the only point that sees them all.
 *
 * **The key is half of it; the shape is what makes the key mean anything.** A name alone is a declaration
 * that checks itself: `route` would admit a URL path, `refusal` a sentence, and either would carry a person's
 * identifier into the one column no erasure rewrites. Each shape admits countable or server-chosen values
 * only, except the two {@see AuditMetadataShape} names for admitting more. What the vocabulary does not
 * decide is recorded in `docs/adr/audit-activity-log.md` D4.
 */
enum AuditMetadataKey: string
{
    public function shape(): AuditMetadataShape
    {
        return match ($this) {
            self::Route => AuditMetadataShape::RouteName,
            self::Refusal => AuditMetadataShape::Slug,
            self::AuditEventId => AuditMetadataShape::AuditEntryId,
            self::AnonymizedActorId => AuditMetadataShape::Pseudonym,
            self::AffectedRows,
            self::AnonymizedResourceRows,
            self::AnonymizedEventRows,
            self::SessionsDeleted,
            self::ResetTokensDeleted,
            self::RecoverySecretsDeleted,
            self::TotpFactorsDeleted,
            self::MembershipsDeleted,
            self::InvitationsDeleted,
            self::ContextReferencesErased,
            self::AvatarReleaseQueued,
            self::OwedAdministratorAlertsDeleted,
            self::OrphanRoleValueCount,
            self::MalformedRoles,
            self::UnreadableCredentials,
            self::AdmittedWithoutCredential,
            self::Page,
            self::ExportedRows => AuditMetadataShape::Count,
            self::InvitationId => AuditMetadataShape::RecordId,
            self::Resweep, self::Unlocked => AuditMetadataShape::Flag,
            self::EncryptionScopeId => AuditMetadataShape::EncryptionScope,
            self::PreviousRoles, self::NewRoles => AuditMetadataShape::RoleNames,
            self::LockedUntil => AuditMetadataShape::Instant,
            self::OrphanRoleValues => AuditMetadataShape::StoredValues,
            self::ExportedFilters => AuditMetadataShape::SearchFilters,
            self::Changes => AuditMetadataShape::FieldDiff,
            self::Operation => AuditMetadataShape::WriteOperation,
        };
    }

    /**
     * Only the change-capture listener seals a diff's personal values, so the diff and its write operation
     * belong to a `change` entry alone: on any other level the diff would reach storage in clear.
     */
    public function isReservedToChangeEntries(): bool
    {
        return self::Changes === $this || self::Operation === $this;
    }

    case Route = 'route';
    case Refusal = 'refusal';
    case AuditEventId = 'auditEventId';
    case AnonymizedActorId = 'anonymized_actor_id';
    case AffectedRows = 'affected_rows';
    case AnonymizedResourceRows = 'anonymized_resource_rows';
    case AnonymizedEventRows = 'anonymized_event_rows';
    case SessionsDeleted = 'sessions_deleted';
    case ResetTokensDeleted = 'reset_tokens_deleted';
    case RecoverySecretsDeleted = 'recovery_secrets_deleted';
    case TotpFactorsDeleted = 'totp_factors_deleted';
    case MembershipsDeleted = 'memberships_deleted';
    case InvitationsDeleted = 'invitations_deleted';
    case ContextReferencesErased = 'context_references_erased';
    case AvatarReleaseQueued = 'avatar_release_queued';
    case OwedAdministratorAlertsDeleted = 'owed_administrator_alerts_deleted';
    case Resweep = 'resweep';
    case EncryptionScopeId = 'encryption_scope_id';
    case PreviousRoles = 'previous_roles';
    case NewRoles = 'new_roles';
    case InvitationId = 'invitation_id';
    case Unlocked = 'unlocked';
    case LockedUntil = 'lockedUntil';
    case OrphanRoleValues = 'orphan_role_values';
    case OrphanRoleValueCount = 'orphan_role_value_count';
    case MalformedRoles = 'malformed_roles';
    case UnreadableCredentials = 'unreadable_credentials';
    case AdmittedWithoutCredential = 'admitted_without_credential';
    case Page = 'page';
    case ExportedFilters = 'exported_filters';
    case ExportedRows = 'exported_rows';
    case Changes = 'changes';
    case Operation = 'operation';
}
