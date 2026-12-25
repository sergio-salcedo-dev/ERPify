<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * The envelope a responder puts around what it is handed.
 *
 * @internal contract-generator support
 */
enum ResponseKind
{
    /** `{ "data": <resource> }` */
    case Single;

    /** `<resource>`: the DTO is the whole body */
    case Bare;

    /** `{ "data": [<resource>, …] }` */
    case Collection;

    /** `{ "data": [<resource>, …], "pagination": { … } }` */
    case Page;

    /** A status line and no body. */
    case Empty;
}
