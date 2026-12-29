<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\ComposeStackCommands;
use Erpify\Tests\Support\PhpSource;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Static gate over who talks to the realtime hub, which knows nothing of organizations: a topic is all that keeps one
 * apart from another. `RealtimeTopic` cannot be written without its organization, so what is left to close is a second
 * way to the hub that takes a plain string.
 *
 * It matches the NAME of the library, for the reason {@see TenantContextOwnershipGateTest} gives.
 *
 * **What a green does not prove:** that a listed file publishes for the right organization, which its own tests and
 * the ones at the hub ask; a class name composed at runtime; a client that speaks HTTP to the hub by
 * itself; or a directive a deployment adds to the hub from outside these files.
 *
 * @internal
 */
#[CoversNothing]
final class RealtimeOwnershipGateTest extends TestCase
{
    private const string TALKS_TO_THE_HUB = '/\bMercure\\\|\\\Mercure\b|\bmercure_publish\b/i';

    private const string SPELLS_A_TOPIC = '/urn:erpify\b/i';

    #[Test]
    public function onlyTheTwoAdaptersTalkToTheHub(): void
    {
        $this->assertSame([
            'Shared/Realtime/Infrastructure/MercureRealtimePublisher.php',
            'Shared/Realtime/Infrastructure/RealtimeSubscription.php',
        ], $this->filesMatching(self::TALKS_TO_THE_HUB));
    }

    #[Test]
    public function onlyTheTopicSpellsAnAddress(): void
    {
        $this->assertSame(
            ['Shared/Realtime/Domain/RealtimeTopic.php'],
            $this->filesMatching(self::SPELLS_A_TOPIC),
        );
    }

    #[Test]
    #[DataProvider('provideAnotherWayToTheHubIsSeenCases')]
    public function anotherWayToTheHubIsSeen(string $source, bool $seen): void
    {
        $this->assertSame(
            $seen,
            1 === \preg_match(self::TALKS_TO_THE_HUB, PhpSource::withoutComments('<?php ' . $source)),
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function provideAnotherWayToTheHubIsSeenCases(): iterable
    {
        yield 'an import' => ['use Symfony\Component\Mercure\HubInterface;', true];

        yield 'a grouped import' => ['use Symfony\Component\{Mercure\HubInterface};', true];

        yield 'an alias of the namespace' => ['use Symfony\Component\Mercure as Hub;', true];

        yield 'an inline name' => ['new \Symfony\Component\Mercure\Update("x", "y");', true];

        yield 'the function of the embedded hub' => ['\mercure_publish("x", "y");', true];

        yield 'a comment' => ['// Symfony\Component\Mercure\HubInterface', false];
    }

    /**
     * The hub's own block admits no stream without a cookie, which the tests at the hub ask. This is the one variable
     * that adds to it: only the development stack may set it.
     *
     * @param list<string> $overlays
     */
    #[Test]
    #[DataProvider('provideOnlyDevelopmentAddsToTheHubCases')]
    public function onlyDevelopmentAddsToTheHub(array $overlays, bool $adds): void
    {
        $root = RepositoryRoot::path() ?? $this->fail('The root compose files are unreachable (/app/repo bind mount).');
        $environment = ComposeStackCommands::serviceOf(
            'php',
            ...\array_map(static fn (string $file): string => $root . '/' . $file, ['compose.yaml', ...$overlays]),
        )['environment'] ?? null;

        $this->assertIsArray($environment);
        $this->assertArrayHasKey('MERCURE_URL', $environment);
        $this->assertSame(
            $adds,
            \str_contains(\json_encode($environment, JSON_THROW_ON_ERROR), 'MERCURE_EXTRA_DIRECTIVES'),
        );
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function provideOnlyDevelopmentAddsToTheHubCases(): iterable
    {
        yield 'production' => [['compose.prod.yaml'], false];

        yield 'the rehearsal of production' => [['compose.prod.yaml', 'compose.rehearsal.yaml'], false];

        yield 'development' => [['compose.dev.yaml'], true];
    }

    /** @return list<string> */
    private function filesMatching(string $pattern): array
    {
        $files = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $source = PhpSource::withoutComments((string) \file_get_contents($file->getPathname()));

            if (1 === \preg_match($pattern, $source)) {
                $files[] = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1);
            }
        }

        \sort($files);

        return $files;
    }
}
