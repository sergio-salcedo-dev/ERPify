<?php

declare(strict_types=1);

/*
 * The other side of a race between two units of work: runs ONE real use case from a SEPARATE PROCESS, for the
 * organization it is told, on its own connection, and prints how it ended.
 *
 * Usage: php act-for-organization.php <act>, with
 * {"organization": <id|null>, "subject": <email or id>, "actor": <id|null>} on stdin, where the subject
 * of `switch` is a session and that of `accept`, `accept-with-the-account`, `complete-reset` and `redeem` is a token.
 * With an actor it acts as a request of that person, and without one as the console. The PHPUnit bootstrap supplies the
 * environment and refuses to go on unless it names a test database.
 *
 * Prints "done", or the problem type the use case refused with.
 */

use Erpify\Iam\Identity\Application\ChangeMyPassword;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\CompletePasswordReset;
use Erpify\Iam\Identity\Application\EraseSubjectByAddress;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\MintRecoverySecret;
use Erpify\Iam\Identity\Application\RedeemRecoverySecret;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\ResweepErasedSubjects;
use Erpify\Iam\Identity\Application\RevokeRecoverySecret;
use Erpify\Iam\Identity\Application\SecureAccount;
use Erpify\Iam\Identity\Application\SwitchOrganization;
use Erpify\Iam\Identity\Application\UnlockUserAccount;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\EndExpiredInvitations;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Iam\Session\Application\SessionSubjectLock;
use Erpify\Iam\Session\Application\StartSession;
use Erpify\Iam\Session\Domain\Entity\Session as LiveSession;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Kernel;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Functional\Iam\Fixtures\TypedServices;
use Erpify\Tests\Support\AccountProof;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingCurrentSessionReference;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Validator\Exception\ValidationFailedException;

require dirname(__DIR__, 4) . '/tools/phpunit/bootstrap.php';

$arguments = $_SERVER['argv'] ?? [];
$act = is_array($arguments) ? ($arguments[1] ?? null) : null;
$told = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$organizationId = is_array($told) ? ($told['organization'] ?? null) : null;
$subject = is_array($told) ? ($told['subject'] ?? null) : null;
$actorId = is_array($told) ? ($told['actor'] ?? null) : null;

if (!is_string($act) || !is_string($subject)) {
    fwrite(STDERR, "usage: act-for-organization.php <act>, organization and subject on stdin\n");

    exit(2);
}

$kernel = new Kernel('test', filter_var($_SERVER['APP_DEBUG'] ?? true, FILTER_VALIDATE_BOOLEAN));
$kernel->boot();

$services = $kernel->getContainer()->get('test.service_container');
assert($services instanceof ContainerInterface);

$container = new TypedServices($services);

if (is_string($organizationId)) {
    $container->service(ScopedTenantContext::class)->enter($organizationId);
}

// What an act that needs one asks for, and the one that is for none never does.
$organizationId = is_string($organizationId) ? $organizationId : '';

if (is_string($actorId)) {
    $actor = $container->service(UserRepository::class)->findById($actorId);
    assert($actor instanceof User);
    $container->service(RequestStack::class)->push(new Request());
    $container->service(TokenStorageInterface::class)
        ->setToken(new UsernamePasswordToken(new SecurityUser($actor), 'main'))
    ;
}

// Takes a live session to an organization of the person it is of, as the request of the browser that holds it.
$switchTheSession = static function (string $sessionId) use ($container, $organizationId): void {
    $request = new Request();
    $request->setSession(new Session(new MockArraySessionStorage()));
    $container->service(RequestStack::class)->push($request);

    $current = SessionId::fromString($sessionId);
    $session = $container->service(SessionRepository::class)->findActiveById($current);
    assert($session instanceof LiveSession);
    $chosen = array_find(
        $container->service(PersonMemberships::class)->of($session->userId()),
        static fn (HeldMembership $held): bool => $held->isOf($organizationId),
    );
    assert($chosen instanceof HeldMembership);

    $container->service(SwitchOrganization::class)
        ->to($chosen->id, $current, $session->userId(), $session->organizationId())
    ;
};

