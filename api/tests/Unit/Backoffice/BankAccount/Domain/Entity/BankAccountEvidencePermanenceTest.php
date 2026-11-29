<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity;

use Doctrine\ORM\Mapping\Entity;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A link never changes account and is never rewritten: a way to re-point it would let an account be deleted, or its
 * holder erased, while the certificate proving it lived on under another account. Pinned on the class itself, so a
 * setter, a non-readonly field or a writable mapping reds here before any route can use it.
 *
 * @internal
 */
#[CoversClass(BankAccountEvidence::class)]
final class BankAccountEvidencePermanenceTest extends TestCase
{
    public function testEveryFieldIsReadonly(): void
    {
        $class = new ReflectionClass(BankAccountEvidence::class);
        $properties = $class->getProperties();

        $this->assertNotSame([], $properties);

        foreach ($properties as $property) {
            $this->assertTrue($property->isReadOnly(), $property->getName() . ' must be readonly');
        }
    }

    public function testTheMappingIsReadOnly(): void
    {
        $attributes = (new ReflectionClass(BankAccountEvidence::class))->getAttributes(Entity::class);

        $this->assertCount(1, $attributes);
        $this->assertTrue($attributes[0]->newInstance()->readOnly, 'the ORM must never write a change to a link');
    }
}
