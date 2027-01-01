<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Monitoring\Infrastructure\Sentry;

use Erpify\Shared\ErrorContract\Application\CommandLineRedaction;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventScrubber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\SentryBundle\EventListener\ConsoleListener;
use Sentry\State\Hub;
use Sentry\State\Scope;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

/**
 * What the SDK's own console listener leaves on an event, after the scrub. The listener is the installed one, so a
 * release that renames the field it writes reddens this instead of sending the argv out under another name.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the listener of the SDK, the console it listens to and the event
 *
 * @internal
 */
#[CoversClass(SentryEventScrubber::class)]
#[CoversClass(CommandLineRedaction::class)]
final class SentryCommandLineRedactionTest extends TestCase
{
    private const string PASSWORD = 'S3cret-passphrase';

    private const string SUBJECT = '0193a1f2-7c4d-7e21-9b3a-8f14e45fceea';

    #[Test]
    public function anErrorKeepsTheCommandNameAndNothingTypedAfterIt(): void
    {
        $event = $this->eventOfACommand(Event::createEvent());

        $this->assertStringContainsString(self::PASSWORD, $this->everythingIn($event), 'the SDK sends the argv');

        $this->assertOnlyTheNameIsLeft((new SentryEventScrubber())($event));
    }

    #[Test]
    public function aTransactionKeepsTheCommandNameAndNothingTypedAfterIt(): void
    {
        $event = $this->eventOfACommand(Event::createTransaction());

        $this->assertStringContainsString(self::PASSWORD, $this->everythingIn($event), 'the SDK sends the argv');

        $this->assertOnlyTheNameIsLeft((new SentryEventScrubber())->scrubTransaction($event));
    }

    #[Test]
    #[DataProvider('provideACommandLineThatCannotBeReadIsWithheldWholeCases')]
    public function aCommandLineThatCannotBeReadIsWithheldWhole(mixed $commandLine): void
    {
        $event = Event::createEvent();
        $event->setExtra(['Full command' => $commandLine]);

        $this->assertSame(['Full command' => 'REDACTED'], (new SentryEventScrubber())($event)->getExtra());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideACommandLineThatCannotBeReadIsWithheldWholeCases(): iterable
    {
        yield 'an option before the name' => ['--env=prod identity:gdpr:erase-subject ' . self::SUBJECT];

        yield 'a value glued to the name' => ['identity:gdpr:erase-subject=' . self::SUBJECT];

        yield 'a list of tokens' => [['identity:gdpr:erase-subject', self::SUBJECT]];
    }

    #[Test]
    public function anArgumentTheConsoleCannotPlaceIsWithheldFromItsMessage(): void
    {
        $refusal = null;

        try {
            (new ArgvInput(['bin/console', self::PASSWORD], new InputDefinition()))->validate();
        } catch (ExceptionInterface $exception) {
            $refusal = $exception;
        }

        $this->assertInstanceOf(ExceptionInterface::class, $refusal);
        $this->assertStringContainsString(self::PASSWORD, $refusal->getMessage(), 'the console quotes what was typed');
        $this->assertMessageSentFor($refusal, 'REDACTED');
    }

    #[Test]
    public function aNameTheConsoleDoesNotKnowIsWithheldFromItsMessage(): void
    {
        $this->assertMessageSentFor(
            new CommandNotFoundException(\sprintf('Command "%s" is not defined.', self::PASSWORD)),
            'REDACTED',
        );
    }

    #[Test]
    public function theMessageOfAnyOtherExceptionIsKept(): void
    {
        $this->assertMessageSentFor(new RuntimeException('the disk is full'), 'the disk is full');
    }

    private function assertMessageSentFor(Throwable $throwable, string $expected): void
    {
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag($throwable)]);

        $this->assertSame([[$throwable::class, $expected]], \array_map(
            static fn (ExceptionDataBag $exception): array => [$exception->getType(), $exception->getValue()],
            (new SentryEventScrubber())($event)->getExceptions(),
        ));
    }

    private function assertOnlyTheNameIsLeft(Event $event): void
    {
        $this->assertSame(['Full command' => 'organization:administrator:create REDACTED'], $event->getExtra());
        $this->assertStringNotContainsString(self::PASSWORD, $this->everythingIn($event));
        $this->assertStringNotContainsString(self::SUBJECT, $this->everythingIn($event));
    }

    private function eventOfACommand(Event $event): Event
    {
        $hub = new Hub();
        $argv = ['bin/console', 'organization:administrator:create', self::SUBJECT, self::PASSWORD];

        (new ConsoleListener($hub))->handleConsoleCommandEvent(new ConsoleCommandEvent(
            new Command('organization:administrator:create'),
            new ArgvInput($argv),
            new NullOutput(),
        ));

        $hub->configureScope(static function (Scope $scope) use ($event): void {
            $scope->applyToEvent($event);
        });

        return $event;
    }

    private function everythingIn(Event $event): string
    {
        return (string) \json_encode([
            $event->getExtra(),
            $event->getTags(),
            $event->getContexts(),
            $event->getTransaction(),
            \count($event->getBreadcrumbs()),
        ]);
    }
}
