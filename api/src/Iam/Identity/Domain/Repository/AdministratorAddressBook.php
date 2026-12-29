<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

use Erpify\Iam\Identity\Domain\MailRecipient;

/**
 * Where the other administrators of an organization are told about a privileged account's security event: the
 * addresses of every `ACTIVE` member holding `ADMIN` but the one the event concerns. The organization is the one in
 * context, so whoever sweeps for several puts each in context in turn.
 *
 * A read without a lock, because a notice decides nothing. It does not look at `locked_until` at all: an
 * administrator whose password sign-in is locked still holds a mailbox and still needs the alert, and filtering on
 * it would let whoever locks the others out choose who hears about it.
 */
interface AdministratorAddressBook
{
    /**
     * @return list<MailRecipient> in identity id order
     */
    public function activeAdministratorsOtherThan(string $userId): array;
}
