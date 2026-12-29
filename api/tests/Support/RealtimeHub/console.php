<?php

declare(strict_types=1);

use Erpify\Tests\Support\RealtimeHub\HubKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

// HubServer gives the whole environment, so no `.env.local` of the checkout adds to it.
$_SERVER['APP_RUNTIME_OPTIONS'] = ['disable_dotenv' => true];

require_once __DIR__ . '/../../../vendor/autoload_runtime.php';

return static fn (): Application => new Application(new HubKernel('prod', false));
