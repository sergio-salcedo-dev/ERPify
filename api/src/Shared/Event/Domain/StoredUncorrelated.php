<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Domain;

/**
 * An event whose `event_store` row is stored without the correlation id of the request that published it.
 *
 * It is declared by an event a request can cause whose path names a person, when the event itself does not name
 * them: the logs keep that path beside the correlation id, and a person's erasure finds event rows by the person's
 * id, so no pass would ever reach this one. An event that names the person needs no marker: the erasure rewrites its
 * row and drops the id there. Only the stored row is affected; the queued message keeps its correlation stamp.
 */
interface StoredUncorrelated
{
}
