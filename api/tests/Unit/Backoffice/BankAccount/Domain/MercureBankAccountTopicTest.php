<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Domain;

use Erpify\Backoffice\Bank\Domain\MercureBankTopic;
use Erpify\Backoffice\BankAccount\Domain\MercureBankAccountTopic;
use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The concrete topics have to fill the templates the cookie is scoped by, or the hub drops the update silently.
 *
 * @internal
 */
#[CoversClass(MercureBankAccountTopic::class)]
#[CoversClass(MercureBankTopic::class)]
final class MercureBankAccountTopicTest extends TestCase
{
    private const string ID = '11111111-1111-7000-8000-000000000001';

    private const string PREFIX = 'urn:erpify:org:' . FixedTenantContext::ORGANIZATION_ID . ':backoffice:';

    public function testEachTopicIsWhereItsTemplateSays(): void
    {
        $this->assertSame([
            'bank:{bankId}:accounts',
            'bank:' . self::ID . ':accounts',
            'bankaccount:{id}',
            'bankaccount:' . self::ID,
            'bankaccounts',
            'bank:{id}',
            'bank:' . self::ID,
            'banks',
        ], \array_map(
            static fn (RealtimeTopic $topic): string => \str_replace(
                self::PREFIX,
                '',
                $topic->inOrganization(FixedTenantContext::ORGANIZATION_ID),
            ),
            [
                MercureBankAccountTopic::bankCollection(),
                MercureBankAccountTopic::forBank(self::ID),
                MercureBankAccountTopic::detail(),
                MercureBankAccountTopic::forAccount(self::ID),
                MercureBankAccountTopic::collection(),
                MercureBankTopic::detail(),
                MercureBankTopic::forBank(self::ID),
                MercureBankTopic::collection(),
            ],
        ));
    }
}
