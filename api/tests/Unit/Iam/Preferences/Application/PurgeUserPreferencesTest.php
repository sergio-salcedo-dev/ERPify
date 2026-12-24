<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Application\PurgeUserPreferences;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(PurgeUserPreferences::class)]
final class PurgeUserPreferencesTest extends TestCase
{
    public function testItDeletesTheSubjectsRowAndNobodyElses(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $subject = Uuid::generate();
        $other = Uuid::generate();
        $repository->save(UserPreferences::defaultsFor(Uuid::generate(), $subject));
        $repository->save(UserPreferences::defaultsFor(Uuid::generate(), $other));

        $erased = (new PurgeUserPreferences($repository))->eraseReferencesTo($subject);

        $this->assertSame(['preferences' => 1], $erased->byHolder());
        $this->assertNull($repository->findByUserId($subject));
        $this->assertInstanceOf(UserPreferences::class, $repository->findByUserId($other));
    }

    public function testASecondPassFindsNothing(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $subject = Uuid::generate();
        $repository->save(UserPreferences::defaultsFor(Uuid::generate(), $subject));
        $purge = new PurgeUserPreferences($repository);
        $purge->eraseReferencesTo($subject);

        $this->assertSame(['preferences' => 0], $purge->eraseReferencesTo($subject)->byHolder());
    }

    public function testItRefusesAnIdThatIsNotAUuidBeforeTheStoreIsTouched(): void
    {
        $this->expectException(InvalidUuidException::class);

        (new PurgeUserPreferences(new InMemoryUserPreferencesRepository()))->eraseReferencesTo('not-a-uuid');
    }
}
