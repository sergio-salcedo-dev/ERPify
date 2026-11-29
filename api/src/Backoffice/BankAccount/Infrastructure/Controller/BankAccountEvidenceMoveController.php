<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Controller;

use Erpify\Backoffice\BankAccount\Application\Command\MoveBankAccountEvidenceCommand;
use Erpify\Backoffice\BankAccount\Application\Evidence\MoveBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Infrastructure\Security\BankAccountPermission;
use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use Erpify\Shared\Kernel\Application\Result;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Moves one evidence link onto another bank account (`bankAccount.attachEvidence`, the attach's own verb: correcting
 * where a document is filed is managing links, not a wider power). Answers 204; the evidence leaves this account's
 * listing and appears in the other's.
 */
#[Route(
    '/bank-accounts/{id}/evidence/{evidenceId}',
    name: 'backoffice_bank_account_evidence_move',
    defaults: ['_audit_resource_type' => 'BankAccount'],
    methods: ['PATCH'],
)]
#[IsGranted(BankAccountPermission::ATTACH_EVIDENCE)]
final readonly class BankAccountEvidenceMoveController
{
    public function __construct(
        private MoveBankAccountEvidence $moveEvidence,
        private ResponderInterface $responder,
    ) {
    }

    public function __invoke(
        string $id,
        string $evidenceId,
        #[StrictRequestPayload]
        MoveBankAccountEvidenceCommand $command,
    ): Response {
        $this->moveEvidence->move($id, $evidenceId, $command);

        return $this->responder->respond(Result::noContent());
    }
}
