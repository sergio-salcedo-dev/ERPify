<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ComposeStackCommands;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every service that consumes messages declares the `DEFAULT_URI` its `php` service declares, in each stack as Compose
 * merges it. A worker without it falls back to the `http://localhost` of `api/.env`, and every link it mails is dead
 * while the mail itself arrives. Every consumer is held to it, whichever transport it reads, so a handler that comes to
 * mail a link finds the address there.
 *
 * It proves the declaration, not the value a deployment gives `SERVER_NAME` or `DEFAULT_URI`.
 *
 * @internal
 */
#[CoversNothing]
final class MailLinkBaseGateTest extends TestCase
{
    /**
     * @param list<string> $overlays
     * @param list<string> $consumers
     */
    #[Test]
    #[DataProvider('provideEveryConsumerLinksWhereTheApplicationIsCases')]
    public function everyConsumerLinksWhereTheApplicationIs(array $overlays, array $consumers): void
    {
        $root = RepositoryRoot::path() ?? $this->fail('The root compose files are unreachable (/app/repo bind mount).');
        $files = \array_map(static fn (string $file): string => $root . '/' . $file, ['compose.yaml', ...$overlays]);
        $consuming = \array_keys(\array_filter(
            ComposeStackCommands::of(...$files),
            static fn (mixed $command): bool => \str_contains(
                \json_encode($command, JSON_THROW_ON_ERROR),
                'messenger:consume',
            ),
        ));
        $base = $this->baseOf('php', $files);

        $this->assertSame($consumers, $consuming);
        $this->assertIsString($base);

        foreach ($consuming as $service) {
            $this->assertSame($base, $this->baseOf($service, $files), $service);
        }
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function provideEveryConsumerLinksWhereTheApplicationIsCases(): iterable
    {
        yield 'development' => [['compose.dev.yaml'], ['messenger_worker']];

        yield 'production' => [['compose.prod.yaml'], ['messenger_worker', 'scheduler_worker']];
    }

    /**
     * @param list<string> $files
     */
    private function baseOf(string $service, array $files): mixed
    {
        $environment = ComposeStackCommands::serviceOf($service, ...$files)['environment'] ?? null;

        return \is_array($environment) ? $environment['DEFAULT_URI'] ?? null : null;
    }
}
