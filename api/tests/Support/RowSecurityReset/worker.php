<?php

declare(strict_types=1);

use Erpify\Tests\Support\RowSecurityReset\ProbeKernel;

require_once __DIR__ . '/../../../vendor/autoload_runtime.php';

return static fn (): ProbeKernel => new ProbeKernel('prod', false);
