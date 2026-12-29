<?php

declare(strict_types=1);

/*
 * The other side of a race between two units of work: runs ONE real use case from a SEPARATE PROCESS, for the
 * organization it is told, on its own connection, and prints how it ended.
 *
 * Usage: php act-for-organization.php <act>, with {"organization": <id>, "subject": <email or id>, "actor": <id|null>}
 * on stdin. With an actor it acts as a request of that person, and without one as the console. The PHPUnit bootstrap
 * supplies the environment and refuses to go on unless it names a test database.
 *
 * Prints "done", or the problem type the use case refused with.
 */

use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Kernel;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

require dirname(__DIR__, 4) . '/tools/phpunit/bootstrap.php';

$arguments = $_SERVER['argv'] ?? [];
$act = is_array($arguments) ? ($arguments[1] ?? null) : null;
$told = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$organizationId = is_array($told) ? ($told['organization'] ?? null) : null;
$subject = is_array($told) ? ($told['subject'] ?? null) : null;
$actorId = is_array($told) ? ($told['actor'] ?? null) : null;

if (!is_string($act) || !is_string($organizationId) || !is_string($subject)) {
    fwrite(STDERR, "usage: act-for-organization.php <act>, organization and subject on stdin\n");

    exit(2);
}

$kernel = new Kernel('test', filter_var($_SERVER['APP_DEBUG'] ?? true, FILTER_VALIDATE_BOOLEAN));
$kernel->boot();

$services = $kernel->getContainer()->get('test.service_container');
assert($services instanceof ContainerInterface);

/**
 * @template T of object
 *
 * @param class-string<T> $class
 *
 * @return T
 */
function serviceOf(ContainerInterface $services, string $class): object
{
    $found = $services->get($class);
    assert($found instanceof $class);

    return $found;
}

serviceOf($services, ScopedTenantContext::class)->enter($organizationId);

if (is_string($actorId)) {
    $actor = serviceOf($services, UserRepository::class)->findById($actorId);
    assert($actor instanceof User);
    serviceOf($services, RequestStack::class)->push(new Request());
    serviceOf($services, TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new SecurityUser($actor), 'main'));
}

try {
    match ($act) {
        'invite' => serviceOf($services, SendInvitation::class)->invite($subject, Role::EDITOR),
        'invite-administrator' => serviceOf($services, SendInvitation::class)->invite($subject, Role::ADMIN),
        'promote' => serviceOf($services, ChangeUserRoles::class)->run($subject, Role::ADMIN),
        'demote' => serviceOf($services, ChangeUserRoles::class)->run($subject, Role::EDITOR),
        'suspend' => serviceOf($services, ChangeUserStatus::class)->suspend($subject),
        'reinstate' => serviceOf($services, ChangeUserStatus::class)->reinstate($subject),
        'deactivate' => serviceOf($services, ChangeUserStatus::class)->deactivate($subject),
        'erase' => serviceOf($services, FulfilIdentityErasure::class)->execute($subject),
        default => throw new InvalidArgumentException("There is no act \"{$act}\" here."),
    };

    fwrite(STDOUT, "done\n");
} catch (DomainException $refusal) {
    fwrite(STDOUT, $refusal->type() . "\n");
}
