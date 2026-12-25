<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Fixtures\OpenApi\Colour;
use Erpify\Tests\Fixtures\OpenApi\WidgetPartResource;
use Erpify\Tests\Fixtures\OpenApi\WidgetResource;
use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\OpenApi\PayloadSample;
use Erpify\Tests\Support\OpenApi\ResourceSample;
use Erpify\Tests\Support\OpenApi\SourceClass;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

/**
 * The two sample builders the conformance tests stand on, and the reader of the document they validate
 * against. A sample that silently drops a member, or a validator that silently accepts, turns those tests into
 * a green that proves nothing, so each branch is pinned on a small document built here.
 *
 * @internal
 */
#[CoversNothing]
final class OpenApiSamplesTest extends TestCase
{
    #[Test]
    public function aResourceSampleFillsEveryArgumentWithAValueOfItsDeclaredType(): void
    {
        $widget = (new ResourceSample())->of(WidgetResource::class);

        $this->assertInstanceOf(WidgetResource::class, $widget);
        $this->assertSame('x', $widget->id);
        $this->assertSame(1, $widget->size);
        $this->assertSame('x', $widget->note, 'a nullable member is given a value, not null');
        $this->assertSame(Colour::Red, $widget->colour);
        $this->assertSame(['x'], $widget->tags);
        $this->assertSame(['key' => 1], $widget->stock->getArrayCopy());
        $this->assertContainsOnlyInstancesOf(WidgetPartResource::class, $widget->parts);
        $this->assertSame([['note' => 'x', 'seq' => 1]], $widget->history);
        $this->assertInstanceOf(Uuid::class, $widget->ownerId);
    }

    #[Test]
    public function aPayloadSampleFollowsReferencesAndKeepsAClosedSetNarrowerThanWhatItRefersTo(): void
    {
        $sample = new PayloadSample($this->document());
        $schema = $this->document()->schema('Order');

        $this->assertSame(
            [
                'id' => '0190a8f3-5b7a-7c1e-9d2f-3a4b5c6d7e8f',
                'name' => 'xxx',
                'quantity' => 5,
                'state' => 'OPEN',
                'narrowed' => 'CLOSED',
                'lines' => [['sku' => 'x', 'note' => 'x']],
                'maybe' => 'x',
                'flag' => true,
                'ratio' => 1.5,
            ],
            $sample->of($schema),
        );
    }

    #[Test]
    public function aRequiredOnlySampleLeavesOutWhatMayBeOmittedAtEveryDepth(): void
    {
        $sample = new PayloadSample($this->document());

        $this->assertSame(
            ['id' => '0190a8f3-5b7a-7c1e-9d2f-3a4b5c6d7e8f', 'lines' => [['sku' => 'x']]],
            $sample->ofRequiredOnly($this->document()->schema('Order')),
        );
    }

    #[Test]
    public function aRequiredOnlySampleStillCarriesTheFewestMembersTheSchemaAdmits(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['one' => ['type' => 'string'], 'two' => ['type' => 'string']],
            'minProperties' => 1,
        ];

        $this->assertSame(['one' => 'x'], (new PayloadSample($this->document()))->ofRequiredOnly($schema));
    }

    #[Test]
    public function theDocumentReaderReportsWhatAValueBreaksAndNothingWhenItConforms(): void
    {
        $document = $this->document();

        $this->assertSame([], $document->violationsOf(['sku' => 'a'], 'Line'));
        $this->assertNotSame([], $document->violationsOf(['sku' => 1], 'Line'));
        $this->assertNotSame([], $document->violationsOf(['sku' => 'a', 'extra' => true], 'Line'));
        $this->assertSame([], $document->responseViolationsOf('order_get', 200, ['data' => ['sku' => 'a']]));
        $this->assertNotSame([], $document->responseViolationsOf('order_get', 200, ['data' => ['sku' => 1]]));
        $this->assertNotSame([], $document->responseViolationsOf('order_get', 200, ['sku' => 'a']));
        $this->assertSame(['limit' => ['type' => 'integer']], $document->queryParametersOf('order_get'));
        $this->assertSame(['order_get'], $document->operationsWithAQuery());
        $this->assertSame(['Line'], $document->objectSchemasReachableFrom('responses'));
    }

    #[Test]
    public function askingForAStatusAnOperationDoesNotStateIsAnErrorNotAPass(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->document()->responseViolationsOf('order_get', 201, ['data' => ['sku' => 'a']]);
    }

    #[Test]
    public function aSchemaNameResolvesToTheOneClassUnderSrcThatCarriesIt(): void
    {
        $this->assertSame(
            \Erpify\Backoffice\Bank\Application\Resource\BankDetailResource::class,
            SourceClass::named('BankDetailResource'),
        );

        $this->expectException(UnexpectedValueException::class);

        SourceClass::named('NoSuchResourceAnywhere');
    }

    private function document(): CommittedDocument
    {
        $line = ['$ref' => '#/components/schemas/Line'];

        return CommittedDocument::of([
            'paths' => [
                '/orders/{id}' => [
                    'get' => [
                        'operationId' => 'order_get',
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                            [
                                'name' => 'limit',
                                'in' => 'query',
                                'required' => false,
                                'schema' => ['type' => 'integer'],
                            ],
                        ],
                        'responses' => [
                            '200' => ['content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['data' => $line],
                                'required' => ['data'],
                                'additionalProperties' => false,
                            ]]]],
                        ],
                    ],
                ],
            ],
            'components' => ['schemas' => [
                'State' => ['type' => 'string', 'enum' => ['OPEN', 'CLOSED']],
                'Line' => [
                    'type' => 'object',
                    'properties' => ['sku' => ['type' => 'string'], 'note' => ['type' => ['string', 'null']]],
                    'required' => ['sku'],
                    'additionalProperties' => false,
                ],
                'Order' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'format' => 'uuid'],
                        'name' => ['type' => 'string', 'minLength' => 3],
                        'quantity' => ['type' => 'integer', 'minimum' => 5],
                        'state' => ['$ref' => '#/components/schemas/State'],
                        'narrowed' => ['$ref' => '#/components/schemas/State', 'enum' => ['CLOSED']],
                        'lines' => ['type' => 'array', 'items' => $line],
                        'maybe' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                        'flag' => ['type' => 'boolean'],
                        'ratio' => ['type' => 'number'],
                    ],
                    'required' => ['id', 'lines'],
                ],
            ]],
        ]);
    }
}
