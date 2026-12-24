<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Closure;
use Erpify\Documents\Document\Domain\Preview\PreviewRenderLock;
use Override;

/**
 * A render lock a test scripts: it runs `$beforeTaking` at the moment a view asks for the lock — where another
 * request does what it does while this one waits — and then takes `$inner`, or nothing at all when there is none,
 * which is two views that both got past the lock.
 *
 * @internal
 */
final readonly class ScriptedPreviewRenderLock implements PreviewRenderLock
{
    /**
     * @param (Closure(): void)|null $beforeTaking
     */
    public function __construct(
        private ?PreviewRenderLock $inner = null,
        private ?Closure $beforeTaking = null,
    ) {
    }

    #[Override]
    public function whileHolding(string $documentId, callable $work): mixed
    {
        if ($this->beforeTaking instanceof Closure) {
            ($this->beforeTaking)();
        }

        return $this->inner instanceof PreviewRenderLock ? $this->inner->whileHolding($documentId, $work) : $work();
    }
}
