<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Backoffice\Bank\Application\Projection\BankCountProjector;
use Erpify\Iam\Session\Domain\Event\SessionStarted;
use Erpify\Shared\Event\Application\Projector;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\PersistentTransportPolicy;
use Erpify\Tests\Support\SourceMethods;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * No projector subscribes to an event about a person. The names a projector subscribes to are the events the policy of
 * `event_store` shows it in every organization, whole, so such a name would put what one organization knows of a person
 * within reach of work done for another. Who is a person is what `api/.persistent-transport-policy` says of the
 * aggregate type. And only the projection reads that way: the methods that open it, and their callers, are listed.
 *
 * **What a green does not prove:** that the payload of the events that are projected names nobody, which the registry
 * does not speak of; nor anything of a projector that computes its names from what its constructor was given, which is
 * read here without one and so fails.
 *
 * @internal
 */
#[CoversNothing]
final class ProjectedPersonEventGateTest extends TestCase
{
    /**
     * The methods that may read the events of every organization, and those that call them. The names a projection
     * opens are the ones its projector subscribes to, so a second caller is a second source of names.
     */
    private const array READS_THE_EVENTS_OF_EVERY_ORGANIZATION = [
        'Shared/Event/Infrastructure/Persistence/DbalEventStore.php' => ['stream'],
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => ['projecting'],
    ];

    private const array CALLS_THE_STREAM_OF_THE_LOG = [
        'Shared/Event/Application/ProjectionRunner.php' => ['project'],
    ];

    /** By its port or by its adapter, whose name ends in the port's. */
    private const string HOLDS_THE_STORE = '/\b\w*EventStore\b/';

    #[Test]
    public function noProjectorSubscribesToAnEventAboutAPerson(): void
    {
        $projected = $this->projectedNames();

        $this->assertArrayHasKey(BankCountProjector::class, $projected, 'the walk finds the projectors there are');

        foreach ($projected as $projector => $names) {
            $this->assertSame([], $this->refused($names), \sprintf(
                '%s reads these in every organization. A read model of people is a decision about who may see them.',
                $projector,
            ));
        }
    }

    #[Test]
    public function anEventAboutAPersonAndOneNobodyDeclaresAreRefused(): void
    {
        $this->assertSame(
            [SessionStarted::eventName(), 'erpify.nobody.declares_it'],
            $this->refused([
                SessionStarted::eventName(),
                'erpify.backoffice.bank.created',
                'erpify.nobody.declares_it',
            ]),
        );
    }

    #[Test]
    public function onlyAProjectionReadsTheEventsOfEveryOrganization(): void
    {
        $this->assertSame(
            self::READS_THE_EVENTS_OF_EVERY_ORGANIZATION,
            SourceMethods::matching('/\bprojecting\b/'),
            'The policy of event_store shows each event of the names this is given, whole and in every organization.',
        );
        $this->assertSame(
            self::CALLS_THE_STREAM_OF_THE_LOG,
            \array_intersect_key(
                SourceMethods::matching('/->\s*stream\s*\(/'),
                \array_flip(SourceMethods::filesMatching(self::HOLDS_THE_STORE)),
            ),
            'Whoever calls EventStore::stream() chooses the names of the events it is shown.',
        );
        $this->assertStringContainsString(
            '->stream($cursor, $projector->subscribedTo(), self::BATCH)',
            (string) \file_get_contents(ApiSourceFiles::root() . '/Shared/Event/Application/ProjectionRunner.php'),
            'the names are those a registered projector subscribes to',
        );
    }

    #[Test]
    public function theStoreIsRecognisedByItsPortAndByItsAdapter(): void
    {
        foreach (['private EventStore $log', 'private DbalEventStore $log'] as $holder) {
            $this->assertMatchesRegularExpression(self::HOLDS_THE_STORE, $holder);
        }

        $this->assertDoesNotMatchRegularExpression(self::HOLDS_THE_STORE, 'private EventStoreSubjectAnonymiser $a');
        $this->assertContains(
            'Shared/Event/Infrastructure/Persistence/DbalEventStore.php',
            SourceMethods::filesMatching(self::HOLDS_THE_STORE),
        );
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function refused(array $names): array
    {
        $policy = PersistentTransportPolicy::fromGateLocation(__DIR__);
        $classification = $policy->classification();
        $harmless = [];

        foreach ($policy->eventsInSource() as $event => $aggregateType) {
            if (\array_key_exists($aggregateType, $classification) && null === $classification[$aggregateType]) {
                $harmless[] = $event::eventName();
            }
        }

        return \array_values(\array_diff($names, $harmless));
    }

    /**
     * @return array<class-string, list<string>>
     */
    private function projectedNames(): array
    {
        $names = [];

        foreach (ApiSourceFiles::phpFiles(ApiSourceFiles::root()) as $file) {
            $class = 'Erpify\\' . \str_replace(
                '/',
                '\\',
                \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1, -4),
            );

            if (!\class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || !$reflection->implementsInterface(Projector::class)) {
                continue;
            }

            $projector = $reflection->newInstanceWithoutConstructor();
            $this->assertInstanceOf(Projector::class, $projector);
            $names[$class] = $projector->subscribedTo();
        }

        return $names;
    }
}
