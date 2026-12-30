<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Override;

/**
 * {@see OwedAdministratorAlertRepository} in memory, with the witnesses the tests read: which rows were written inside
 * the caller's unit of work, and which were discharged.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") the port's and the two a test reads the rows with
 */
final class InMemoryOwedAdministratorAlertRepository implements OwedAdministratorAlertRepository
{
    /** Set when a test is asserting that an obligation is written inside the unit of work. */
    public ?InlineTransactionManager $transactionWitness = null;

    /** @var list<bool> one entry per obligation written while a witness is set: whether it was inside the unit */
    public array $owedInside = [];

    /** Runs before each save, so a test can make the write fail as a flush on a closed unit of work does. */
    public ?Closure $onSave = null;

    /** @var list<OwedAdministratorAlert> the alerts discharged, in order */
    public array $removed = [];

    /** @var array<string, OwedAdministratorAlert> keyed by id */
    private array $rows = [];

    public function __construct(OwedAdministratorAlert ...$preset)
    {
        foreach ($preset as $alert) {
            $this->rows[(string) $alert->getId()] = $alert;
        }
    }

    #[Override]
    public function owe(OwedAdministratorAlert $alert): void
    {
        if ($this->transactionWitness instanceof InlineTransactionManager) {
            $this->owedInside[] = $this->transactionWitness->inside;
        }

        $this->rows[(string) $alert->getId()] = $alert;
    }

    #[Override]
    public function save(OwedAdministratorAlert $alert): void
    {
        if ($this->onSave instanceof Closure) {
            ($this->onSave)($alert);
        }

        $this->rows[(string) $alert->getId()] = $alert;
    }

    #[Override]
    public function remove(OwedAdministratorAlert $alert): void
    {
        $this->removed[] = $alert;
        unset($this->rows[(string) $alert->getId()]);
    }

    #[Override]
    public function due(DateTimeImmutable $now, int $limit): array
    {
        $turns = [];

        foreach ($this->dueRows($now) as $alert) {
            $organizationId = $alert->organizationId();

            if (null !== $organizationId) {
                $turns[$organizationId][] = $alert;
            }
        }

        $due = [];

        for ($turn = 0; [] !== \array_filter($turns, static fn (array $rows): bool => isset($rows[$turn])); ++$turn) {
            $due = [...$due, ...\array_column($turns, $turn)];
        }

        return \array_slice($due, 0, $limit);
    }

    #[Override]
    public function dueOfNoOrganization(DateTimeImmutable $now, int $limit): array
    {
        return \array_slice(\array_values(\array_filter(
            $this->dueRows($now),
            static fn (OwedAdministratorAlert $alert): bool => null === $alert->organizationId(),
        )), 0, $limit);
    }

    #[Override]
    public function refreshForUpdate(OwedAdministratorAlert $alert): ?OwedAdministratorAlert
    {
        return $this->rows[(string) $alert->getId()] ?? null;
    }

    #[Override]
    public function ofLockoutsForUpdate(string $userId, string $organizationId): ?OwedAdministratorAlert
    {
        return \array_find(
            $this->rows,
            static fn (OwedAdministratorAlert $alert): bool => $alert->userId() === \strtolower($userId)
                && $alert->organizationId() === \strtolower($organizationId)
                && AdministratorAlertKind::SignInLock === $alert->kind(),
        );
    }

    #[Override]
    public function deleteAllForUser(string $userId, ?string $organizationId = null): int
    {
        $deleted = 0;

        foreach ($this->rows as $id => $alert) {
            if (
                $alert->userId() === \strtolower($userId)
                && (null === $organizationId || $alert->organizationId() === $organizationId)
            ) {
                unset($this->rows[$id]);
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * @return list<AdministratorAlertKind> the kinds still owed about `$userId`, in the order they were written
     */
    public function kindsOwedAbout(string $userId): array
    {
        $kinds = [];

        foreach ($this->rows as $alert) {
            if ($alert->userId() === \strtolower($userId)) {
                $kinds[] = $alert->kind();
            }
        }

        return $kinds;
    }

    /** @return list<OwedAdministratorAlert> earliest due first */
    private function dueRows(DateTimeImmutable $now): array
    {
        $due = \array_values(\array_filter(
            $this->rows,
            static fn (OwedAdministratorAlert $alert): bool => $alert->nextAttemptAt() <= $now,
        ));

        \usort(
            $due,
            static fn (OwedAdministratorAlert $left, OwedAdministratorAlert $right): int => [
                $left->nextAttemptAt(),
                $left->getId(),
            ] <=> [$right->nextAttemptAt(), $right->getId()],
        );

        return $due;
    }

    /** @return list<OwedAdministratorAlert> */
    public function all(): array
    {
        return \array_values($this->rows);
    }
}
