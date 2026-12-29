<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Domain\Exception;

use LogicException;

/**
 * A release asked on behalf of one organization names an image of another. No path of this application asks for one, so
 * it is a fault to look at and never an outcome: the image stays, and the request ends among the failed messages.
 */
final class ImageOfAnotherOrganization extends LogicException
{
    public static function create(): self
    {
        return new self('The image to release belongs to another organization than the request.');
    }
}
