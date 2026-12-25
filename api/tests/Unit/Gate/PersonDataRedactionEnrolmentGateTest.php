<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Monitoring\Infrastructure\Monolog\PersonDataRedactionProcessor;
use Erpify\Tests\Support\CompiledProductionContainer;
use Erpify\Tests\Support\DumpedChannelLoggers;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every channel logger of the PRODUCTION container carries the person-data redaction rule on the logger itself.
 *
 * The rule is enrolled by tag, so a channel logger the container builds without it writes the person's address
 * into a record `FingersCrossedHandler` buffers and flushes to `php://stderr`, the sink nothing erases. The test
 * container proves the behaviour (`PersonDataRedactionArrivalTest`); it cannot prove the production container, which
 * is a different compilation, so this reads the dumped one.
 *
 * It compiles the prod container of this source tree ({@see CompiledProductionContainer}), then takes every
 * `new \Monolog\Logger('<channel>')` of the dumped class and asks whether the instructions that follow it, up to the
 * end of that service's factory, push the rule ({@see DumpedChannelLoggers}, falsified below on planted factories).
 *
 * What a green proves: each channel logger the dumper emitted is enrolled, `security` and `request` among them. What it
 * does not: that a logger built at run time (`new Logger()` in application code) carries the rule, that the processor
 * does what it says (the arrival test), or anything about a handler-scoped processor. It reads text the Symfony dumper
 * writes, so a change of the dumper's shape reds it rather than passing silently — the floor below guards that.
 *
 * @internal
 */
#[CoversNothing]
final class PersonDataRedactionEnrolmentGateTest extends TestCase
{
    /**
     * A floor, so a dumper whose shape changed (no `new \Monolog\Logger('…')` found) cannot pass by finding nothing.
     */
    private const int MIN_CHANNEL_LOGGERS = 10;

    /**
     * Channels the rule's own documentation names: both write the records the redaction exists for.
     *
     * @var list<string>
     */
    private const array MUST_BE_PRESENT = ['security', 'request', 'app'];

    #[Test]
    public function everyChannelLoggerOfTheProductionContainerCarriesTheRedactionRule(): void
    {
        $loggers = $this->channelLoggers();

        $this->assertGreaterThanOrEqual(
            self::MIN_CHANNEL_LOGGERS,
            \count($loggers),
            'the compiled prod container yielded too few channel loggers: the dumper shape this gate reads changed',
        );

        foreach (self::MUST_BE_PRESENT as $channel) {
            $this->assertArrayHasKey(
                $channel,
                $loggers,
                \sprintf('the prod container has no "%s" channel logger', $channel),
            );
        }

        $unenrolled = \array_keys(\array_filter($loggers, static fn (bool $enrolled): bool => !$enrolled));

        $this->assertSame(
            [],
            $unenrolled,
            'these channel loggers of the production container do not carry the person-data redaction rule, so a '
            . 'record naming a person reaches the buffered handler unredacted: ' . \implode(', ', $unenrolled),
        );
    }

    /**
     * @param list<string>        $sources
     * @param array<string, bool> $expected
     */
    #[Test]
    #[DataProvider('provideAPlantedFactoryIsReadCases')]
    public function aPlantedFactoryIsRead(array $sources, array $expected): void
    {
        $this->assertSame($expected, DumpedChannelLoggers::enrolledIn($sources, PersonDataRedactionProcessor::class));
    }

    /**
     * @return iterable<string, array{list<string>, array<string, bool>}>
     */
    public static function provideAPlantedFactoryIsReadCases(): iterable
    {
        $rule = '$container->privates[\'' . \addcslashes(PersonDataRedactionProcessor::class, '\\') . "']";
        $enrolled = static fn (string $name): string => self::factory("new \\Monolog\\Logger('{$name}')", $rule);
        $bare = static fn (string $name): string => self::factory("new \\Monolog\\Logger('{$name}')", '$other');

        yield 'enrolled' => [[$enrolled('app')], ['app' => true]];

        yield 'not enrolled' => [[$bare('app')], ['app' => false]];

        yield 'a name with digits, a hyphen and capitals' => [[$bare('Oauth2-server')], ['Oauth2-server' => false]];

        yield 'one channel built twice, the first without the rule' => [
            [$bare('app'), $enrolled('app')],
            ['app' => false],
        ];

        yield 'the rule of the next factory in the file is not credited' => [
            [$bare('app') . "\n" . $enrolled('request')],
            ['app' => false, 'request' => true],
        ];
    }

    #[Test]
    public function aLoggerWhoseNameIsNotALiteralIsRefusedRatherThanSkipped(): void
    {
        $this->expectException(LogicException::class);

        DumpedChannelLoggers::enrolledIn(
            [self::factory('new \Monolog\Logger($name)', '$other')],
            PersonDataRedactionProcessor::class,
        );
    }

    /**
     * @return array<string, bool> channel => whether its logger pushes the rule
     */
    private function channelLoggers(): array
    {
        $directory = CompiledProductionContainer::ofThisSource()->directory;
        $loader = \file_get_contents($directory . '/Erpify_KernelProdContainer.php');
        $this->assertIsString($loader, 'the compiled prod container loader could not be read');
        $named = \preg_match('/\bContainer[A-Za-z0-9]{7}\b/', $loader, $match);
        $this->assertSame(1, $named, 'no container directory named');

        $files = \glob($directory . '/' . $match[0] . '/*.php');
        $this->assertIsArray($files);

        $sources = [];

        foreach ($files as $file) {
            $source = \file_get_contents($file);
            $this->assertIsString($source, $file . ' could not be read');
            $sources[] = $source;
        }

        return DumpedChannelLoggers::enrolledIn($sources, PersonDataRedactionProcessor::class);
    }

    private static function factory(string $logger, string $processor): string
    {
        return <<<PHP
                    \$container->privates['logger'] = \$instance = {$logger};

                    \$instance->pushProcessor(({$processor}));

                    return \$instance;
            PHP;
    }
}
