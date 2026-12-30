<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\ErasureTimedOut;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TimeRanOut;

/**
 * {@see FulfilIdentityErasure} for a request, which gives up instead of keeping the organization waiting: the erasure
 * holds the lock every act on its people takes. Whoever has more rows than the limit allows is erased by the operator's
 * command, which has none.
 *
 * It is apart from the erasure because that one also runs inside a removal, which bounds the whole of both.
 */
final readonly class EraseIdentityInTime
{
    public function __construct(
        private FulfilIdentityErasure $fulfilIdentityErasure,
        private TimeBoundTransaction $timeBoundTransaction,
    ) {
    }

    /**
     * @throws ErasureTimedOut when it could not finish in time; nothing was changed (503). And every refusal of
     *                         {@see FulfilIdentityErasure::execute()}
     */
    public function execute(string $subjectId): FulfilIdentityErasureResult
    {
        try {
            return $this->timeBoundTransaction->run(
                IrreversibleActLimits::ofARequest(),
                fn (): FulfilIdentityErasureResult => $this->fulfilIdentityErasure->execute($subjectId),
            );
        } catch (TimeRanOut $timeRanOut) {
            throw new ErasureTimedOut($timeRanOut);
        }
    }
}
