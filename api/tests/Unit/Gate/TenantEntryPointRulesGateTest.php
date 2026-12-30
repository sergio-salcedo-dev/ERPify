<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Support\TenancyRegistryRules;
use Erpify\Tests\Support\TenantEntryPoint;
use Erpify\Tests\Support\TenantEntryPointRules;
use Erpify\Tests\Support\TenantEntryPoints;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Drives each rule of {@see TenantEntryPointGateTest} over input that breaks it.
 *
 * @internal
 */
#[CoversNothing]
final class TenantEntryPointRulesGateTest extends TestCase
{
    #[DataProvider('provideALineAgreesWithTheCodeOrIsReportedCases')]
    #[Test]
    public function aLineAgreesWithTheCodeOrIsReported(
        string $line,
        TenantEntryPoint $entryPoint,
        ?string $complaint,
    ): void {
        [$key, $declaration] = TenancyRegistry::parse('thing => ' . $line);
        $violations = TenantEntryPointRules::violations([$key => $declaration], ['thing' => $entryPoint]);

        if (null === $complaint) {
            $this->assertSame([], $violations);

            return;
        }

        $this->assertCount(1, $violations);
        $this->assertStringContainsString($complaint, $violations[0]);
    }

    /**
     * @return iterable<string, array{string, TenantEntryPoint, string|null}>
     */
    public static function provideALineAgreesWithTheCodeOrIsReportedCases(): iterable
    {
        $bare = new TenantEntryPoint(TenantEntryPoint::COMMAND, false);
        $optioned = new TenantEntryPoint(TenantEntryPoint::COMMAND, true);
        $handler = new TenantEntryPoint(TenantEntryPoint::HANDLER, false);
        $marked = new TenantEntryPoint(TenantEntryPoint::HANDLER, true);
        $tick = new TenantEntryPoint(TenantEntryPoint::SCHEDULED, false);

        yield 'a command with its option' => ['tenant-bound :: --organization', $optioned, null];
        yield 'a marked handler' => ['tenant-bound :: stamp', $marked, null];
        yield 'platform with a reason' => ['platform :: housekeeping', $handler, null];
        yield 'a tick' => ['platform :: housekeeping', $tick, null];

        yield 'an option the command lost' => ['tenant-bound :: --organization', $bare, 'its code does not'];
        yield 'an option the line ignores' => ['tenant-bound', $optioned, 'must say'];
        yield 'an attribute the handler lost' => ['tenant-bound :: stamp', $handler, 'its code does not'];
        yield 'a marked handler called platform' => ['platform :: housekeeping', $marked, 'acts for one'];
        yield 'an optioned command called platform' => ['platform :: housekeeping', $optioned, 'acts for one'];
        yield 'a command said to read a stamp' => ['tenant-bound :: stamp', $optioned, '--organization'];
        yield 'tenant-bound with neither' => ['tenant-bound', $bare, 'say how it gets its tenant'];
        yield 'a tenant-bound tick' => ['tenant-bound :: stamp', $tick, 'a tick carries no organization'];
        yield 'platform without a reason' => ['platform', $bare, 'needs its reason'];
        yield 'an unknown verdict' => ['global :: housekeeping', $bare, 'unknown verdict'];
    }

    #[Test]
    public function aTickOneOfWhoseHandlersActsForOneOrganizationIsReported(): void
    {
        $violations = TenantEntryPointRules::violations(
            [
                TenantEntryPoint::class => new TenancyDeclaration('platform', ['housekeeping']),
                'handler' => new TenancyDeclaration('tenant-bound', ['stamp']),
                'other' => new TenancyDeclaration('platform', ['housekeeping']),
            ],
            [
                TenantEntryPoint::class => new TenantEntryPoint(TenantEntryPoint::SCHEDULED, false),
                'handler' => new TenantEntryPoint(TenantEntryPoint::HANDLER, true, [TenantEntryPoint::class]),
                'other' => new TenantEntryPoint(TenantEntryPoint::HANDLER, false, [TenantEntryPoint::class]),
            ],
        );

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('a tick that handler', $violations[0]);
    }

    #[Test]
    public function anUnclassifiedEntryPointAndAStaleLineAreReported(): void
    {
        $violations = TenantEntryPointRules::violations(
            ['gone' => new TenancyDeclaration('platform', ['housekeeping'])],
            ['new' => new TenantEntryPoint(TenantEntryPoint::COMMAND, false)],
        );

        $this->assertSame(
            ['new: ' . TenancyRegistryRules::UNCLASSIFIED, 'gone: classified, but it does not exist.'],
            $violations,
        );
    }

    #[Test]
    public function theReaderSeesWhatAnEntryPointDeclares(): void
    {
        $command = new #[AsCommand('probe:optioned')] class extends Command {
            #[Override]
            protected function configure(): void
            {
                $this->getDefinition()->addOption(OrganizationOption::definition());
            }
        };
        $marked = new #[AsMessageHandler, TenantBound] class {
            public function __invoke(TenancyDeclaration $message): string
            {
                return $message->verdict;
            }
        };
        $methodLevel = new class {
            #[AsMessageHandler(handles: TenantEntryPoint::class)]
            public function handle(): int
            {
                return 0;
            }
        };

        $this->assertDeclares('probe:optioned', TenantEntryPoint::COMMAND, true, $command::class);
        $this->assertDeclares($marked::class, TenantEntryPoint::HANDLER, true, $marked::class, [
            TenancyDeclaration::class,
        ]);
        $this->assertDeclares($methodLevel::class, TenantEntryPoint::HANDLER, false, $methodLevel::class, [
            TenantEntryPoint::class,
        ]);
    }

    #[Test]
    public function aTickDeclaredWithoutAScheduleClassIsRefusedRatherThanMissed(): void
    {
        $task = new #[AsPeriodicTask('1 day')] class {
            public function __invoke(): void
            {
            }
        };

        $this->expectException(RuntimeException::class);

        TenantEntryPoints::declaredBy($task::class);
    }

    #[Test]
    public function aMethodLevelCommandIsRefusedRatherThanMissed(): void
    {
        $command = new class {
            #[AsCommand('probe:method')]
            public function run(): int
            {
                return 0;
            }
        };

        $this->expectException(RuntimeException::class);

        TenantEntryPoints::declaredBy($command::class);
    }

    /**
     * @param class-string $class
     * @param list<string> $handles
     */
    private function assertDeclares(
        string $key,
        string $kind,
        bool $declaresTenant,
        string $class,
        array $handles = [],
    ): void {
        $declared = \array_map(
            static fn (TenantEntryPoint $entryPoint): array => [
                $entryPoint->kind, $entryPoint->declaresTenant, $entryPoint->handles,
            ],
            TenantEntryPoints::declaredBy($class),
        );

        $this->assertSame([$key => [$kind, $declaresTenant, $handles]], $declared);
    }
}
