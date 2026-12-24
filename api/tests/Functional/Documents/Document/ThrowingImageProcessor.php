<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Shared\Images\Domain\ImageProcessor;
use Override;
use Throwable;

/**
 * An {@see ImageProcessor} that fails every image the way it is told to, so a test can reach a pipeline failure the
 * real processor does not produce on demand.
 *
 * @internal
 */
final readonly class ThrowingImageProcessor implements ImageProcessor
{
    public function __construct(private Throwable $failure)
    {
    }

    #[Override]
    public function process(string $bytes, ?string $declaredMediaType = null): never
    {
        throw $this->failure;
    }
}
