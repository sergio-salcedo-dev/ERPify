<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Iam\Preferences\Infrastructure\Http\UpdateMyPreferencesRequest;
use Erpify\Shared\Search\Application\Http\FilterQuery;
use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Tests\Fixtures\OpenApi\AccessorResource;
use Erpify\Tests\Fixtures\OpenApi\CreateWidgetCommand;
use Erpify\Tests\Fixtures\OpenApi\LooseResource;
use Erpify\Tests\Fixtures\OpenApi\NestedWidgetCommand;
use Erpify\Tests\Fixtures\OpenApi\OptionalWidgetCommand;
use Erpify\Tests\Fixtures\OpenApi\Reserved\Pagination;
use Erpify\Tests\Fixtures\OpenApi\UnvalidatedNestedWidgetCommand;
use Erpify\Tests\Fixtures\OpenApi\WidgetQuery;
use Erpify\Tests\Fixtures\OpenApi\WidgetResource;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\OpenApi\ContractDerivationFailed;
use Erpify\Tests\Support\OpenApi\PayloadConstraints;
use Erpify\Tests\Support\OpenApi\SchemaFactory;
use Erpify\Tests\Support\OpenApi\SchemaMode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The schema a wire DTO is given, held to the facts the serializer reads off the same class.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per reading or refusal
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one fixture class per reading or refusal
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

        $this->assertSame(
            ['id', 'size', 'note', 'colour', 'tags', 'stock', 'parts', 'history', 'ownerId'],
            Dig::value($schema, 'required'),
        );
        $this->assertFalse(Dig::value($schema, 'additionalProperties'));
        $this->assertSame(['type' => 'string'], Dig::value($schema, 'properties', 'id'));
        $this->assertSame(['type' => 'integer'], Dig::value($schema, 'properties', 'size'));
        $this->assertSame(['type' => ['string', 'null']], Dig::value($schema, 'properties', 'note'));
        $this->assertSame(['$ref' => '#/components/schemas/Colour'], Dig::value($schema, 'properties', 'colour'));
        $this->assertSame(
            ['type' => 'array', 'items' => ['type' => 'string']],
            Dig::value($schema, 'properties', 'tags'),
        );
        $this->assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/WidgetPartResource']],
            Dig::value($schema, 'properties', 'parts'),
        );
    }

    #[Test]
    public function anArrayShapeIsAnObjectWithExactlyTheMembersItNames(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->response(WidgetResource::class);

        $this->assertSame(
            [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => ['note' => ['type' => ['string', 'null']], 'seq' => ['type' => 'integer']],
                    'required' => ['seq'],
                    'additionalProperties' => false,
                ],
            ],
            Dig::value($schemaFactory->components(), 'WidgetResource', 'properties', 'history'),
        );
    }

    #[Test]
    public function aMapOnAResponseIsAnArrayObjectAndAUidIsAString(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->response(WidgetResource::class);
        $properties = Dig::array($schemaFactory->components(), 'WidgetResource', 'properties');

        $this->assertSame(
            ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            Dig::value($properties, 'stock'),
        );
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'uuid'], Dig::value($properties, 'ownerId'));
    }

    #[Test]
    #[DataProvider('provideAResponseMemberThatSaysNothingIsRefusedByNameCases')]
    public function aResponseMemberThatSaysNothingIsRefusedByName(string $member, string $reason): void
    {
        $reflection = new ReflectionClass(LooseResource::class);
        $only = new SchemaFactory();

        try {
            $only->response(LooseResource::class);
            $this->fail('A resource with members no schema can state was given one.');
        } catch (ContractDerivationFailed $contractDerivationFailed) {
            // The first unstatable member stops the class; each one is then checked on its own below.
            $this->assertStringContainsString($reflection->getShortName(), $contractDerivationFailed->getMessage());
        }

        $this->assertStringContainsString($reason, self::refusalOf($member));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAResponseMemberThatSaysNothingIsRefusedByNameCases(): iterable
    {
        yield 'a bare array' => ['anything', 'a bare `array` says nothing'];
        yield 'a string-keyed PHP array' => ['stock', 'written `[]` when empty'];
        yield 'a property with no informative type' => ['untyped', 'says nothing about the value it holds'];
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
    public function aPayloadMemberIsRequiredOnlyWhenNothingValidCanStandInForIt(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->payload(CreateWidgetCommand::class);

        $schema = Dig::array($schemaFactory->components(), 'CreateWidgetCommand');

        // `name` defaults to a blank `NotBlank` refuses; `colour` is nullable but `NotNull` refuses null.
        // `code` defaults to an empty string its `Length(min: 3)` refuses. `unit` is `NotBlank` too, and its
        // default is not blank, so it may be left out.
        $this->assertSame(['name', 'colour', 'code'], Dig::value($schema, 'required'));
        $this->assertFalse(Dig::value($schema, 'additionalProperties'));
    }

    #[Test]
    public function aPayloadWhoseMembersAreAllOptionalButRefusesNoneSaysSo(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->payload(UpdateMyPreferencesRequest::class);
        $schemaFactory->payload(OptionalWidgetCommand::class);

        $this->assertSame(1, Dig::value($schemaFactory->components(), 'UpdateMyPreferencesRequest', 'minProperties'));
        $this->assertArrayNotHasKey(
            'minProperties',
            Dig::array($schemaFactory->components(), 'OptionalWidgetCommand'),
            'a payload the API accepts empty',
        );
    }

    #[Test]
    public function aConstraintIsTranslatedOnlyAsFarAsTheValidatorGoes(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->payload(CreateWidgetCommand::class);

        $properties = Dig::array($schemaFactory->components(), 'CreateWidgetCommand', 'properties');

        $this->assertSame(['type' => 'string', 'minLength' => 2, 'maxLength' => 40], Dig::value($properties, 'name'));
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'uuid'], Dig::value($properties, 'ownerId'));
        $this->assertSame(['$ref' => '#/components/schemas/Colour'], Dig::value($properties, 'colour'));
        $this->assertSame(
            ['type' => 'integer', 'exclusiveMinimum' => 0, 'maximum' => 9],
            Dig::value($properties, 'priority'),
        );
        $this->assertSame(
            ['type' => 'string', 'minLength' => 3, 'maxLength' => 8],
            Dig::value($properties, 'code'),
        );
        $this->assertSame(['type' => 'string', 'minLength' => 1], Dig::value($properties, 'unit'));
        // `Choice` passes null on a nullable member.
        $this->assertSame(
            ['type' => ['string', 'null'], 'enum' => ['A', 'B', null]],
            Dig::value($properties, 'grade'),
        );
        // A list of forbidden values is no closed set.
        $this->assertSame(['type' => 'string'], Dig::value($properties, 'channel'));
        $this->assertSame(
            ['$ref' => '#/components/schemas/Colour', 'enum' => ['RED']],
            Dig::value($properties, 'tint'),
        );
    }

    #[Test]
    public function aNestedPayloadIsStatedOnlyWhenTheValidatorDescendsIntoIt(): void
    {
        $schemaFactory = new SchemaFactory();
        $schemaFactory->payload(NestedWidgetCommand::class);

        $this->assertSame(
            ['$ref' => '#/components/schemas/CreateWidgetCommand'],
            Dig::value($schemaFactory->components(), 'NestedWidgetCommand', 'properties', 'validated'),
        );

        $this->expectException(ContractDerivationFailed::class);
        $this->expectExceptionMessageIsOrContains('without #[Assert\Valid]');

        (new SchemaFactory())->payload(UnvalidatedNestedWidgetCommand::class);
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
    public function aPayloadMayCarryABareArrayAndTheSchemaSaysExactlyThat(): void
    {
        $filter = \array_column((new SchemaFactory())->members(FilterQuery::class), 'schema', 'name');

        $this->assertSame(
            ['anyOf' => [['type' => ['array', 'object']], ['type' => 'string']]],
            $filter['value'] ?? null,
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

    #[Test]
    public function aClassNamedLikeASharedSchemaIsRefused(): void
    {
        $this->expectException(ContractDerivationFailed::class);
        $this->expectExceptionMessageIsOrContains('would replace the shared "Pagination" schema');

        (new SchemaFactory())->response(Pagination::class);
    }

    /**
     * What the factory says when a resource holding only the named member of {@see LooseResource} is asked for.
     */
    private static function refusalOf(string $member): string
    {
        $property = new ReflectionProperty(LooseResource::class, $member);
        $propertySchema = new ReflectionMethod(SchemaFactory::class, 'propertySchema');

        try {
            $propertySchema->invoke(new SchemaFactory(), $property, SchemaMode::Response, PayloadConstraints::none());
        } catch (ContractDerivationFailed $contractDerivationFailed) {
            return $contractDerivationFailed->getMessage();
        }

        return '';
    }
}
