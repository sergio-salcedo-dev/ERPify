<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Application\SubjectErasureReconciler;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@see SubjectErasureReconciler} via plain DBAL. A single `NOT EXISTS` join between the keystore's
 * destroyed keys and the `GDPR_SUBJECT_ERASED` audit entries: a destroyed key whose scope has no matching
 * entry is an unreconciled erasure. The reverse (evidence without a destroyed key) is expected — a subject
 * with no personal data ever keyed still records its erasure — so only this direction is a divergence.
 *
 * Three kinds of tombstone are outside this reconciliation by construction. An `aborted-upload` one closes a
 * scope whose write never completed, and a `credential-retired` one on a SECOND-FACTOR scope closes the key of a
 * factor its holder or an administrator removed while the person stays (a disable, a reset): no erasure happened, so
 * no entry exists to match, and the reason is written by the statement that destroys the key, so no second write can
 * be missing. Both conditions are required: a `credential-retired` label on any other scope is reported, and a
 * second-factor scope destroyed by an erasure is labelled `erasure` and stays reconciled. Which classes may write the
 * label is pinned by `CredentialRetiredDestroyReasonGateTest`. A `Document` scope's
 * erasure is recorded in the document's own custody, not as a `GDPR_SUBJECT_ERASED` audit entry, and is
 * reconciled against the document rows there; read here, every erased document would diverge for ever.
 *
 * It runs on the sweep connection: an entry belongs to the organization of whoever erased, or to none, and on the
 * application's connection every destroyed key would be reported as one nothing attests.
 */
#[AsAlias(SubjectErasureReconciler::class)]
final readonly class DbalSubjectErasureReconciler implements SubjectErasureReconciler
{
    private const string ERASURE_ACTION = AuditErasureEvidence::SUBJECT_ERASED;

    private const string DOCUMENT_SCOPE_PREFIX = EncryptionScopeId::DOCUMENT_TYPE . ':';

    private const string SECOND_FACTOR_SCOPE_PREFIX = EncryptionScopeId::SECOND_FACTOR_TYPE . ':';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $sweepConnection,
    ) {
    }

    #[Override]
    public function unreconciledScopes(): array
    {
        $scopes = $this->sweepConnection->fetchFirstColumn(
            'SELECT k.encryption_scope_id FROM dek_keystore k '
            . 'WHERE k.destroyed_at IS NOT NULL '
            . 'AND k.destroy_reason IS DISTINCT FROM :abortedUpload '
            . 'AND NOT (k.destroy_reason IS NOT DISTINCT FROM :credentialRetired '
            . 'AND starts_with(k.encryption_scope_id, :secondFactorScopePrefix)) '
            . 'AND NOT starts_with(k.encryption_scope_id, :documentScopePrefix) '
            . 'AND NOT EXISTS ('
            . 'SELECT 1 FROM audit_log a '
            . "WHERE a.action = :action AND a.metadata->>'encryption_scope_id' = k.encryption_scope_id) "
            . 'ORDER BY k.encryption_scope_id',
            [
                'action' => self::ERASURE_ACTION,
                'abortedUpload' => DestroyReason::AbortedUpload->value,
                'credentialRetired' => DestroyReason::CredentialRetired->value,
                'secondFactorScopePrefix' => self::SECOND_FACTOR_SCOPE_PREFIX,
                'documentScopePrefix' => self::DOCUMENT_SCOPE_PREFIX,
            ],
        );

        return \array_values(\array_filter($scopes, \is_string(...)));
    }
}
