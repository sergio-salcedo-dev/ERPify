<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Persistence;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineUserRepository;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Infrastructure\Persistence\Doctrine\DoctrineImageRepository;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\AsciiUpperTextFieldNormalizer;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Entity\Mother\BankMother;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * Losing the uniqueness race must not be the database's message to deliver.
 *
 * `#[UniqueEntity]` is a SELECT and the write is an INSERT; nothing makes the pair atomic, so a
 * competing request can commit the same value in between. The application's check passes, the write
 * hits the unique index, and Postgres answers — with
 * `duplicate key value violates unique constraint … DETAIL: Key (iban)=(…) already exists.`
 *
 * Unhandled, that message becomes an unhandled-exception 500 and lands verbatim in `exception_message`
 * and in the Sentry event. The value it names can be personal data: `bank_account.iban` is
 * `#[PersonalData]`, and `identity_user.email` is the address of a natural person. So the port
 * translates at the boundary, which is also where DBAL is allowed to be known, and the translation
 * carries no value.
 *
 * Every port raising {@see ConcurrentUniqueWrite} belongs here: the `resource` extension is the only
 * payload telling them apart, so a port left out of the provider can ship the wrong one — or start
 * carrying the driver exception as `previous` — with nothing red.
 *
 * The coupling is the four ports under test plus the collaborators their constructors demand; driving
 * a persistence boundary end to end is what it costs.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DoctrineBankAccountRepository::class)]
#[CoversClass(DoctrineBankRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineImageRepository::class)]
#[CoversClass(ConcurrentUniqueWrite::class)]
final class RepositoryUniqueViolationTest extends TestCase
{
    private const string IBAN = 'DE89370400440532013000';

    private const string IMAGE_ID = '0190f200-0000-7000-8000-0000000001a9';

    /**
     * Postgres' 23505 as DBAL hands it over; the placeholders are the constraint, and the column and the value it
     * names — the pair the application must never adopt.
     */
    private const string DRIVER_MESSAGE = 'An exception occurred while executing a query: SQLSTATE[23505]: '
        . 'Unique violation: 7 ERROR:  duplicate key value violates unique constraint "%s" '
        . 'DETAIL:  Key (%s)=(%s) already exists.';

    #[Test]
    #[DataProvider('provideARefusedWriteBecomesAConflictThatNamesNoValueCases')]
    public function aRefusedWriteBecomesAConflictThatNamesNoValue(
        string $resource,
        string $column,
        string $offendingValue,
        string $constraint = 'uniq_a_name_the_caller_does_not_ask_for',
    ): void {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException($this->driverViolation(
            $constraint,
            $column,
            $offendingValue,
        ));

        try {
            $this->save($resource, $entityManager);

            $this->fail('The repository swallowed a write the database refused.');
        } catch (ConcurrentUniqueWrite $concurrentUniqueWrite) {
            $this->assertSame('concurrent-unique-write', $concurrentUniqueWrite->type());
            $this->assertSame($resource, $concurrentUniqueWrite->context()['resource'] ?? null);
            // The message is a literal on the class, so asserting the value is absent from it proves
            // nothing on its own. `previous` is the reachable vector: both siblings in this namespace
            // keep the driver exception there on purpose, so harmonising the three would carry the
            // value into the dev/test debug chain — and only this assertion would notice.
            $this->assertNotInstanceOf(
                Throwable::class,
                $concurrentUniqueWrite->getPrevious(),
                'The driver exception was kept as `previous`, so its message — which names the '
                . "offending value, and both `bank_account.iban` and a person's email address are "
                . 'personal data — reaches the dev/test `debug.previous_chain`.',
            );
            $this->assertStringNotContainsString($offendingValue, $concurrentUniqueWrite->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    public static function provideARefusedWriteBecomesAConflictThatNamesNoValueCases(): iterable
    {
        yield 'bank account' => ['bank-account', 'iban', self::IBAN, BankAccount::IBAN_CONSTRAINT];
        yield 'bank name' => ['bank', 'name_normalized', 'bnk', Bank::NAME_CONSTRAINT];
        yield 'bank short name' => ['bank', 'short_name', 'BNK', Bank::SHORT_NAME_CONSTRAINT];
        yield 'identity user' => ['identity-user', 'email', UserMother::DEFAULT_EMAIL];
        yield 'image' => ['image', 'id', self::IMAGE_ID];
    }

    /** A bank breaks one of the two rules it states, or the refusal is a defect nobody should report as a conflict. */
    #[Test]
    public function aUniqueTheBankDoesNotStateIsNotAConflict(): void
    {
        $violation = $this->driverViolation('bank_pkey', 'id', self::IMAGE_ID);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException($violation);

        $this->expectExceptionObject($violation);

        $this->save('bank', $entityManager);
    }

    #[Test]
    public function aUniqueTheAccountDoesNotStateIsNotAConflict(): void
    {
        $violation = $this->driverViolation('bank_account_pkey', 'id', self::IMAGE_ID);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException($violation);

        $this->expectExceptionObject($violation);

        $this->save('bank-account', $entityManager);
    }

    private function save(string $resource, EntityManagerInterface $entityManager): void
    {
        if ('bank-account' === $resource) {
            (new DoctrineBankAccountRepository($entityManager))->save($this->account());

            return;
        }

        if ('identity-user' === $resource) {
            (new DoctrineUserRepository($entityManager))->save(UserMother::create());

            return;
        }

        if ('image' === $resource) {
            (new DoctrineImageRepository($entityManager, new RowSecurityOrganization(new ScopedTenantContext())))->save(
                $this->image(),
            );

            return;
        }

        (new DoctrineBankRepository(
            $entityManager,
            $this->unconstructed(DoctrineSearchEngine::class),
            $this->unconstructed(NormalizedTextFieldNormalizer::class),
            $this->unconstructed(AsciiUpperTextFieldNormalizer::class),
        ))->save(BankMother::create());
    }

    private function account(): BankAccount
    {
        return BankAccountMother::create();
    }

    private function image(): Image
    {
        return new Image(
            ImageId::fromString(self::IMAGE_ID),
            FixedTenantContext::ORGANIZATION_ID,
            \hash('sha256', 'image'),
            'image/png',
            1,
            1,
            1,
        );
    }

    /**
     * The bank port's search collaborators are `final`, so they cannot be doubled — and `save()` never
     * reaches them, so an unconstructed instance says exactly as much as a double would.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function unconstructed(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    /**
     * DBAL's exception as it reaches the port. Built without its constructor because the driver-level
     * chain it wants says nothing about the behaviour under test — only the message the application
     * must not adopt.
     */
    private function driverViolation(
        string $constraint,
        string $column,
        string $offendingValue,
    ): UniqueConstraintViolationException {
        $violation = (new ReflectionClass(UniqueConstraintViolationException::class))
            ->newInstanceWithoutConstructor()
        ;
        $message = \sprintf(self::DRIVER_MESSAGE, $constraint, $column, $offendingValue);

        (new ReflectionProperty(Exception::class, 'message'))->setValue($violation, $message);
        (new ReflectionProperty(Exception::class, 'previous'))->setValue($violation, new RuntimeException($message));

        return $violation;
    }
}
