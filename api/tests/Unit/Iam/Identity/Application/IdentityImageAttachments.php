<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Images\Application\ImageAttachment;
use Erpify\Shared\Images\Application\UploadImage;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Tests\Unit\Shared\Images\Application\Double\RefusingImageProcessor;
use Erpify\Tests\Unit\Shared\Images\Application\InMemoryImageRepository;
use Erpify\Tests\Unit\Shared\Images\Application\InMemoryImageStorage;
use Psr\Log\NullLogger;

/**
 * An {@see ImageAttachment} over in-memory collaborators for the identity use cases that only RELEASE an image: the
 * processor refuses, because no case here stores bytes. The identity erasure is the one such caller, and it holds
 * the release to its own transaction through the bus it is given.
 *
 * @internal
 */
final class IdentityImageAttachments
{
    private function __construct()
    {
    }

    public static function over(EventBus $eventBus, TransactionManager $transactions): ImageAttachment
    {
        return new ImageAttachment(
            new UploadImage(
                new RefusingImageProcessor(),
                new InMemoryImageStorage(),
                new InMemoryImageRepository(),
                $transactions,
            ),
            $transactions,
            $eventBus,
            new NullLogger(),
        );
    }

    /**
     * The common case: a release is queued on a bus nobody asserts on, inside an inline transaction.
     */
    public static function detached(?EventBus $eventBus = null): ImageAttachment
    {
        return self::over($eventBus ?? new RecordingEventBus(), new InlineTransactionManager());
    }
}
