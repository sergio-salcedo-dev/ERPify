<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentSeriesRepository;
use Erpify\Iam\Identity\Infrastructure\Security\CanonicalLoginRateLimiter;
use Erpify\Iam\Invitation\Infrastructure\Security\InvitationCreateThrottle;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Tests\Support\SharedStateRules;
use Erpify\Tests\Support\TenancyRegistryRules;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Drives each rule of `api/.tenant-shared-state` over input that breaks it. The file itself is
 * {@see \Erpify\Tests\Functional\Gate\TenantSharedStateGateTest}'s.
 *
 * @internal
 */
#[CoversNothing]
final class SharedStateRulesGateTest extends TestCase
{
    /**
     * @param array<string, list<string>> $holders
     */
    #[DataProvider('provideALineThatDisagreesWithTheCodeIsReportedCases')]
    #[Test]
    public function aLineThatDisagreesWithTheCodeIsReported(string $line, array $holders, ?string $complaint): void
    {
        [$key, $declaration] = TenancyRegistry::parse($line);
        $violations = SharedStateRules::violations([$key => $declaration], $holders);

        $this->assertSame(null === $complaint ? [] : [$complaint], $violations);
    }

    /**
     * @return iterable<string, array{string, array<string, list<string>>, string|null}>
     */
    public static function provideALineThatDisagreesWithTheCodeIsReportedCases(): iterable
    {
        $knows = InvitationCreateThrottle::class;
        $ignores = CanonicalLoginRateLimiter::class;
        $handed = DbalDocumentSeriesRepository::class;
        $implementation = RowSecurityOrganization::class;

        yield 'keyed by the organization' => ['a => per-organization :: and the address', ['a' => [$knows]], null];
        yield 'shared' => ['a => shared :: the address', ['a' => [$ignores]], null];
        yield 'shared, reached by nobody anyone found' => [
            'a => shared :: the address', ['a' => []], 'a: ' . SharedStateRules::NOBODY_FOUND,
        ];
        yield 'keyed by an organization it is handed' => [
            'a => per-organization :: and the row', ['a' => [$handed]], null,
        ];
        yield 'keyed by what an implementation of the context answers' => [
            'a => per-organization :: and the row', ['a' => [$implementation]], null,
        ];
        yield 'said to be shared by who is handed one' => [
            'a => shared :: the row',
            ['a' => [$handed]],
            'a: ' . $handed . ' takes an organization, so say `per-organization`.',
        ];
        yield 'said to be keyed and is not' => [
            'a => per-organization :: and the address',
            ['a' => [$knows, $ignores]],
            'a: ' . $ignores . ' takes no organization.',
        ];
        yield 'said to be keyed, by nobody' => [
            'a => per-organization :: and the address', ['a' => []], 'a: ' . SharedStateRules::NOBODY_FOUND,
        ];
        yield 'said to be shared and is keyed' => [
            'a => shared :: the address',
            ['a' => [$knows]],
            'a: ' . $knows . ' takes an organization, so say `per-organization`.',
        ];
        yield 'without what its key carries' => ['a => shared', ['a' => [$ignores]], 'a: say what its key carries.'];
        yield 'a verdict that is none' => [
            'a => platform :: x', ['a' => []], 'a: `platform` is not a verdict of this file.',
        ];
        yield 'one that is gone' => ['a => shared :: x', [], 'a: classified, but it does not exist.'];
        yield 'one nobody classified' => [
            'a => shared :: x',
            ['a' => [$ignores], 'b' => []],
            'b: ' . TenancyRegistryRules::UNCLASSIFIED,
        ];
    }

    #[Test]
    public function aStaticIsReadWhereverItIsHeld(): void
    {
        $planted = new class {
            /** @var list<string> */
            public static array $names = [];

            public string $own = '';

            public function next(): int
            {
                /** @var int $count */
                static $count = 0;

                return ++$count;
            }
        };

        $this->assertSame(
            [$planted::class . '::$names', $planted::class . '::next()$count'],
            SharedStateRules::staticsOf($planted::class),
        );
    }
}
