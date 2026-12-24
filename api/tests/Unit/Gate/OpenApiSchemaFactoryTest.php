<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Tests\Fixtures\OpenApi\AccessorResource;
use Erpify\Tests\Fixtures\OpenApi\CreateWidgetCommand;
use Erpify\Tests\Fixtures\OpenApi\WidgetQuery;
use Erpify\Tests\Fixtures\OpenApi\WidgetResource;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\OpenApi\ContractDerivationFailed;
use Erpify\Tests\Support\OpenApi\SchemaFactory;
use Erpify\Tests\Support\OpenApi\SchemaMode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The schema a wire DTO is given, held to the facts the serializer reads off the same class.
 *
 * @internal
 */
#[CoversNothing]
final class OpenApiSchemaFactoryTest extends TestCase
{
    #[Test]
    public function aResourceListsEveryPropertyAsRequiredAndAdmitsNoOther(): void
    {
        $schemaFactory = new SchemaFactory();

        $this->assertSame(
            ['$ref' => '#/components/schemas/WidgetResource'],
            $schemaFactory->response(WidgetResource::class),
        );

        $schema = Dig::array($schemaFactory->components(), 'WidgetResource');

        $this->assertSame(['id', 'size', 'note', 'colour', 'tags', 'stock', 'parts'], Dig::value($schema, 'required'));
        $this->assertFalse(Dig::value($schema, 'additionalProperties'));
        $this->assertSame(
            [
                'id' => ['type' => 'string'],
                'size' => ['type' => 'integer'],
                'note' => ['type' => ['string', 'null']],
                'colour' => ['$ref' => '#/components/schemas/Colour'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'stock' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                'parts' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/WidgetPartResource']],
            ],
            Dig::value($schema, 'properties'),
        );
    }

    #[Test]
    public function aBackedEnumAndANestedResourceBecomeComponentsOfTheirOwn(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->response(WidgetResource::class);

        $components = $schemaFactory->components();

        $this->assertSame(['Colour', 'WidgetPartResource', 'WidgetResource'], \array_keys($components));
        $this->assertSame(['type' => 'string', 'enum' => ['RED', 'BLUE']], Dig::value($components, 'Colour'));
        $this->assertSame(
            ['anyOf' => [['$ref' => '#/components/schemas/Colour'], ['type' => 'null']]],
            Dig::value($components, 'WidgetPartResource', 'properties', 'colour'),
        );
    }

    #[Test]
    public function aPayloadMemberIsRequiredOnlyWhenNothingCanStandInForIt(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->payload(CreateWidgetCommand::class);

        $schema = Dig::array($schemaFactory->components(), 'CreateWidgetCommand');

        // `name` has a default but `NotBlank` refuses it; `colour` is nullable but `NotNull` refuses null.
        $this->assertSame(['name', 'colour'], Dig::value($schema, 'required'));
        $this->assertFalse(Dig::value($schema, 'additionalProperties'));
    }

    #[Test]
    public function constraintsWithASchemaKeywordAreTranslated(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->payload(CreateWidgetCommand::class);

        $properties = Dig::array($schemaFactory->components(), 'CreateWidgetCommand', 'properties');

        $this->assertSame(['type' => 'string', 'minLength' => 1, 'maxLength' => 40], Dig::value($properties, 'name'));
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'uuid'], Dig::value($properties, 'ownerId'));
        $this->assertSame(['$ref' => '#/components/schemas/Colour'], Dig::value($properties, 'colour'));
        $this->assertSame(
            ['type' => 'integer', 'exclusiveMinimum' => 0, 'maximum' => 9],
            Dig::value($properties, 'priority'),
        );
    }

    #[Test]
    public function aPermissivePayloadDoesNotClaimToRefuseUnknownMembers(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->payload(CreateWidgetCommand::class, SchemaMode::Payload);

        $this->assertArrayNotHasKey(
            'additionalProperties',
            Dig::array($schemaFactory->components(), 'CreateWidgetCommand'),
        );
    }

    #[Test]
    public function aQueryMemberIsNeverNullOnlyAbsent(): void
    {
        $this->assertSame(
            [
                ['name' => 'after', 'required' => false, 'schema' => ['type' => 'string']],
                ['name' => 'limit', 'required' => false, 'schema' => ['type' => 'integer']],
            ],
            (new SchemaFactory())->members(WidgetQuery::class),
        );
    }

    #[Test]
    public function theSharedSearchQueryIsStatable(): void
    {
        $names = \array_column((new SchemaFactory())->members(SearchQuery::class), 'name');

        $this->assertSame(['after', 'before', 'limit', 'paginationMode', 'filters', 'sort', 'direction'], $names);
    }

    #[Test]
    public function aResourceWithAPublicAccessorIsRefused(): void
    {
        $this->expectException(ContractDerivationFailed::class);
        $this->expectExceptionMessageIsOrContains('isFresh()');

        (new SchemaFactory())->response(AccessorResource::class);
    }

    #[Test]
    public function oneClassCannotBeBothAResponseAndAPayload(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->response(WidgetResource::class);

        $this->expectException(ContractDerivationFailed::class);
        $this->expectExceptionMessageIsOrContains('claimed twice');

        $schemaFactory->payload(WidgetResource::class);
    }

    #[Test]
    public function anEnumIsSharedBetweenAResponseAndAPayload(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->response(WidgetResource::class);
        $schemaFactory->payload(CreateWidgetCommand::class);

        $this->assertSame(['RED', 'BLUE'], Dig::value($schemaFactory->components(), 'Colour', 'enum'));
    }
}
