<?php

declare(strict_types=1);

use Erpify\Tests\Support\RealtimeHub\HubKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require_once __DIR__ . '/../../../vendor/autoload_runtime.php';

return static fn (): Application => new Application(new HubKernel('prod', false));
