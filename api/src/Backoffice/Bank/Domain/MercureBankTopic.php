<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Domain;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;

/** The realtime topics of the banks of an organization. */
final class MercureBankTopic
{
    /** List-level changes: created, updated, deleted. */
    public static function collection(): RealtimeTopic
    {
        return RealtimeTopic::named('backoffice:banks');
    }

    /** Any one bank. */
    public static function detail(): RealtimeTopic
    {
        return RealtimeTopic::named('backoffice:bank:{id}');
    }

    public static function forBank(string $bankId): RealtimeTopic
    {
        return self::detail()->of($bankId);
    }
}
