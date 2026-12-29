<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonyAccountLockedEmailSender;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\NotifyLockedIdentitiesHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\NotifyLockedIdentitiesMessage;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Email;

/**
 * The scheduled worker's own handler, with no request anywhere: one tick writes to each locked owner in the language
 * that person stored, and to one who stored none in the installation's, whatever the mail before it was written in.
 *
 * Runs inside a rolled-back transaction.
 *
 * @internal
 */
#[CoversClass(SymfonyAccountLockedEmailSender::class)]
#[CoversClass(MailLocale::class)]
final class MailLanguageInTheWorkerFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string ENGLISH = 'Your ERPify account has been temporarily locked';

    private const string SPANISH = 'Tu cuenta de ERPify se ha bloqueado temporalmente';

    private EntityManagerInterface $entityManager;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->entityManager->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->entityManager->rollback();
        parent::tearDown();
    }

    public function testOneTickWritesToEachPersonInTheirOwnLanguage(): void
    {
        $expected = [
            $this->lockedOwner('es') => self::SPANISH,
            $this->lockedOwner(null) => self::ENGLISH,
            $this->lockedOwner('es') => self::SPANISH,
            $this->lockedOwner('en') => self::ENGLISH,
        ];
        $this->assertNull($this->service(RequestStack::class)->getCurrentRequest());

        $this->service(NotifyLockedIdentitiesHandler::class)(new NotifyLockedIdentitiesMessage());

        $subjects = $this->subjectsByRecipient();
        // The tick serves the owners in an order of its own.
        \ksort($expected);
        \ksort($subjects);
        $this->assertSame($expected, \array_intersect_key($subjects, $expected));
    }

    private function lockedOwner(?string $language): string
    {
        $id = Uuid::generate();
        $email = \sprintf('mail-language-%s@erpify.test', $id);
        $user = User::register($id, $email, HashedPassword::fromHash('hashed-' . $id));

        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt(SystemClock::now());
        }

        $user->pullDomainEvents();
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        if (null !== $language) {
            $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO iam_user_preferences (id, user_id, language, created_at, updated_at) '
                . 'VALUES (:id, :person, :language, NOW(), NOW())',
                ['id' => Uuid::generate(), 'person' => $id, 'language' => $language],
            );
        }

        return $email;
    }

    /**
     * @return array<string, ?string>
     */
    private function subjectsByRecipient(): array
    {
        $logger = self::getContainer()->get('mailer.message_logger_listener');
        $this->assertInstanceOf(MessageLoggerListener::class, $logger);
        $subjects = [];

        foreach ($logger->getEvents()->getMessages() as $message) {
            if ($message instanceof Email) {
                foreach ($message->getTo() as $address) {
                    $subjects[$address->getAddress()] = $message->getSubject();
                }
            }
        }

        return $subjects;
    }
}
