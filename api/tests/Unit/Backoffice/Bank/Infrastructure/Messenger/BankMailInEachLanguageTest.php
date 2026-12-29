<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Messenger;

use Closure;
use Erpify\Backoffice\Bank\Infrastructure\Messenger\SendEmailOnBankChanged;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\AdministratorNotice;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Tests\Double\Mailer\InMemoryAdministratorMailboxes;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankCreatedDomainEventMother;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankSnapshotMother;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankUpdatedDomainEventMother;
use Erpify\Tests\Unit\Shared\Event\Application\RecordingDomainEventHandlerDeduplicator;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @internal
 */
#[CoversClass(SendEmailOnBankChanged::class)]
#[CoversClass(SendAdministratorNotice::class)]
#[CoversClass(AdministratorNotice::class)]
final class BankMailInEachLanguageTest extends TestCase
{
    /**
     * @param Closure(SendEmailOnBankChanged): void $handle
     */
    #[DataProvider('provideTheWholeMailIsInTheInstallationsLanguageCases')]
    public function testTheWholeMailIsInTheInstallationsLanguage(
        Locale $locale,
        Closure $handle,
        string $subject,
        string $body,
    ): void {
        $mailer = new CapturingMailer();

        $handle(new SendEmailOnBankChanged(new SendAdministratorNotice(
            RecordingDomainEventHandlerDeduplicator::granting(),
            MailBench::notifications($mailer, $locale),
            InMemoryAdministratorMailboxes::holding('administrator@erpify.test'),
            new NullLogger(),
        )));

        $this->assertSame($subject, $mailer->lastEmail?->getSubject());
        $this->assertSame(
            $body,
            // ICU sets a no-break space before the hour in some releases of its data.
            \preg_replace('/[\x{00a0}\x{202f}]/u', ' ', (string) $mailer->lastEmail->getTextBody()),
        );
    }

    /**
     * @return iterable<string, array{Locale, Closure(SendEmailOnBankChanged): void, string, string}>
     */
    public static function provideTheWholeMailIsInTheInstallationsLanguageCases(): iterable
    {
        $bank = BankSnapshotMother::create('Acme', 'ACM', '2017-03-08T14:22:37+00:00', '2017-04-09T08:05:00+02:00');
        $created = static fn (SendEmailOnBankChanged $handler) => $handler
            ->onBankCreated(BankCreatedDomainEventMother::create(snapshot: $bank))
        ;
        $updated = static fn (SendEmailOnBankChanged $handler) => $handler
            ->onBankUpdated(BankUpdatedDomainEventMother::create(snapshot: $bank))
        ;
        $english = <<<'TEXT'
            Name: Acme
            Code: ACM
            Created: 8 March 2017 at 14:22:37 GMT
            Updated: 9 April 2017 at 08:05:00 GMT+2
            TEXT;
        $spanish = <<<'TEXT'
            Nombre: Acme
            Código: ACM
            Creado: 8 de marzo de 2017, 14:22:37 GMT
            Actualizado: 9 de abril de 2017, 8:05:00 GMT+2
            TEXT;

        yield 'created, en' => [
            Locale::EN, $created, '[ERPify] Bank created', "Event: erpify.backoffice.bank.created\n\n" . $english,
        ];
        yield 'created, es' => [
            Locale::ES, $created, '[ERPify] Banco creado', "Evento: erpify.backoffice.bank.created\n\n" . $spanish,
        ];
        yield 'updated, en' => [
            Locale::EN, $updated, '[ERPify] Bank updated', "Event: erpify.backoffice.bank.updated\n\n" . $english,
        ];
        yield 'updated, es' => [
            Locale::ES, $updated, '[ERPify] Banco actualizado', "Evento: erpify.backoffice.bank.updated\n\n" . $spanish,
        ];
    }
}
