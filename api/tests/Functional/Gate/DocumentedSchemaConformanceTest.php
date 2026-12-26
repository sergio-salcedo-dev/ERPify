<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use ArrayObject;
use Erpify\Shared\ErrorContract\Application\ProblemDetails;
use Erpify\Shared\Http\Infrastructure\Responder\PaginationMeta;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Serialization\Infrastructure\ResourceNormalizer;
use Erpify\Tests\Fixtures\OpenApi\Colour;
use Erpify\Tests\Fixtures\OpenApi\WidgetPartResource;
use Erpify\Tests\Fixtures\OpenApi\WidgetResource;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\OpenApi\OperationReader;
use Erpify\Tests\Support\OpenApi\PayloadSample;
use Erpify\Tests\Support\OpenApi\ResourceSample;
use Erpify\Tests\Support\OpenApi\SchemaFactory;
use Erpify\Tests\Support\OpenApi\SharedSchemas;
use Erpify\Tests\Support\OpenApi\SourceClass;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Holds the schemas of the committed `api/openapi.json` to what the application's own serializer does.
 *
 * The generator reads types; this runs the code. Every schema a response refers to is validated against a
 * real instance of its DTO pushed through {@see ResourceNormalizer} — the service the responders use — so a
 * name converter, an `#[Ignore]`, a `#[SerializedName]` or a normalizer registered for one class shows up as
 * a member the schema does not list. Every schema a request body refers to is turned into a sample payload
 * and denormalized into its DTO with unknown members refused, so a member the document names and the DTO
 * cannot take is an error; the same payload cut down to what the schema requires must still be accepted,
 * with no violation on a member left out; and the query parameters of every operation are denormalized into
 * the DTO its action maps, as text. The two hand-written shared schemas are validated against what their
 * classes emit, and three shapes no resource uses yet — an array shape, an empty map, a Uid — are held to the
 * serializer through a fixture.
 *
 * The instance is built by {@see ResourceSample} with one non-null value per property, so this proves the
 * members and their types on that one instance: not the `null` arm of a nullable member, not every case of an
 * enum, and nothing about validation constraints.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the serializer, the validator, the router and the sample builders
 */
#[CoversNothing]
final class DocumentedSchemaConformanceTest extends KernelTestCase
{
    private const string API_ROOT = __DIR__ . '/../../..';

    private const int MIN_RESPONSE_SCHEMAS = 20;

    private const int MIN_PAYLOAD_SCHEMAS = 15;

    private const int MIN_QUERY_OPERATIONS = 6;

