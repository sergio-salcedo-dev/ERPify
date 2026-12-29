<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Http;

use Erpify\Iam\Identity\Infrastructure\Http\ExistingCredential;
use Erpify\Iam\Invitation\Infrastructure\Http\AcceptInvitationRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[CoversClass(AcceptInvitationRequest::class)]
final class AcceptInvitationRequestTest extends TestCase
{
    private const string NEW = 'a-valid-password';

    /**
     * @param list<string> $refused
     */
    #[DataProvider('provideItCarriesExactlyOnePasswordCases')]
    public function testItCarriesExactlyOnePassword(AcceptInvitationRequest $request, array $refused): void
    {
        $violations = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator()
            ->validate($request)
        ;

        $this->assertSame($refused, \array_map(
            static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(),
            [...$violations],
        ));
    }

    /**
     * @return iterable<string, array{AcceptInvitationRequest, list<string>}>
     */
    public static function provideItCarriesExactlyOnePasswordCases(): iterable
    {
        yield 'a new one' => [new AcceptInvitationRequest('t', self::NEW), []];
        yield 'the current one' => [new AcceptInvitationRequest('t', null, 'x'), []];
        yield 'the current one and a code' => [new AcceptInvitationRequest('t', null, 'x', '123456'), []];
        yield 'neither' => [new AcceptInvitationRequest('t'), ['']];
        yield 'an empty new one' => [new AcceptInvitationRequest('t', ''), ['password']];
        yield 'both' => [new AcceptInvitationRequest('t', self::NEW, 'x'), ['currentPassword']];
        yield 'a new one the policy refuses' => [new AcceptInvitationRequest('t', 'short'), ['password']];
        yield 'an empty current one' => [new AcceptInvitationRequest('t', null, ''), ['currentPassword']];
        yield 'a code too long to be one' => [
            new AcceptInvitationRequest(
                't',
                null,
                'x',
                \str_repeat('1', ExistingCredential::SECOND_FACTOR_CODE_LENGTH_CEILING + 1),
            ),
            ['code'],
        ];
        yield 'a current one too long to be one' => [
            new AcceptInvitationRequest('t', null, \str_repeat('x', ExistingCredential::LENGTH_CEILING + 1)),
            ['currentPassword'],
        ];
    }
}
