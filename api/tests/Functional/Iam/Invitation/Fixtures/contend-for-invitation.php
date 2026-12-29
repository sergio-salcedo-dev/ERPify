<?php

declare(strict_types=1);

/*
 * The other side of the accept/revoke race: runs ONE of the two real use cases from a SEPARATE PROCESS, on its own
 * connection, and prints how it ended. The test's process cannot play both parts — it is the one holding the
 * invitation row while this one waits for it.
 *
 * Usage: php contend-for-invitation.php <accept|revoke|revoke-by-id>, with the accept token (accept), the invited
 * user's id (revoke) or the invitation's (revoke-by-id) on stdin, so a token never appears in the process list. The
 * PHPUnit bootstrap supplies the environment and refuses to go on unless it names a test database.
 *
 * Prints "done", or the problem type the use case refused with.
 */

use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Domain\Exception\InvalidToken;
use Erpify\Iam\Invitation\Domain\Exception\RevocableInvitationNotFound;
use Erpify\Kernel;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Symfony\Component\DependencyInjection\ContainerInterface;

require dirname(__DIR__, 5) . '/tools/phpunit/bootstrap.php';

$arguments = $_SERVER['argv'] ?? [];
$side = is_array($arguments) ? ($arguments[1] ?? null) : null;
$subject = trim((string) stream_get_contents(STDIN));

if (!in_array($side, ['accept', 'revoke', 'revoke-by-id'], true) || '' === $subject) {
    fwrite(STDERR, "usage: contend-for-invitation.php <accept|revoke|revoke-by-id>, the subject on stdin\n");

    exit(2);
}

$kernel = new Kernel('test', filter_var($_SERVER['APP_DEBUG'] ?? true, FILTER_VALIDATE_BOOLEAN));
$kernel->boot();

$services = $kernel->getContainer()->get('test.service_container');
assert($services instanceof ContainerInterface);

try {
    if ('accept' === $side) {
        $accept = $services->get(AcceptInvitation::class);
        assert($accept instanceof AcceptInvitation);
        $accept->accept($subject, static fn (): HashedPassword => HashedPassword::fromHash('contender-hash'));
    } else {
        $revoke = $services->get(RevokeInvitation::class);
        assert($revoke instanceof RevokeInvitation);
        $tenant = $services->get(ScopedTenantContext::class);
        assert($tenant instanceof ScopedTenantContext);
        $tenant->enter(FixedTenantContext::ORGANIZATION_ID);

        if ('revoke' === $side) {
            $revoke->revokeForInvitedUser($subject);
        } else {
            $revoke->revoke($subject);
        }
    }

    fwrite(STDOUT, "done\n");
} catch (InvalidToken|RevocableInvitationNotFound $refusal) {
    fwrite(STDOUT, $refusal->type() . "\n");
}
