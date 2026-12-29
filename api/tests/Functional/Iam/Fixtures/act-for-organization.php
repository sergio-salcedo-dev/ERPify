<?php

declare(strict_types=1);

/*
 * The other side of a race between two units of work: runs ONE real use case from a SEPARATE PROCESS, for the
 * organization it is told, on its own connection, and prints how it ended.
 *
 * Usage: php act-for-organization.php <invite|suspend|erase>, with {"organization": <id>, "subject": <email or id>}
 * on stdin. The PHPUnit bootstrap supplies the environment and refuses to go on unless it names a test database.
 *
 * Prints "done", or the problem type the use case refused with.
 */

use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Kernel;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Symfony\Component\DependencyInjection\ContainerInterface;

require dirname(__DIR__, 4) . '/tools/phpunit/bootstrap.php';

$arguments = $_SERVER['argv'] ?? [];
$act = is_array($arguments) ? ($arguments[1] ?? null) : null;
$told = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$organizationId = is_array($told) ? ($told['organization'] ?? null) : null;
$subject = is_array($told) ? ($told['subject'] ?? null) : null;

if (!in_array($act, ['invite', 'suspend', 'erase'], true) || !is_string($organizationId) || !is_string($subject)) {
    fwrite(STDERR, "usage: act-for-organization.php <invite|suspend|erase>, organization and subject on stdin\n");

    exit(2);
}

$kernel = new Kernel('test', filter_var($_SERVER['APP_DEBUG'] ?? true, FILTER_VALIDATE_BOOLEAN));
$kernel->boot();

$services = $kernel->getContainer()->get('test.service_container');
assert($services instanceof ContainerInterface);
$tenant = $services->get(ScopedTenantContext::class);
assert($tenant instanceof ScopedTenantContext);
$tenant->enter($organizationId);

try {
    if ('invite' === $act) {
        $invitations = $services->get(SendInvitation::class);
        assert($invitations instanceof SendInvitation);
        $invitations->invite($subject, Role::EDITOR);
    } elseif ('erase' === $act) {
        $erasure = $services->get(FulfilIdentityErasure::class);
        assert($erasure instanceof FulfilIdentityErasure);
        $erasure->execute($subject);
    } else {
        $statuses = $services->get(ChangeUserStatus::class);
        assert($statuses instanceof ChangeUserStatus);
        $statuses->suspend($subject);
    }

    fwrite(STDOUT, "done\n");
} catch (DomainException $refusal) {
    fwrite(STDOUT, $refusal->type() . "\n");
}
