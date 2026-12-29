<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Domain;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;

/**
 * The realtime topics of the bank accounts of an organization: every account, for the accounts page; those of one
 * bank, for its nested list; and one account.
 */
final class MercureBankAccountTopic
{
    /** List-level changes over every bank: created, updated, deleted. */
    public static function collection(): RealtimeTopic
    {
        return RealtimeTopic::named('backoffice:bankaccounts');
    }

    /** The accounts of any one bank. */
    public static function bankCollection(): RealtimeTopic
    {
        return RealtimeTopic::named('backoffice:bank:{bankId}:accounts');
    }

    /** Any one account. */
    public static function detail(): RealtimeTopic
    {
        return RealtimeTopic::named('backoffice:bankaccount:{id}');
    }

    public static function forBank(string $bankId): RealtimeTopic
    {
        return self::bankCollection()->of($bankId);
    }

    public static function forAccount(string $accountId): RealtimeTopic
    {
        return self::detail()->of($accountId);
    }
}
