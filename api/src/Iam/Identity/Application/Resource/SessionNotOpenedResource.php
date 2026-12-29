<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Resource;

/**
 * Wire contract of a credential that WAS replaced for a person who could not be signed in after: the 200 that stands
 * where a 204 says "done, and here is your session". It is no problem document, because nothing the caller asked for
 * failed, and it names the reason because the caller has just proven who they are.
 */
final readonly class SessionNotOpenedResource
{
    public const string ACCESS_SUSPENDED = 'access-suspended';

    public function __construct(public string $reason)
    {
    }
}
