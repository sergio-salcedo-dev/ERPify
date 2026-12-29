<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Closure;
use Doctrine\DBAL\Connection;
use Erpify\Shared\Event\Application\SubjectPseudonym;
use Erpify\Shared\Event\Application\SubjectPseudonymisation;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStoreSubjectAnonymiser;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the business-log erasure against REAL Postgres. Everything load-bearing about this statement lives
 * in the database and not in PHP — the `jsonb → text → jsonb` round trip, the case folding a `uuid` column
 * does and a jsonb one does not, the `CAST(… AS UUID)`, the affected-row count — so a double can model none
 * of it, and the acceptance scenario that exercises it end to end is one line away from being deleted.
 *
 * Three claims the scenario cannot make are made here. That the erasure is bounded to the identifier it was
 * given: rows belonging to somebody else come out byte-identical, which is what stops one subject's erasure
 * from being another's. That it is idempotent for the reason claimed rather than by luck — a second pass is
 * run, not reasoned about. And that the adapter's own `Uuid::ensure()` guards fire before the driver sees
 * anything, even for a pair built around its factory: they are the safety argument for interpolating either
 * value into a regular expression at the boundary where it becomes syntax. The value object's guards are
 * proven in `SubjectPseudonymisationTest`; the adapter's boundary guards are proven here.
 *
 * The counterpart claim is here too, deliberately: handed an identifier that denotes no person, the statement
 * rewrites that aggregate's stream just as willingly. That is not a defect of the adapter — matching by value
 * is what lets it reach an event under a key nobody enumerated — it is why the bound belongs to the caller,
 * and asserting it here is what keeps the caller's guard from looking redundant.
 *
 * The rows are planted and read as the owner, whom no policy hides one from; the statement runs as the application
 * does, with an organization in context that is not theirs.
 *
 * @internal
 */
