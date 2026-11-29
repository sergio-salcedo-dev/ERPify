<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Domain;

use Throwable;

/**
 * A refusal whose writes are the record of it: thrown from inside a unit of work, it asks the transaction boundary
 * to COMMIT what the unit wrote so far and then to let the refusal propagate, where any other throwable rolls the
 * unit back.
 *
 * It exists for counters that bound guessing. A wrong code counted on a row and then refused by a throw would roll
 * the count back with the request, so the cap would never be reached; the refusal is the very moment the count
 * must stick. Declaring that on the exception, rather than making every caller return a sentinel out of its
 * closure and throw after the commit, keeps the rule in the one class that counts and leaves the callers' control
 * flow alone.
 *
 * **Everything written before the throw commits**, the caller's own writes included, so it may be thrown only
 * where nothing the caller wrote earlier in the same unit must be undone by the refusal. A unit nested inside
 * another commits its savepoint and passes the refusal up, so the outer unit commits too: the whole transaction,
 * never a part of it.
 */
interface CommittedRefusal extends Throwable
{
}
