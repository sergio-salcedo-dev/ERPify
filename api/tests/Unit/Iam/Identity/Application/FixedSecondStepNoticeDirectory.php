<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\SecondStepNoticeDirectory;
use Override;

/**
 * The two read models the second-step notice sweep consults, answering what a test staged: the candidates in the
 * order given, and the administrators' addresses with the subject left out.
 *
 * @internal
 */
final readonly class FixedSecondStepNoticeDirectory implements SecondStepNoticeDirectory, AdministratorAddressBook
{
    /**
     * @param list<string>          $candidates
     * @param array<string, string> $administrators id => address
     */
    public function __construct(
        private array $candidates = [],
        private array $administrators = [],
    ) {
    }

    #[Override]
    public function owedNotices(): array
    {
        return $this->candidates;
    }

    #[Override]
    public function activeAdministratorsOtherThan(string $userId): array
    {
        $others = \array_diff_key($this->administrators, [$userId => true]);

        return \array_map(
            static fn (string $id, string $email): MailRecipient => new MailRecipient($id, $email),
            \array_keys($others),
            \array_values($others),
        );
    }
}
