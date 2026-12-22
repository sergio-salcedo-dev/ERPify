<?php

declare(strict_types=1);

namespace Erpify\Shared\ErrorContract\Domain\Exception;

/**
 * Marker for a request whose body is only acceptable with a declared length and arrived without one: 411. Raised
 * before any byte of the body is read, by an endpoint that holds the bytes it receives
 * against the length declared up front.
 */
interface LengthRequired extends ClientError
{
}
