<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Controller;

use Erpify\Documents\Document\Application\Erasure\EraseDocument;
use Erpify\Documents\Document\Domain\Erasure\ErasureLimits;
use Erpify\Documents\Document\Infrastructure\Http\DocumentSeriesMapper;
use Erpify\Documents\Document\Infrastructure\Http\EraseDocumentRequest;
use Erpify\Documents\Document\Infrastructure\Http\UploadRoutes;
use Erpify\Documents\Document\Infrastructure\Security\DocumentPermission;
use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Shared\Access\Infrastructure\Caller;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use Erpify\Shared\Uuid\Domain\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

/**
 * `POST /api/v1/documents/series/{seriesId}/erase`: an operator erases every version of a series that is not `Erased`,
 * newest first, each through the single-document erasure — its own ledger entry and its own transaction — with one
 * reason from the closed list. Gated by `document.erase`, which only the ADMIN wildcard carries.
 *
 * **It re-proves the caller's current password** exactly as the single erasure does, before the use case and so before
 * any ledger write, spending the shared {@see CurrentPasswordProofThrottle} budget; it is classified
 * `credential-affecting` in `api/.credential-proof-policy`. The three collaborators are named in this body because
 * `make php.lint.credential-proof` reads the calls as tokens inside the bound action.
 *
 * Answers 200 with the versions this call erased and those still not `Erased`: **a 200 is not a finished erasure
 * unless `remaining` is empty**. The use case starts no version once its time budget is spent, and the caller repeats
 * the request until nothing remains. It closes the series first, so no version is filed meanwhile; a series already
 * erased answers with both lists empty. 404 for a series with no document, 422 for a reason outside the list or a
 * missing password, the wrong-password problem for a wrong one, and the single erasure's 503s, which stop the run where
 * it stands: versions already erased stay erased.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[Route('/documents/series/{seriesId}/erase', name: UploadRoutes::SERIES_ERASE, methods: ['POST'])]
#[IsGranted(DocumentPermission::ERASE)]
final readonly class EraseDocumentSeriesController
{
    public function __construct(
        private EraseDocument $eraseDocument,
        private ProveActorPassword $proveActorPassword,
        private PasswordHasher $passwordHasher,
        private CurrentPasswordProofThrottle $currentPasswordProofThrottle,
        private Caller $caller,
        private DocumentSeriesMapper $mapper,
        private ResourceResponder $resourceResponder,
        private RequestTimeLimit $timeLimit,
    ) {
    }

    /**
     * @throws ExceptionInterface
     */
    public function __invoke(
        string $seriesId,
        #[StrictRequestPayload]
        EraseDocumentRequest $request,
    ): Response {
        // A malformed id is a request-target error (400 `invalid-uuid`), answered before any lookup.
        Uuid::ensure($seriesId);

        $actorId = $this->caller->userId();

        // Before the use case and so before any ledger write, as the single erasure: nothing here can be undone even
        // from a backup, and the shared per-identity budget is spent first.
        $this->currentPasswordProofThrottle->ensureWithinBudget($actorId);

        $this->proveActorPassword->ensure(
            $actorId,
            fn (HashedPassword $stored): bool => $this->passwordHasher->verify(
                $request->currentPassword,
                $stored->toString(),
            ),
            $request->code,
        );

        // PHP's own limit is shorter than the longest this can run and ends in a fatal error, which could fall between
        // a ledger entry and its transaction.
        $this->timeLimit->arm(
            ErasureLimits::SERIES_START_BUDGET_SECONDS
            + ErasureLimits::VERSION_BOUND_SECONDS
            + ErasureLimits::REQUEST_MARGIN_SECONDS,
        );

        $erasure = $this->eraseDocument->eraseSeries($seriesId, $request->reason, $actorId);

        return $this->resourceResponder->respond($this->mapper->toErasureResource($erasure));
    }
}
