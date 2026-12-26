<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Application\Resource;

/**
 * Wire contract of every image write route: the id of the image the owner now holds, never a URL. It is answered
 * bare, with no `data` envelope.
 */
final readonly class HeldImageResource
{
    public function __construct(public string $imageId)
    {
    }
}
