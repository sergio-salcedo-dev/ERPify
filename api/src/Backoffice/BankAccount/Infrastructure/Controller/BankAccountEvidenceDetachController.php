<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Controller;

use Erpify\Backoffice\BankAccount\Application\Evidence\DetachBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Infrastructure\Security\BankAccountPermission;
use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface;
use Erpify\Shared\Kernel\Application\Result;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Removes one evidence link of a bank account (`bankAccount.attachEvidence`, the attach's own verb: undoing a link is
 * managing links, not a wider power). The document stays filed. Answers 204.
 */
#[Route(
    '/bank-accounts/{id}/evidence/{evidenceId}',
    name: 'backoffice_bank_account_evidence_detach',
    defaults: ['_audit_resource_type' => 'BankAccount'],
    methods: ['DELETE'],
)]
#[IsGranted(BankAccountPermission::ATTACH_EVIDENCE)]
final readonly class BankAccountEvidenceDetachController
{
    public function __construct(
        private DetachBankAccountEvidence $detachEvidence,
        private ResponderInterface $responder,
    ) {
    }

    public function __invoke(string $id, string $evidenceId): Response
    {
        $this->detachEvidence->detach($id, $evidenceId);

        return $this->responder->respond(Result::noContent());
    }
}
