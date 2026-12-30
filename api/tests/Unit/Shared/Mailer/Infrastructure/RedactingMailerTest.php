<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Infrastructure;

use Erpify\Shared\Mailer\Infrastructure\MailAssemblyField;
use Erpify\Shared\Mailer\Infrastructure\MailDeliveryFailed;
use Erpify\Shared\Mailer\Infrastructure\RedactingMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Throwable;

/**
 * The half of the mail boundary a transport decorator cannot reach: the message is refused while it is being
 * built, before anything has been handed to a transport at all.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per field and per way its assembly is refused
 *
 * @internal
 */
#[CoversClass(RedactingMailer::class)]
#[CoversClass(MailAssemblyField::class)]
#[CoversClass(MailDeliveryFailed::class)]
final class RedactingMailerTest extends TestCase
{
    private const string FROM = 'sender@erpify.test';

    private const string RECIPIENT = 'alice@example.test';

    /**
     * Refused by `MessageIDValidation`: a bare local part has no domain to validate. Spelled with a plausible
     * person's name because the assertion is that this string does not survive, and a placeholder nobody would
     * mistake for an address would pass a `assertStringNotContainsString` for the wrong reason.
     */
    private const string MALFORMED_RECIPIENT = 'alice';

    #[Test]
    public function itAssemblesTheEnvelopeAndBothBodiesFromTheStringsItIsGiven(): void
    {
        $mailer = new CapturingMailer();

        (new RedactingMailer($mailer))->send(
            from: self::FROM,
            recipientEmail: self::RECIPIENT,
            subject: 'Subject',
            text: 'text body',
            html: '<p>html body</p>',
        );

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame([self::FROM], $this->addresses($email->getFrom()));
        $this->assertSame([self::RECIPIENT], $this->addresses($email->getTo()));
        $this->assertSame('Subject', $email->getSubject());
        $this->assertSame('text body', $email->getTextBody());
        $this->assertSame('<p>html body</p>', $email->getHtmlBody());
    }

