<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Persistence\Infrastructure\Role;

use Erpify\Shared\Persistence\Infrastructure\Role\DatabaseCredential;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DatabaseCredential::class)]
final class DatabaseCredentialTest extends TestCase
{
    #[Test]
    public function itReadsTheRoleAndThePasswordOfAUrl(): void
    {
        $credential = DatabaseCredential::fromUrl('A_URL', 'postgresql://app:a%2Fb%40c@database:5432/db?charset=utf8');

        $this->assertSame(['app', 'a/b@c'], [$credential->role, $credential->password]);
    }

    #[DataProvider('provideItRefusesAUrlThatGivesNoUsableRoleAndNeverRepeatsItsPasswordCases')]
    #[Test]
    public function itRefusesAUrlThatGivesNoUsableRoleAndNeverRepeatsItsPassword(string $url, string $reason): void
    {
        try {
            DatabaseCredential::fromUrl('A_URL', $url);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('A_URL ' . $reason, $invalidArgumentException->getMessage());
            $this->assertStringNotContainsString('sesame', $invalidArgumentException->getMessage());

            return;
        }

        $this->fail('The URL was accepted.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideItRefusesAUrlThatGivesNoUsableRoleAndNeverRepeatsItsPasswordCases(): iterable
    {
        yield 'unset' => ['', 'names no database role'];
        yield 'not a URL' => ['http:///sesame', 'names no database role'];
        yield 'no role' => ['postgresql://:sesame@database/db', 'names no database role'];
        yield 'no password' => ['postgresql://app@database/db', 'must give its role a password'];
        yield 'an empty password' => ['postgresql://app:@database/db', 'must give its role a password'];
        yield 'a space' => ['postgresql://app:open%20sesame@database/db', 'must give its role a password'];
        yield 'beyond ASCII' => ['postgresql://app:sesame%C3%A9@database/db', 'must give its role a password'];
    }
}
