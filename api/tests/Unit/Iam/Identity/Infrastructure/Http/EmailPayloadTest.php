<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Infrastructure\Http\ForgotPasswordRequest;
use Erpify\Iam\Invitation\Infrastructure\Http\InviteUserRequest;
use Erpify\Shared\Access\Domain\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Validation;

/**
 * The two payloads through which a caller names an e-mail address nobody has vetted. What an address must not hold
 * is refused before the e-mail parser runs, so neither the forms it admits nor what it costs decides the answer.
 *
 * @internal
 */
#[CoversClass(ForgotPasswordRequest::class)]
#[CoversClass(InviteUserRequest::class)]
final class EmailPayloadTest extends TestCase
{
    #[Test]
    #[DataProvider('provideRefusesAnAddressForTheFirstReasonAloneCases')]
    public function refusesAnAddressForTheFirstReasonAlone(string $email, string $code): void
    {
        $this->assertSame([$code], $this->codes(new ForgotPasswordRequest($email)));
        $this->assertSame([$code], $this->codes(new InviteUserRequest($email, [Role::VIEWER->value])));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusesAnAddressForTheFirstReasonAloneCases(): iterable
    {
        yield 'a line break in a quoted local part' => [
            "\"a\r\nRCPT TO:<thief@evil.test>\r\nb\"@erpify.test",
            Regex::REGEX_FAILED_ERROR,
        ];

        yield 'a folded line in a quoted local part' => ["\"a\r\n b\"@erpify.test", Regex::REGEX_FAILED_ERROR];

        yield 'a line break in a comment' => ["alice(x\r\ny)@erpify.test", Regex::REGEX_FAILED_ERROR];

        yield 'a line break in a domain literal' => ["alice@[192.168.1.10\r\nX]", Regex::REGEX_FAILED_ERROR];

        yield 'NUL, which the parser admits' => ["ali\0ce@erpify.test", Regex::REGEX_FAILED_ERROR];

        yield 'a quoted local part' => ['"john doe"@erpify.test', Email::INVALID_FORMAT_ERROR];

        yield 'a comment in the local part' => ['alice(x)@erpify.test', Email::INVALID_FORMAT_ERROR];

        yield 'a comment in the domain' => ['alice@(x)erpify.test', Email::INVALID_FORMAT_ERROR];

        yield 'a domain literal' => ['alice@[192.168.1.10]', Email::INVALID_FORMAT_ERROR];

        // Never handed to the parser, whose cost grows with the length: it would answer INVALID_FORMAT_ERROR as well.
        yield 'an oversized address' => [
            'alice@' . \str_repeat("\u{E9}-", 10_000) . '.test',
            Length::TOO_LONG_ERROR,
        ];
    }

    #[Test]
    public function acceptsAnOrdinaryAddress(): void
    {
        $this->assertSame([], $this->codes(new ForgotPasswordRequest('alice@erpify.test')));
        $this->assertSame([], $this->codes(new InviteUserRequest('alice@erpify.test', [Role::VIEWER->value])));
    }

    /**
     * @return list<string|null>
     */
    private function codes(object $payload): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $codes = [];

        foreach ($validator->validate($payload) as $violation) {
            $codes[] = $violation->getCode();
        }

        return $codes;
    }
}
