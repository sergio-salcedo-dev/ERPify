<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Override;
use SensitiveParameter;

final class RowSecurityDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly RowSecurityOrganization $organization)
    {
        parent::__construct($driver);
    }

    #[Override]
    public function connect(#[SensitiveParameter] array $params): Connection
    {
        $connection = parent::connect($params);

        return new RowSecurityConnection($connection, new RowSecuritySetting($connection, $this->organization));
    }
}
