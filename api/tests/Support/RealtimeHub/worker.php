<?php

declare(strict_types=1);

use Erpify\Tests\Support\RealtimeHub\HubKernel;

require_once __DIR__ . '/../../../vendor/autoload_runtime.php';

return static fn (): HubKernel => new HubKernel('prod', false);
