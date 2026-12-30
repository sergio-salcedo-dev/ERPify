<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Application;

use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\FirstAdministratorInvitation;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Shared\Persistence\Double\ImmediateTransactionManager;
use Override;

/**
 * Keeps whom it invited and mailed, for which organization, and whether the unit of work was open.
 *
 * @internal
 */
final class RecordingFirstAdministrator implements FirstAdministrator
{
    public const string INVITATION_ID = '01920000-0000-7000-8000-0000000000aa';

    /** @var list<array{string, ?string, bool}> */
    public array $invited = [];

    /** @var list<array{?string, bool}> */
    public array $mailed = [];

    /** @SuppressWarnings("PHPMD.BooleanArgumentFlag") what the mailer answers */
    public function __construct(
        private readonly RecordingOrganizationScope $scope,
        private readonly ImmediateTransactionManager $transactions,
        private readonly bool $mailerAccepts = true,
    ) {
    }

    #[Override]
    public function invite(string $address): FirstAdministratorInvitation
    {
        $this->invited[] = [$address, $this->scope->current, $this->transactions->isInUnitOfWork()];

        return new FirstAdministratorInvitation(self::INVITATION_ID, function (): bool {
            $this->mailed[] = [$this->scope->current, $this->transactions->isInUnitOfWork()];

            return $this->mailerAccepts;
        });
    }
}