#[CoversClass(DbalEventStoreSubjectAnonymiser::class)]
final class EventStoreSubjectAnonymiserFunctionalTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private const string SUBJECT_ID = '0190f400-0000-7000-8000-0000000000c1';

    private const string OTHER_SUBJECT_ID = '0190f400-0000-7000-8000-0000000000c2';

    private const string INVITATION_ID = '0190f400-0000-7000-8000-0000000000c3';

    private const string ORGANIZATION_IN_CONTEXT = '0190f400-0000-7000-8000-0000000000c5';

    private const string BANK_ID = '0190f400-0000-7000-8000-0000000000c4';

    #[Test]
    public function itRewritesEveryAxisAndLeavesAnotherSubjectsRowsByteIdentical(): void
    {
        $this->withAnEmptyLog(function (Connection $connection): void {
            $anonymiser = $this->anonymiser();
            $pseudonym = Uuid::generate();

            // The column axis: an identity event whose aggregate IS the person.
            $identityEvent = $this->seed($connection, self::SUBJECT_ID, 'Iam.Identity', 'identity.suspended', '{}');
            // The payload axis, and the case trap with it: the person's id sits inside the JSON, UPPERCASED and
            // under a key no registry enumerates. `payload` is jsonb TEXT, the one place Postgres does not fold
            // case for us. This is the v1 invitation envelope — keyed by the invitation, the person in the
            // payload. The application no longer writes that shape and those rows were never migrated, which is
            // exactly why the erasure matches by value instead of by a list of columns anyone maintains.
            $invitationEvent = $this->seed(
                $connection,
                self::INVITATION_ID,
                'Iam.Invitation',
                'invitation.created',
                \sprintf('{"invitedUserId": "%s"}', \strtoupper(self::SUBJECT_ID)),
            );
            // The v2 invitation envelope, which is what the application writes now: the person IS the aggregate
            // id and the payload is empty. Without this row the suite would assert the erasure over the shape
            // the code stopped producing and over none of the shape it produces.
            $currentInvitationEvent = $this->seed(
                $connection,
                self::SUBJECT_ID,
                'Iam.Invitation',
                'invitation.sent',
                '[]',
            );
            // A second person, untouched by this erasure — one subject's erasure is not another's.
            $otherEvent = $this->seed(
                $connection,
                self::OTHER_SUBJECT_ID,
                'Iam.Identity',
                'identity.suspended',
                \sprintf('{"invitedUserId": "%s"}', self::OTHER_SUBJECT_ID),
            );

            $affected = $anonymiser->anonymise($this->pair(self::SUBJECT_ID, $pseudonym));
            $this->assertSame(3, $affected, 'both axes, both shapes');

            $this->assertSame($pseudonym, $this->columnOf($connection, $identityEvent, 'aggregate_id'));
            // The guarantee is not bought by deleting history: the row survives with its stream position.
            $this->assertSame('1', $this->columnOf($connection, $identityEvent, 'aggregate_version'));

            $invitationAggregate = $this->columnOf($connection, $invitationEvent, 'aggregate_id');
            $this->assertSame(self::INVITATION_ID, $invitationAggregate, 'the column is not its axis');
            $invitationPayload = $this->columnOf($connection, $invitationEvent, 'payload');
            $this->assertStringContainsStringIgnoringCase($pseudonym, $invitationPayload);
            $this->assertStringNotContainsStringIgnoringCase(self::SUBJECT_ID, $invitationPayload);
            // Rewritten, not emptied — the key and the shape a deserializer depends on are still there.
            $this->assertStringContainsString('invitedUserId', $invitationPayload);

            // The current envelope is reached by the column axis, like any event whose aggregate is a person.
            $this->assertSame($pseudonym, $this->columnOf($connection, $currentInvitationEvent, 'aggregate_id'));

            $this->assertSame(self::OTHER_SUBJECT_ID, $this->columnOf($connection, $otherEvent, 'aggregate_id'));
            $this->assertStringContainsStringIgnoringCase(
                self::OTHER_SUBJECT_ID,
                $this->columnOf($connection, $otherEvent, 'payload'),
            );
        });
    }

    #[Test]
    public function itDropsTheCorrelationIdOfEveryRowItRewritesAndOfNoOther(): void
    {
        $this->withAnEmptyLog(function (Connection $connection): void {
            $pseudonym = Uuid::generate();
            $correlationId = Uuid::generate();
            $metadata = \sprintf('{"correlation_id": "%s", "kept": "value"}', $correlationId);

            $subjectEvent = $this->seed(
                $connection,
                self::SUBJECT_ID,
                'Iam.Identity',
                'identity.suspended',
                '{}',
                $metadata,
            );
            $otherEvent = $this->seed(
                $connection,
                self::OTHER_SUBJECT_ID,
                'Iam.Identity',
                'identity.suspended',
                '{}',
                $metadata,
            );

            $this->anonymiser()
                ->anonymise($this->pair(self::SUBJECT_ID, $pseudonym))
            ;

            // A pseudonymised event beside the id of the request that published it is a crosswalk: the logs
            // of that request are not erased and may name the person.
            $this->assertSame('{"kept": "value"}', $this->columnOf($connection, $subjectEvent, 'metadata'));
            $this->assertStringContainsString(
                $correlationId,
                $this->columnOf($connection, $otherEvent, 'metadata'),
                "another subject's event keeps its pivot",
            );
        });
    }

    /**
     * The server mints that id, so such a row is one imported or written by hand. Without the key it would name nobody,
     * and the policy takes only one that names somebody of the erasure.
     */
    #[Test]
    public function aCorrelationIdThatIsThePersonsBecomesThePseudonymInARowOfAnybody(): void
    {
        $this->withAnEmptyLog(function (Connection $connection): void {
            $pseudonym = Uuid::generate();
            $metadata = \sprintf('{"kept": "value", "correlation_id": "%s"}', \strtoupper(self::SUBJECT_ID));
            $events = [];

            foreach (['Iam.Session', 'Backoffice.Bank'] as $type) {
                $events[] = $this->seed($connection, Uuid::generate(), $type, 'probe', '{}', $metadata);
            }

            $this->assertSame(2, $this->anonymiser()->anonymise($this->pair(self::SUBJECT_ID, $pseudonym)));

            foreach ($events as $event) {
                $this->assertJsonStringEqualsJsonString(
                    \sprintf('{"kept": "value", "correlation_id": "%s"}', $pseudonym),
                    $this->columnOf($connection, $event, 'metadata'),
                );
            }
        });
    }

    #[Test]
    public function itReachesAnAggregateThatIsNotAPersonBecauseTheBoundBelongsToTheCaller(): void
    {
        $this->withAnEmptyLog(function (Connection $connection): void {
            $bankEvent = $this->seed($connection, self::BANK_ID, 'Backoffice.Bank', 'bank.updated', '{}');
            $accountEvent = $this->seed(
                $connection,
                Uuid::generate(),
                'Backoffice.BankAccount',
                'bank_account.created',
                \sprintf('{"bankId": "%s"}', self::BANK_ID),
            );

            $affected = $this->anonymiser()
                ->anonymise($this->pair(self::BANK_ID, Uuid::generate()))
            ;

            // Two rows an erasure had no business touching. Nothing in this adapter could have told, which is
            // the reason `FulfilIdentityErasure` runs it only for a subject whose identity was live.
            $this->assertSame(2, $affected);
            $this->assertNotSame(self::BANK_ID, $this->columnOf($connection, $bankEvent, 'aggregate_id'));
            $this->assertStringNotContainsStringIgnoringCase(
                self::BANK_ID,
                $this->columnOf($connection, $accountEvent, 'payload'),
            );
        });
    }

    #[Test]
    public function itIsIdempotentBecauseTheValueItSearchedForIsGone(): void
    {
        $this->withAnEmptyLog(function (Connection $connection): void {
            $this->seed($connection, self::SUBJECT_ID, 'Iam.Identity', 'identity.suspended', '{}');

            $anonymiser = $this->anonymiser();

            $this->assertSame(1, $anonymiser->anonymise($this->pair(self::SUBJECT_ID, Uuid::generate())));
            $this->assertSame(
                0,
                $anonymiser->anonymise($this->pair(self::SUBJECT_ID, Uuid::generate())),
                'a re-run finds none',
            );
        });
    }

    #[Test]
    public function itRefusesAMalformedSubjectBeforeReachingTheDriver(): void
    {
        $this->withAnEmptyLog(function (): void {
            $this->expectException(InvalidUuidException::class);

            // Interpolated into a regular expression and into a `LIKE` pattern: `%` and `.` would both be read
            // as syntax. The guard is what makes that interpolation safe, so it has to be the thing that fires.
            $this->anonymiser()
                ->anonymise($this->unvalidatedPair('%.*%', Uuid::generate()))
            ;
        });
    }

    #[Test]
    public function itRefusesAMalformedPseudonymBeforeReachingTheDriver(): void
    {
        $this->withAnEmptyLog(function (): void {
            $this->expectException(InvalidUuidException::class);

            // The replacement string has its own syntax in Postgres — `\1`…`\9` and `\&` — so it needs the
            // same guard as the pattern, and for a different reason.
            $this->anonymiser()
                ->anonymise($this->unvalidatedPair(self::SUBJECT_ID, '\1'))
            ;
        });
    }

    #[Test]
    public function itRefusesAPairWhoseSubjectIsItsOwnPseudonymRatherThanReportItAnonymised(): void
    {
        $this->withAnEmptyLog(function (): void {
            $this->expectException(InvalidArgumentException::class);

            // Case-insensitive, as the rewrite itself is: an upper-cased copy is still the same identifier.
            $this->anonymiser()
                ->anonymise($this->unvalidatedPair(self::SUBJECT_ID, \strtoupper(self::SUBJECT_ID)))
            ;
        });
    }

    /**
     * A pair built through the private constructor, bypassing `of()` — the shape reflection or
     * `unserialize()` can produce, and the one the adapter's own guards exist for.
     */
    private function unvalidatedPair(string $subjectId, string $pseudonym): SubjectPseudonymisation
    {
        return Closure::bind(
            static fn (): SubjectPseudonymisation => new SubjectPseudonymisation($subjectId, $pseudonym),
            null,
            SubjectPseudonymisation::class,
        )();
    }

    private function pair(string $subjectId, string $pseudonym): SubjectPseudonymisation
    {
        return SubjectPseudonymisation::of(
            subjectId: $subjectId,
            pseudonym: SubjectPseudonym::fromString($pseudonym),
        );
    }

    private function seed(
        Connection $connection,
        string $aggregateId,
        string $aggregateType,
        string $eventName,
        string $payload,
        string $metadata = '[]',
    ): string {
        $eventId = Uuid::generate();

        $connection->executeStatement(
            'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
            . 'event_version, payload, metadata, tenant_id, occurred_on, recorded_on) '
            . 'VALUES (CAST(:event_id AS UUID), CAST(:aggregate_id AS UUID), :aggregate_type, 1, :event_name, '
            . '1, CAST(:payload AS JSONB), CAST(:metadata AS JSONB), '
            . "CASE WHEN :aggregate_type LIKE 'Backoffice.%' OR :aggregate_type = 'Iam.Invitation' "
            . 'THEN CAST(:organization AS UUID) END, :occurred_on, :occurred_on)',
            [
                'event_id' => $eventId,
                'aggregate_id' => $aggregateId,
                'aggregate_type' => $aggregateType,
                'event_name' => \sprintf('erpify.%s', $eventName),
                'payload' => $payload,
                'metadata' => $metadata,
                'organization' => FixedTenantContext::ORGANIZATION_ID,
                'occurred_on' => '2026-03-01 12:00:00+00',
            ],
        );

        return $eventId;
    }

    /**
     * One column of one row, rendered by Postgres rather than by the driver: `::text` is the canonical
     * serialisation of every type read here, so the assertions compare what is stored instead of whatever
     * shape the driver chose to hand back for it.
     */
    private function columnOf(Connection $connection, string $eventId, string $column): string
    {
        $value = $connection->fetchOne(
            \sprintf('SELECT %s::text FROM event_store WHERE event_id = CAST(:id AS UUID)', $column),
            ['id' => $eventId],
        );
        $this->assertIsString($value);

        return $value;
    }

    private function anonymiser(): DbalEventStoreSubjectAnonymiser
    {
        $anonymiser = self::getContainer()->get(DbalEventStoreSubjectAnonymiser::class);
        $this->assertInstanceOf(DbalEventStoreSubjectAnonymiser::class, $anonymiser);

        return $anonymiser;
    }

    private function withAnEmptyLog(callable $body): void
    {
        self::bootKernel();
        $this->seatOrganization();
        $this->enterOrganization(self::ORGANIZATION_IN_CONTEXT);

        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);
        $owner = OwnerConnection::beside($application);
        $owner->executeStatement('TRUNCATE event_store');

        try {
            $body($owner);
        } finally {
            $owner->executeStatement('TRUNCATE event_store');
        }
    }
}
