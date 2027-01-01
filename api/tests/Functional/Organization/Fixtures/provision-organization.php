<?php

declare(strict_types=1);

/*
 * The other side of a race between two provisions: runs the real use case from a SEPARATE PROCESS on its
 * own connection, and prints how it ended.
 *
 * Usage: php provision-organization.php, with {"name": <name>, "address": <email or null>} on stdin. The PHPUnit
 * bootstrap supplies the environment and refuses to go on unless it names a test database.
 *
 * Prints "done", or the problem type the use case refused with.
 */

use Erpify\Kernel;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Psr\Container\ContainerInterface;

require dirname(__DIR__, 4) . '/tools/phpunit/bootstrap.php';

$told = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$name = is_array($told) ? ($told['name'] ?? null) : null;
$address = is_array($told) ? ($told['address'] ?? null) : null;

if (!is_string($name) || null !== $address && !is_string($address)) {
    fwrite(STDERR, "usage: provision-organization.php, name and address on stdin\n");

    exit(2);
}

$kernel = new Kernel('test', filter_var($_SERVER['APP_DEBUG'] ?? true, FILTER_VALIDATE_BOOLEAN));
$kernel->boot();

$services = $kernel->getContainer()->get('test.service_container');
assert($services instanceof ContainerInterface);
$provisioning = $services->get(ProvisionOrganization::class);
assert($provisioning instanceof ProvisionOrganization);

try {
    $provisioning->provision($name, $address);

    fwrite(STDOUT, "done\n");
} catch (DomainException $refusal) {
    fwrite(STDOUT, $refusal->type() . "\n");
}