    private CommittedDocument $document;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->document = CommittedDocument::atApiRoot(self::API_ROOT);
    }

    #[Test]
    public function everyResponseSchemaMatchesWhatTheSerializerWrites(): void
    {
        $resourceNormalizer = self::getContainer()->get(ResourceNormalizer::class);
        $this->assertInstanceOf(ResourceNormalizer::class, $resourceNormalizer);
        $names = \array_values(
            \array_diff($this->document->objectSchemasReachableFrom('responses'), [SharedSchemas::PAGINATION]),
        );

        $this->assertGreaterThanOrEqual(self::MIN_RESPONSE_SCHEMAS, \count($names));

        foreach ($names as $name) {
            $written = $resourceNormalizer->toArray((new ResourceSample())->of(SourceClass::named($name)));

            $this->assertConforms($written, $name);
        }
    }

    #[Test]
    public function everyRequestSchemaDescribesAPayloadItsDtoAccepts(): void
    {
        $denormalizer = self::getContainer()->get('serializer');
        $this->assertInstanceOf(DenormalizerInterface::class, $denormalizer);
        $names = $this->document->objectSchemasReachableFrom('requestBody');

        $this->assertGreaterThanOrEqual(self::MIN_PAYLOAD_SCHEMAS, \count($names));

        foreach ($names as $name) {
            $class = SourceClass::named($name);
            $sample = (new PayloadSample($this->document))->of($this->document->schema($name));

            $this->assertIsArray($sample);
            $this->assertConforms($sample, $name);
            $this->assertInstanceOf(
                $class,
                $denormalizer->denormalize(
                    $sample,
                    $class,
                    'json',
                    [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false],
                ),
                $name,
            );
        }
    }

    #[Test]
    public function aPayloadCarryingOnlyWhatItsSchemaRequiresIsAcceptedAndNoOmittedMemberIsMissed(): void
    {
        $denormalizer = self::getContainer()->get('serializer');
        $validator = self::getContainer()->get(ValidatorInterface::class);
        $this->assertInstanceOf(DenormalizerInterface::class, $denormalizer);
        $this->assertInstanceOf(ValidatorInterface::class, $validator);

        foreach ($this->document->objectSchemasReachableFrom('requestBody') as $name) {
            $schema = $this->document->schema($name);
            $sample = (new PayloadSample($this->document))->ofRequiredOnly($schema);
            $this->assertIsArray($sample);

            $payload = $denormalizer->denormalize($sample, SourceClass::named($name), 'json');
            $this->assertIsObject($payload, $name);

            $omitted = \array_diff(\array_keys(Dig::array($schema, 'properties')), \array_keys($sample));
            $missed = [];

            foreach ($validator->validate($payload) as $violation) {
                if (\in_array($violation->getPropertyPath(), $omitted, true)) {
                    $missed[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
                }
            }

            $this->assertSame([], $missed, $name . ' documents as optional a member validation demands.');
        }
    }

    #[Test]
    public function everyDocumentedQueryStringIsOneItsDtoAccepts(): void
    {
        $denormalizer = self::getContainer()->get('serializer');
        $router = self::getContainer()->get('router');
        $this->assertInstanceOf(DenormalizerInterface::class, $denormalizer);
        $this->assertInstanceOf(RouterInterface::class, $router);
        $operations = $this->document->operationsWithAQuery();

        $this->assertGreaterThanOrEqual(self::MIN_QUERY_OPERATIONS, \count($operations));

        foreach ($operations as $operationId) {
            $controller = $router->getRouteCollection()->get($operationId)?->getDefault('_controller');
            $this->assertIsString($controller, $operationId);
            $this->assertTrue(\class_exists($controller), $operationId);
            $classes = (new OperationReader())->read($controller, '__invoke', 'GET', [])->query;
            $this->assertNotSame([], $classes, $operationId . ' documents a query its action maps into no DTO.');

            $sample = \array_map(
                (new PayloadSample($this->document))->of(...),
                $this->document->queryParametersOf($operationId),
            );

            // A query string carries text, and the framework reads it as `csv` for that reason.
            foreach ($classes as $class) {
                $this->assertInstanceOf(
                    $class,
                    $denormalizer->denormalize(self::asText($sample), $class, 'csv', ['filter_bool' => true]),
                    $operationId,
                );
            }
        }
    }

    #[Test]
    public function theFactoryAgreesWithTheSerializerOnTheShapesNoResourceUsesYet(): void
    {
        $resourceNormalizer = self::getContainer()->get(ResourceNormalizer::class);
        $this->assertInstanceOf(ResourceNormalizer::class, $resourceNormalizer);

        $written = $resourceNormalizer->toArray(new WidgetResource(
            'w',
            1,
            null,
            Colour::Blue,
            ['a'],
            new ArrayObject(),
            [new WidgetPartResource('p', Colour::Red)],
            [['seq' => 1], ['seq' => 2, 'note' => null]],
            Uuid::v7(),
        ));

        $schemaFactory = new SchemaFactory();
        $schemaFactory->response(WidgetResource::class);
        $document = CommittedDocument::of(['paths' => [], 'components' => ['schemas' => $schemaFactory->components()]]);

        // An empty map stays an object, an array shape keeps its optional member optional, a Uid is a string.
        $this->assertSame('{}', \json_encode($written['stock'] ?? null, JSON_THROW_ON_ERROR));
        $this->assertIsString($written['ownerId'] ?? null);
        $this->assertSame([], $document->violationsOf($written, 'WidgetResource'));
    }

    #[Test]
    public function thePaginationSchemaMatchesTheEnvelopeTheResponderBuilds(): void
    {
        $this->assertConforms(
            PaginationMeta::fromPage(new Page([], true, false, 3), '/next', null)->toArray(),
            SharedSchemas::PAGINATION,
        );
        $this->assertConforms(
            PaginationMeta::fromPage(Page::empty(), null, null)->toArray(),
            SharedSchemas::PAGINATION,
        );
    }

    #[Test]
    public function theProblemSchemaMatchesTheProblemDocument(): void
    {
        $this->assertConforms(
            (new ProblemDetails('not-found', 'Not found.', 404, null, 'i', 'c'))->toArray(),
            SharedSchemas::PROBLEM,
        );
        $this->assertConforms(
            (new ProblemDetails('validation-failed', 'Invalid.', 422, 'Detail.', 'i', 'c', [
                'violations' => [],
            ]))->toArray(),
            SharedSchemas::PROBLEM,
        );
    }

    /**
     * Every scalar as the text a query string would carry it as.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function asText(array $value): array
    {
        return \array_map(
            static fn (mixed $member): mixed => match (true) {
                \is_array($member) => self::asText($member),
                \is_bool($member) => $member ? 'true' : 'false',
                \is_scalar($member) => (string) $member,
                default => $member,
            },
            $value,
        );
    }

    /**
     * @param array<mixed> $value
     */
    private function assertConforms(array $value, string $schemaName): void
    {
        $this->assertSame(
            [],
            $this->document->violationsOf($value, $schemaName),
            $schemaName . ' does not describe: ' . \json_encode($value, JSON_THROW_ON_ERROR),
        );
    }
}
