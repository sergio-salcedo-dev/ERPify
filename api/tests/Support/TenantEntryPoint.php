<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * One way into the application other than a route, and whether its own code declares that it acts for one
 * organization: `--organization` on a command, `#[TenantBound]` on a handler. A schedule message can declare
 * neither. A handler also says which messages reach it.
 *
 * @internal test support
 */
final readonly class TenantEntryPoint
{
    public const string COMMAND = 'command';

    public const string HANDLER = 'handler';

    public const string SCHEDULED = 'schedule message';

    /**
     * @param list<string> $handles the message classes of a handler, a base class included
     */
    public function __construct(public string $kind, public bool $declaresTenant, public array $handles = [])
    {
    }
}
