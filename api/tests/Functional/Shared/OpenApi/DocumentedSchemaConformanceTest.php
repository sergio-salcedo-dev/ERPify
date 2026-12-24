<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\OpenApi;

use Erpify\Shared\ErrorContract\Application\ProblemDetails;
use Erpify\Shared\Http\Infrastructure\Responder\PaginationMeta;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Serialization\Infrastructure\ResourceNormalizer;
use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\OpenApi\PayloadSample;
use Erpify\Tests\Support\OpenApi\ResourceSample;
use Erpify\Tests\Support\OpenApi\SharedSchemas;
use Erpify\Tests\Support\OpenApi\SourceClass;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Holds the schemas of the committed `api/openapi.json` to what the application's own serializer does.
 *
 * The generator reads types; this runs the code. Every schema a response refers to is validated against a
 * real instance of its DTO pushed through {@see ResourceNormalizer} — the service the responders use — so a
 * name converter, an `#[Ignore]`, a `#[SerializedName]` or a normalizer registered for one class shows up as
 * a member the schema does not list. Every schema a request body refers to is turned into a sample payload
 * and denormalized into its DTO with unknown members refused, so a member the document names and the DTO
 * cannot take is an error. The two hand-written shared schemas are validated against what their classes emit.
 *
 * The instance is built by {@see ResourceSample} with one non-null value per property, so this proves the
 * members and their types on that one instance: not the `null` arm of a nullable member, not every case of an
 * enum, and nothing about validation constraints.
 *
 * @internal
 */
#[CoversNothing]
final class DocumentedSchemaConformanceTest extends KernelTestCase
{
    private const string API_ROOT = __DIR__ . '/../../../..';

    private const int MIN_RESPONSE_SCHEMAS = 20;

    private const int MIN_PAYLOAD_SCHEMAS = 15;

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
