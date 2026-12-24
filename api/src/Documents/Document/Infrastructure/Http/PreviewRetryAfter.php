<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Http;

use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Renders `Retry-After` on the 503 the preview route answers: every one of them means "the page cannot be rendered
 * now" (the renderer is down or full, another request is rendering the document, every render place is taken), and
 * each clears within a render's length. Scoped to that route by name, so it publishes no delay for any other 503.
 */
final class PreviewRetryAfter
{
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();

        if (
            UploadRoutes::PREVIEW === $event->getRequest()->attributes->get('_route')
            && Response::HTTP_SERVICE_UNAVAILABLE === $response->getStatusCode()
        ) {
            $response->headers->set('Retry-After', (string) PreviewPolicy::RETRY_AFTER_SECONDS);
        }
    }
}
