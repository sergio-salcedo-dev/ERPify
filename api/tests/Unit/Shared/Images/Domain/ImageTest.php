<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Images\Domain;

use DateTimeInterface;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") each public method is one rule of the entity
 */
#[CoversClass(Image::class)]
final class ImageTest extends TestCase
{
    public function testConstructingWithValidValuesExposesAllAccessors(): void
    {
        $digest = \hash('sha256', 'quadrant-fixture');
        $id = ImageId::generate();

        $image = new Image($id, FixedTenantContext::ORGANIZATION_ID, $digest, 'image/jpeg', 32, 24, 12345);

        $this->assertTrue($id->equals($image->id()));
        $this->assertSame($digest, $image->digest());
        $this->assertSame('image/jpeg', $image->mediaType());
        $this->assertSame(32, $image->width());
        $this->assertSame(24, $image->height());
        $this->assertSame(12345, $image->byteSize());
        // The stamp is the instant of the clock the aggregate read, compared as a formatted value: the
        // objects are compared for identity by `assertSame`, and that holds only because the suite's double
        // hands out its backing instance un-cloned — every other clock in the tree mints a fresh one per
        // read, `SymfonyClock` included, which is what the ambient clock becomes inside a functional test.
        $this->assertSame(
            SystemClock::now()->format(DateTimeInterface::ATOM),
            $image->createdAt()->format(DateTimeInterface::ATOM),
        );
    }

    public function testRejectsADigestShorterThanSixtyFourHexCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Image(ImageId::generate(), FixedTenantContext::ORGANIZATION_ID, 'abc123', 'image/png', 10, 10, 100);
    }

    public function testRejectsADigestWithNonHexCharacters(): void
    {
        $notHex = \str_repeat('g', 64);

        $this->expectException(InvalidArgumentException::class);

        new Image(ImageId::generate(), FixedTenantContext::ORGANIZATION_ID, $notHex, 'image/png', 10, 10, 100);
    }

    public function testRejectsANonPositiveWidth(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \hash('sha256', 'x'),
            'image/png',
            0,
            10,
            100,
        );
    }

    public function testRejectsANonPositiveHeight(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \hash('sha256', 'x'),
            'image/png',
            10,
            0,
            100,
        );
    }

    public function testRejectsANonPositiveByteSize(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \hash('sha256', 'x'),
            'image/png',
            10,
            10,
            0,
        );
    }

    public function testRejectsAnEmptyMediaType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Image(ImageId::generate(), FixedTenantContext::ORGANIZATION_ID, \hash('sha256', 'x'), '   ', 10, 10, 100);
    }

    /**
     * 63 hex digits and a newline are 64 characters, and PCRE's `$` matches before a trailing newline —
     * so the length check and an unanchored `$` both pass a value that is not a SHA-256 digest. `digest`
     * is the module's only integrity anchor and it is persisted, so the guard is anchored with `D`.
     */
    public function testADigestPaddedWithANewlineIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \str_repeat('a', 63) . "\n",
            'image/png',
            10,
            10,
            100,
        );
    }

    /**
     * The whole surface, and it has to be the whole surface.
     *
     * The earlier version of this read the CONSTRUCTOR SIGNATURE and called it "the complete list of what
     * this aggregate can ever hold". That was never true of a Doctrine entity and is now visibly untrue:
     * `$id` and `$createdAt` are declared in the class body and mapped as columns without appearing in the
     * signature at all. A `private string $conservationContract` written the same way, with its accessor,
     * satisfied a signature check and reached the database — which is exactly the field this test exists
     * to keep out.
     *
     * So both sets are pinned in full: every declared property and every public method. `final` plus a
     * class-level `readonly` still carries the argument that no mutation surface can be added later; what
     * it never carried is the argument that no FIELD can, and those are different claims.
     */
    public function testADerivativeCarriesThePartOfItsOriginAndAPartNeedsAnOriginAndCountsFromOne(): void
    {
        $origin = new DerivativeOrigin('Documents.Document', '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1e01');

        $this->assertSame(3, $this->imageOf($origin, 3)->originPart());
        $this->assertNull($this->imageOf($origin, null)->originPart(), 'a derivative of the origin as a whole');
        $this->assertNull($this->imageOf(null, null)->originPart(), 'a fungible image');

        foreach ([[null, 1], [$origin, 0], [$origin, -2]] as [$refusedOrigin, $refusedPart]) {
            try {
                $this->imageOf($refusedOrigin, $refusedPart);
                $this->fail('A part without an origin, or below one, must be refused.');
            } catch (InvalidArgumentException $refusal) {
                $this->assertStringContainsString('origin part', $refusal->getMessage());
            }
        }
    }

    public function testAnImageIsOfAnOrganizationOrOfNobody(): void
    {
        $this->assertSame(
            FixedTenantContext::ORGANIZATION_ID,
            $this->ownedBy(FixedTenantContext::ORGANIZATION_ID)->organizationId(),
        );
        $this->assertNull($this->ownedBy(null)->organizationId());

        $this->expectException(InvalidUuidException::class);
        $this->ownedBy('not-a-uuid');
    }

    public function testADerivativeAlwaysHasAnOrganization(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->ownedBy(null, new DerivativeOrigin('Documents.Document', '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1e01'));
    }

    private function ownedBy(?string $organizationId, ?DerivativeOrigin $origin = null): Image
    {
        return new Image(ImageId::generate(), $organizationId, \str_repeat('a', 64), 'image/png', 1, 1, 1, $origin);
    }

    private function imageOf(?DerivativeOrigin $origin, ?int $part): Image
    {
        return new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \str_repeat('a', 64),
            'image/png',
            1,
            1,
            1,
            $origin,
            $part,
        );
    }

    /**
     * @SuppressWarnings("PHPMD.ExcessiveMethodLength") the whole surface of the class, listed
     */
    public function testHasNoConservationContractSurfaceByConstruction(): void
    {
        $reflection = new ReflectionClass(Image::class);

        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->isReadOnly());

        $constructor = $reflection->getConstructor();
        $this->assertInstanceOf(ReflectionMethod::class, $constructor);

        $parameterNames = \array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName(),
            $constructor->getParameters(),
        );

        $this->assertSame(
            ['id', 'organizationId', 'digest', 'mediaType', 'width', 'height', 'byteSize', 'origin', 'originPart'],
            $parameterNames,
        );

        $propertyNames = \array_map(
            static fn (ReflectionProperty $property): string => $property->getName(),
            $reflection->getProperties(),
        );
        \sort($propertyNames);

        $this->assertSame(
            [
                'byteSize',
                'createdAt',
                'digest',
                'height',
                'id',
                'mediaType',
                'organizationId',
                'originId',
                'originPart',
                'originType',
                'width',
            ],
            $propertyNames,
            'the persisted state is exactly the eleven fields (the origin pair is ADR D8, its part D9); a new property '
            . 'is a column',
        );

        $methodNames = \array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
        );
        \sort($methodNames);

        $this->assertSame(
            [
                '__construct',
                'byteSize',
                'createdAt',
                'digest',
                'height',
                'id',
                'isDependent',
                'mediaType',
                'organizationId',
                'origin',
                'originPart',
                'width',
            ],
            $methodNames,
            'eleven readers and the constructor — no mutator, and no method that reclassifies the image',
        );
    }
}
