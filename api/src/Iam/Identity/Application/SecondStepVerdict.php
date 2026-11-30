<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * The four outcomes of {@see VerifySecondStep}. The callers translate them into the vocabulary of their own surface:
 * a pre-session flow answers a missing code with `second-factor-required` and a refusal with its uniform 401, a
 * session route answers both with `invalid-second-factor-code`.
 */
enum SecondStepVerdict
{
    /** The identity is gone, or no longer `ACTIVE`, under its row lock: there is nobody to prove anything for. */
    case Unavailable;

    /** The identity holds no enabled factor. */
    case NotRequired;

    /** An enabled factor, and no code: nothing was evaluated, spent or counted. */
    case Missing;

    /** The code matched a fresh step of an unlocked factor and is now spent. */
    case Accepted;

    /** The code was refused — counted on the factor row, unless it was the accepted step repeated or over-long. */
    case Refused;
}
