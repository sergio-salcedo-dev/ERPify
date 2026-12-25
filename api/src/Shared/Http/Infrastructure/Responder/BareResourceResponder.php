<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure\Responder;

use Erpify\Shared\Serialization\Infrastructure\ResourceNormalizer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

/**
 * Answers a resource DTO as the whole body, with no `data` envelope: the published wire contract of the bank
 * total and of the image write routes. Any other endpoint answers through {@see ResourceResponder}.
 */
final readonly class BareResourceResponder
{
    public function __construct(private ResourceNormalizer $normalizer)
    {
    }

    /**
     * @throws ExceptionInterface when normalization fails
     */
    public function respond(object $resource): JsonResponse
    {
        return new JsonResponse($this->normalizer->toArray($resource));
    }
}