// What signing in does once the credential is proven, without the browser that proved it.
$signIn = static function (string $userId) use ($container, $organizationId): void {
    (new StartSession(
        $container->service(SessionRepository::class),
        new RecordingCurrentSessionReference(),
        $container->service(EventBus::class),
        $container->service(TransactionManager::class),
        $container->service(Clock::class),
        $container->service(SessionSubjectLock::class),
    ))->start(
        $userId,
        $organizationId,
        $container->service(UserRepository::class)->findById($userId)?->passwordHash()?->toString(),
        'A browser',
        null,
        false,
    );
};

try {
    match ($act) {
        'invite' => $container->service(SendInvitation::class)->invite($subject, Role::EDITOR),
        'accept' => $container->service(AcceptInvitation::class)->accept($subject, AcceptanceProof::withNewPassword(
            static fn (): HashedPassword => HashedPassword::fromHash('chosen-elsewhere'),
        )),
        'accept-with-the-account' => $container->service(AcceptInvitation::class)->accept(
            $subject,
            AccountProof::given($container->service(UserRepository::class)),
        ),
        'invite-administrator' => $container->service(SendInvitation::class)->invite($subject, Role::ADMIN),
        'promote' => $container->service(ChangeUserRoles::class)->run($subject, Role::ADMIN),
        'demote' => $container->service(ChangeUserRoles::class)->run($subject, Role::EDITOR),
        'suspend' => $container->service(ChangeUserStatus::class)->suspend($subject),
        'reinstate' => $container->service(ChangeUserStatus::class)->reinstate($subject),
        'erase' => $container->service(FulfilIdentityErasure::class)->execute($subject),
        'erase-by-address' => $container->service(EraseSubjectByAddress::class)->execute(Email::from($subject)),
        'unlock' => $container->service(UnlockUserAccount::class)->run($subject),
        'reset-second-factor' => $container->service(ResetSecondFactor::class)->run($subject),
        'complete-reset' => $container->service(CompletePasswordReset::class)->complete(
            $subject,
            static fn (): HashedPassword => HashedPassword::fromHash('chosen-by-the-intruder'),
        ),
        'change-password' => $container->service(ChangeMyPassword::class)->change(
            $subject,
            static fn (HashedPassword $stored): bool => 'a-hash' === $stored->toString(),
            static fn (): bool => false,
            static fn (): HashedPassword => HashedPassword::fromHash('chosen-by-the-intruder'),
        ),
        'redeem' => $container->service(RedeemRecoverySecret::class)->redeem($subject, static function (): void {
        }),
        'revoke-recovery-secret' => $container->service(RevokeRecoverySecret::class)->revoke(
            $subject,
            static fn (HashedPassword $stored): bool => 'a-hash' === $stored->toString(),
        ),
        'mint-recovery-secret' => $container->service(MintRecoverySecret::class)->mint(
            $subject,
            static fn (HashedPassword $stored): bool => 'a-hash' === $stored->toString(),
        ),
        'secure' => $container->service(SecureAccount::class)->run($subject, HashedPassword::fromHash('unknown')),
        'end-sessions' => $container->service(RevokeAllSessions::class)->revoke($subject),
        'remove' => $container->service(RemoveFromOrganization::class)->run($subject),
        'resweep' => $container->service(ResweepErasedSubjects::class)->resweep(),
        'join' => $container->service(TransactionManager::class)->transactional(
            static function () use ($container, $organizationId, $subject): void {
                $container->service(UserRepository::class)->findByIdForUpdate($subject)
                    ?? throw UserNotFound::withId($subject);
                $container->service(GrantMembership::class)->grantIn($organizationId, $subject, Role::VIEWER);
            },
        ),
        'sign-in' => $signIn($subject),
        'switch' => $switchTheSession($subject),
        'end-expired-invitations' => $container->service(EndExpiredInvitations::class)->end(),
        default => throw new InvalidArgumentException("There is no act \"{$act}\" here."),
    };

    fwrite(STDOUT, "done\n");
} catch (DomainException $refusal) {
    fwrite(STDOUT, $refusal->type() . "\n");
} catch (ValidationFailedException) {
    fwrite(STDOUT, "validation-failed\n");
}
