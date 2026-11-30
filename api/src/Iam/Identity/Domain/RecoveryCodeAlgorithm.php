<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

use SensitiveParameter;

/**
 * The single-use recovery codes an enabled second factor carries for the day its authenticator is lost: how they are
 * drawn, how one is recognised, and the digest the factor row keeps in place of each.
 *
 * A port for the reason {@see TotpAlgorithm} is one: the encoding, the normalisation of what a person types and the
 * keyed hash are knowledge belonging to Infrastructure, and the use cases only learn "these are the digests" and
 * "this code's digest is X". It is factor-agnostic on purpose: a WebAuthn factor would carry recovery codes too.
 *
 * **The digest is keyed by the factor's own secret.** The secret is held only sealed, under the factor's envelope
 * key, so a copy of the database alone cannot test a guessed code against a digest; and destroying that key — a
 * disable, a reset, an erasure — leaves every digest of the factor unverifiable as well. A code carries enough
 * entropy that a fast keyed hash is the right transform: a slow key derivation would buy nothing against a value that
 * is already infeasible to guess, and would add one to every second step that presents a code.
 */
interface RecoveryCodeAlgorithm
{
    /** How many codes one issue holds. */
    public const int CODES_PER_ISSUE = 10;

    /**
     * {@see CODES_PER_ISSUE} fresh, distinct codes drawn from a CSPRNG, with their digests under `$factorSecret`.
     */
    public function issue(#[SensitiveParameter] string $factorSecret): IssuedRecoveryCodes;

    /**
     * The digest of `$code` under `$factorSecret`, or `null` when `$code`, once normalised, is not shaped like a
     * recovery code — so one call tells the caller which kind of code it was handed. A code's shape is the
     * presenter's own choice, so branching on it tells them nothing they did not send.
     */
    public function digest(
        #[SensitiveParameter]
        string $factorSecret,
        #[SensitiveParameter]
        string $code,
    ): ?string;
}
