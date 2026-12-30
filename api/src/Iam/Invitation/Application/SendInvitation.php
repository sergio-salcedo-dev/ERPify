<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use DateInterval;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\IdentityAddressLock;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Shared\Validation\Application\Validator;
use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Asks the holder of an address to join the organization in context: writes the {@see Invitation} (`CREATED → SENT`)
 * with the address, the roles and the token digest, and publishes its events, in ONE transaction. The email is sent
 * AFTER commit (its plaintext token never touches the transaction or a domain event).
 *
 * **No account is read or written.** Whether somebody already has the address is not this organization's to know, so
 * what is written, answered, mailed and audited is the same either way, and so is the work done. The one question asked
 * is about the organization's own people: an address it has already, as a member or pending, is refused. A person is
 * created or found when they accept ({@see AcceptInvitation}).
 *
 * The address is held before the question, so two invitations to it are decided one after the other and the second
 * reads what the first wrote.
 *
 * **An invitation that hands out `ADMIN` is an act on who administers the organization**, so it waits for the others
 * and is refused to somebody who stopped being an administrator meanwhile ({@see AdministrationLock}).
 *
 * The single use case behind the console command and the HTTP surface: each is a thin adapter over the returned
 * {@see IssuedInvitation}. The raw `<invitationId>.<secret>` composite is returned once so a caller can hand it over
 * out of band when the email did not get out — never logged, never persisted.
 *
 * The post-commit email is best-effort: the invitation is already durable, so a mailer fault must not abort the
 * caller mid-hand-over. The fault is *available* to the caller on {@see IssuedInvitation} rather than only
 * logged, because an invitation that is live and undeliverable is precisely the state whose only remedy —
 * handing the token over out of band — needs whoever is holding the prompt to know it happened. The console
 * adapters act on it; {@see \Erpify\Iam\Invitation\Infrastructure\Http\CreateInvitationController} still
 * answers `201` and drops it, since surfacing it there would change the wire contract.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one transaction over the locks, the question, the row and its trail
 */
final readonly class SendInvitation
{
    public function __construct(
        private OrganizationPeople $people,
        private IdentityAddressLock $addressLock,
        private InvitationRepository $invitations,
        private SendInvitationEmailBestEffort $emailSender,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private TenantContext $tenant,
        private AdministrationLock $administrationLock,
        private Validator $validator,
        private RecordInvitationAudit $audit,
    ) {
    }

    /**
     * What is no address, or one the organization already has, is a 422 on `email`.
     *
     * @throws AdministrationNoLongerHeld when it hands out ADMIN and the acting person no longer administers the
     *                                    organization (403)
     */
    public function invite(#[SensitiveParameter] string $email, Role ...$roles): IssuedInvitation
    {
        // Weighed before the transaction, so what is no address never opens one.
        $address = $this->addressFrom($email);
        $written = $this->transactionManager->transactional(
            fn (): WrittenInvitation => $this->issue($address, ...$roles),
        );

        return new IssuedInvitation($written->acceptToken, $this->mail($written));
    }

    /**
     * Everything but the mail, for a caller whose own transaction creates more than the invitation. MUST run inside
     * one; {@see mail()} follows its commit.
     *
     * @throws AdministrationNoLongerHeld as {@see invite()}
     */
    public function write(#[SensitiveParameter] string $email, Role ...$roles): WrittenInvitation
    {
        return $this->issue($this->addressFrom($email), ...$roles);
    }

    /**
     * @return bool whether the mailer took it
     */
    public function mail(WrittenInvitation $written): bool
    {
        return $this->emailSender->send($written->address, $written->acceptToken);
    }

    /** The address, then the organization, then the rows: the order of everybody who takes them. */
    private function issue(#[SensitiveParameter] Email $address, Role ...$roles): WrittenInvitation
    {
        $invitationId = Uuid::generate();
        $generated = SingleUseToken::mint($this->clock->now()->add(new DateInterval(Invitation::TTL_SPEC)));

        $this->addressLock->hold($address);

        if (\in_array(Role::ADMIN, $roles, true)) {
            $this->administrationLock->take();
        }

        $this->ensureNotOneOfTheOrganizations($address);

        $invitation = Invitation::create(
            $invitationId,
            $this->tenant->organizationId(),
            $address->toString(),
            $generated->token,
            ...$roles,
        );
        $invitation->markSent();

        $this->invitations->save($invitation);
        $this->audit->created($invitation);
        $this->eventBus->publish(...$invitation->pullDomainEvents());

        return new WrittenInvitation(
            $invitationId,
            $address->toString(),
            $invitationId . '.' . $generated->plaintext(),
        );
    }

    private function addressFrom(#[SensitiveParameter] string $email): Email
    {
        $this->validator->ensure($email, [
            new Assert\NotBlank(normalizer: 'trim'),
            new Assert\Length(max: 255),
            new Assert\Regex(
                pattern: Email::LINE_BREAK_OR_CONTROL,
                message: 'This value is not a valid email address.',
                match: false,
                // `trim()` would take a NUL off the ends too, and the value object, which keeps it, would refuse it
                // with no violation to show.
                normalizer: static fn (string $typed): string => \trim($typed, " \t\n\r\x0B"),
            ),
        ], propertyPath: 'email');

        $address = Email::from($email);

        $this->validator->ensure($address->toString(), [
            new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT),
            new Assert\Length(max: 255),
        ], propertyPath: 'email');

        return $address;
    }

    private function ensureNotOneOfTheOrganizations(#[SensitiveParameter] Email $address): void
    {
        $this->validator->ensure(
            $this->people->includesAddress($address),
            new Assert\IsFalse(message: 'This email is already in use.'),
            propertyPath: 'email',
        );
    }
}