    /**
     * A line break in a subject would start a header of the sender's choosing. The message encodes it instead, so
     * what a subject holds stays inside the subject.
     */
    #[Test]
    public function aLineBreakInASubjectStartsNoHeader(): void
    {
        $mailer = new CapturingMailer();

        (new RedactingMailer($mailer))->send(
            from: self::FROM,
            recipientEmail: self::RECIPIENT,
            subject: "Hola\r\nBcc: thief@evil.test\r\n\r\nbody",
            text: 'text body',
            html: null,
        );

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame([], $email->getBcc());
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $email->toString());
        $this->assertSame(1, \preg_match_all('/^Subject:/mi', $email->toString()));
    }

    /**
     * The defect this class exists for. `Mime\Address` embeds the value it refuses in its message, and every
     * caller of a sender wraps the send best-effort and logs the throwable, so before the translation the
     * rejected address was written verbatim to a sink no erasure path reaches.
     */
    #[Test]
    public function aRefusedRecipientDoesNotSurviveTheAssembly(): void
    {
        $thrown = $this->assembleAndCatch(recipient: self::MALFORMED_RECIPIENT);

        $this->assertStringNotContainsString(self::MALFORMED_RECIPIENT, $thrown->getMessage());
    }

    /**
     * The sender is a configured value rather than a person's, and it is refused by the same parser at the
     * same site — so it is translated by the same arm, and the diagnosis has to survive it.
     */
    #[Test]
    public function aRefusedSenderReportsTheRefusingClassAndItsOrigin(): void
    {
        $thrown = $this->assembleAndCatch(from: 'not-an-address');

        $this->assertMatchesRegularExpression(
            '/^Mail assembly failed on from \(\S+\) at Address\.php:\d+\.$/',
            $thrown->getMessage(),
        );
    }

    /**
     * The class and the origin cannot separate these four: one parser refuses all of them at one line of one
     * vendor file. Without the argument name a deploy that can send no mail at all — an unset or malformed
     * `MAILER_FROM` — reads exactly like one stored address being bad, and the scheduled lockout notice turns
     * that into an unattributable warning per tick, for ever, because it never stamps a suppression window
     * behind a send that failed.
     */
    #[Test]
    public function eachRefusedArgumentIsNamed(): void
    {
        $messages = [
            $this->assembleAndCatch(from: 'not-an-address')->getMessage(),
            $this->assembleAndCatch(from: '')->getMessage(),
            $this->assembleAndCatch(recipient: self::MALFORMED_RECIPIENT)->getMessage(),
            $this->assembleAndCatch(recipient: '')->getMessage(),
        ];

        $this->assertCount(2, \array_unique($messages), 'a refused sender and a refused recipient read alike');
        $this->assertStringContainsString(' on from ', $messages[0]);
        $this->assertStringContainsString(' on from ', $messages[1]);
        $this->assertStringContainsString(' on recipientEmail ', $messages[2]);
        $this->assertStringContainsString(' on recipientEmail ', $messages[3]);
    }

    /**
     * The one field of the refusal that is not composed. A normalising formatter walks the chain and prints
     * each link's own message, so a chained original would hand back the address the composition dropped —
     * and `TransportException::getDebug()` would come back with it, `RCPT TO:` included.
     */
    #[Test]
    public function theRefusedValueIsNotReachableThroughAChainedOriginal(): void
    {
        $thrown = $this->assembleAndCatch(recipient: self::MALFORMED_RECIPIENT);

        $this->assertNotInstanceOf(Throwable::class, $thrown->getPrevious());
    }

    /**
     * `null` is a mail with no part of that type, which is the vendor's own contract and the reason the two
     * bodies are nullable here: taking assembly away from the callers is not a reason to take that shape away
     * with it. Distinct from `''`, which is a mail carrying one empty part.
     */
    #[Test]
    public function aBodyGivenAsNullBecomesNoPartRatherThanAnEmptyOne(): void
    {
        $mailer = new CapturingMailer();

        (new RedactingMailer($mailer))->send(
            from: self::FROM,
            recipientEmail: self::RECIPIENT,
            subject: 'Subject',
            text: 'text body',
            html: null,
        );

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);
        $this->assertNull($email->getHtmlBody());
        $this->assertSame('text body', $email->getTextBody());
    }

    /**
     * No reply code and no enhanced status, because nothing has spoken to a server. The words are asserted
     * rather than the absence of a number: `code none, status none` would be a measurement of a conversation
     * that never happened, and it reads as one.
     */
    #[Test]
    public function anAssemblyFailureClaimsNoReplyItCouldNotHaveReceived(): void
    {
        $thrown = $this->assembleAndCatch(recipient: self::MALFORMED_RECIPIENT);

        $this->assertStringNotContainsString('code', $thrown->getMessage());
        $this->assertStringNotContainsString('status', $thrown->getMessage());
        $this->assertStringNotContainsString('SMTP', $thrown->getMessage());
    }

    #[Test]
    public function nothingIsHandedToTheMailerWhenTheMessageCannotBeBuilt(): void
    {
        $mailer = new CapturingMailer();

        try {
            (new RedactingMailer($mailer))->send(
                from: self::FROM,
                recipientEmail: self::MALFORMED_RECIPIENT,
                subject: 'Subject',
                text: 'text body',
                html: '<p>html body</p>',
            );
            $this->fail('a message that cannot be assembled was reported as sent');
        } catch (MailDeliveryFailed) {
            $this->assertNotInstanceOf(Email::class, $mailer->lastEmail);
        }
    }

    /**
     * A line break in an address would be read by the mail server as the next SMTP command. The address is refused for
     * holding a control character, a check made before the e-mail parser is asked, so the refusal does not depend on
     * which forms that parser admits.
     */
    #[Test]
    #[DataProvider('provideAnAddressHoldingALineBreakIsRefusedBeforeItIsParsedCases')]
    public function anAddressHoldingALineBreakIsRefusedBeforeItIsParsed(string $address): void
    {
        foreach ([$this->assembleAndCatch(from: $address), $this->assembleAndCatch(recipient: $address)] as $thrown) {
            $this->assertStringContainsString(InvalidArgumentException::class, $thrown->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnAddressHoldingALineBreakIsRefusedBeforeItIsParsedCases(): iterable
    {
        yield 'in a quoted local part' => ["\"a\r\nRCPT TO:<thief@evil.test>\r\nb\"@example.test"];

        yield 'folded in a quoted local part' => ["\"a\r\n b\"@example.test"];

        yield 'in a comment' => ["alice(x\r\ny)@example.test"];

        yield 'in a domain literal' => ["alice@[192.168.1.10\r\nX]"];

        yield 'after a display name' => ["Alice <\"a\r\nb\"@example.test>"];
    }

    /**
     * The send is outside the `try` on purpose. The transport boundary already composes a delivery failure out
     * of the reply, and re-translating it here would rebuild that message from THIS class's own name and
     * origin — an operator would read the assembly site instead of the socket, and the SMTP code and status
     * would be gone.
     */
    #[Test]
    public function aDeliveryFailureIsNotRecomposedOnItsWayOut(): void
    {
        $translated = MailDeliveryFailed::from(new RuntimeException('Connection refused'));

        $inner = $this->createStub(MailerInterface::class);
        $inner->method('send')->willThrowException($translated);

        try {
            (new RedactingMailer($inner))->send(
                from: self::FROM,
                recipientEmail: self::RECIPIENT,
                subject: 'Subject',
                text: 'text body',
                html: '<p>html body</p>',
            );
            $this->fail('the delivery failure did not reach the caller');
        } catch (MailDeliveryFailed $mailDeliveryFailed) {
            $this->assertSame($translated, $mailDeliveryFailed);
        }
    }

    private function assembleAndCatch(
        string $from = self::FROM,
        string $recipient = self::RECIPIENT,
    ): MailDeliveryFailed {
        try {
            (new RedactingMailer(new CapturingMailer()))->send(
                from: $from,
                recipientEmail: $recipient,
                subject: 'Subject',
                text: 'text body',
                html: '<p>html body</p>',
            );
        } catch (MailDeliveryFailed $mailDeliveryFailed) {
            return $mailDeliveryFailed;
        }

        $this->fail('the boundary assembled a message the MIME parser refuses');
    }

    /**
     * @param array<Address> $addresses
     *
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return \array_values(
            \array_map(static fn (Address $address): string => $address->getAddress(), $addresses),
        );
    }
}
