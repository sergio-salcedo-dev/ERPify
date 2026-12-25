<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use Erpify\Shared\Http\Infrastructure\Responder\BareResourceResponder;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use Erpify\Shared\Kernel\Application\Result;
use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Shared\Search\Infrastructure\Http\SearchResponder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;

/**
 * One action per shape {@see \Erpify\Tests\Support\OpenApi\OperationReader} has to tell apart. Never routed
 * and never instantiated: the reader reflects it and parses this file.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one action per case
 * @SuppressWarnings("PHPMD.TooManyMethods") one action per case
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it names every responder the reader recognises
 * @SuppressWarnings("PHPMD.UnusedFormalParameter") a parameter is there to be reflected, not used
 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") a flag is the shortest way to a two-status answer
 */
final readonly class WidgetController
{
    use AnswersFromATrait;

    private const int MADE = Response::HTTP_CREATED;

    public function __construct(
        private WidgetMapper $mapper,
        private ResourceResponder $resourceResponder,
        private SearchResponder $searchResponder,
        private ResponderInterface $responder,
        private BareResourceResponder $bareResourceResponder,
    ) {
    }

    public function show(string $id, int $page): Response
    {
        return $this->resourceResponder->respond($this->mapper->find($id, $page));
    }

    public function create(#[StrictRequestPayload] CreateWidgetCommand $command, Request $request): Response
    {
        return $this->resourceResponder->respond(
            $this->mapper->named($command->name . $request->getMethod()),
            Response::HTTP_CREATED,
        );
    }

    public function createLoosely(#[MapRequestPayload] CreateWidgetCommand $command): Response
    {
        return $this->resourceResponder->respond(
            new WidgetResource($command->name, 1, null, Colour::Red),
            status: Response::HTTP_ACCEPTED,
        );
    }

    public function upsert(#[StrictRequestPayload] CreateWidgetCommand $command, bool $created): Response
    {
        return $this->resourceResponder->respond(
            $this->mapper->toResource(),
            $created ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    public function search(#[MapQueryString] SearchQuery $query = new SearchQuery()): Response
    {
        return $this->searchResponder->respond($this->mapper->toPage(), $query, 'widget_search');
    }

    public function listAll(): Response
    {
        $response = $this->resourceResponder->respondCollection($this->mapper->toResources());
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function listMapped(): Response
    {
        $resources = \array_map(fn (int $index): object => $this->mapper->toResource(), [1, 2]);

        return $this->resourceResponder->respondCollection($resources);
    }

    public function either(): Response
    {
        return $this->resourceResponder->respond($this->mapper->toEither());
    }

    public function bare(): JsonResponse
    {
        return $this->bareResourceResponder->respond($this->mapper->toResource());
    }

    public function remove(): Response
    {
        return $this->responder->respond(Result::noContent());
    }

    public function accept(): Response
    {
        return new Response(status: Response::HTTP_ACCEPTED);
    }

    public function delegated(): Response
    {
        return $this->answer();
    }

    public function handBuiltJson(): JsonResponse
    {
        return new JsonResponse(['total' => 1]);
    }

    public function handBuiltResult(): Response
    {
        return $this->responder->respond(Result::ok(['status' => 'ok']));
    }

    public function bytes(): Response
    {
        return new Response('bytes');
    }

    public function untypedMapper(): Response
    {
        return $this->resourceResponder->respond((object) $this->mapper->toArray());
    }

    public function computedStatus(int $status): Response
    {
        return $this->resourceResponder->respond($this->mapper->toResource(), $status);
    }

    public function bodilessWrite(): Response
    {
        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    public function twoBodies(bool $part): Response
    {
        if ($part) {
            return $this->resourceResponder->respond(new WidgetPartResource('p', null));
        }

        return $this->resourceResponder->respond($this->mapper->toResource());
    }

    /** Two callers hand one helper different resources: its parameter has no single type. */
    public function throughAParameter(bool $part): Response
    {
        if ($part) {
            return $this->ok(new WidgetPartResource('p', null));
        }

        return $this->ok($this->mapper->toResource());
    }

    public function oneBranchUnread(bool $json): Response
    {
        if ($json) {
            return JsonResponse::fromJsonString('{}');
        }

        return $this->resourceResponder->respond($this->mapper->toResource());
    }

    public function throughAStaticHelper(): Response
    {
        return self::gone();
    }

    public function responderAsAnArgument(ResourceResponder $responder): Response
    {
        return $responder->respond($this->mapper->toResource());
    }

    public function rewrittenAfterwards(): Response
    {
        $response = $this->resourceResponder->respond($this->mapper->toResource());
        $response->setStatusCode(Response::HTTP_ACCEPTED);

        return $response;
    }

    public function collectionWithMeta(): Response
    {
        return $this->resourceResponder->respondCollection($this->mapper->toResources(), ['total' => 1]);
    }

    public function bodyUnderNoContent(): Response
    {
        return $this->resourceResponder->respond($this->mapper->toResource(), Response::HTTP_NO_CONTENT);
    }

    public function ownStatusConstant(): Response
    {
        return $this->resourceResponder->respond($this->mapper->toResource(), self::MADE);
    }

    public function responderNotCalled(): Response
    {
        return ($this->resourceResponder->respond(...))($this->mapper->toResource());
    }

    public function inheritedHelper(): Response
    {
        return $this->fromElsewhere();
    }

    private function ok(object $resource): Response
    {
        return $this->resourceResponder->respond($resource);
    }

    private static function gone(): Response
    {
        return new Response(status: Response::HTTP_GONE);
    }

    private function answer(): Response
    {
        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
