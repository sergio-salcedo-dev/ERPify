<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Domain\Enum\PersonStatus;
use Erpify\Iam\Identity\Infrastructure\Http\ChangeUserStatusRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Pins the boundary contract of the change-status payload: the three legal targets pass, while a well-typed
 * but illegal target (`INVITED` / `REVOKED`) raises a violation so `#[MapRequestPayload]` answers 422 before
 * {@see \Erpify\Iam\Identity\Application\ChangeUserStatus} runs. A value outside {@see PersonStatus} is
 * rejected earlier, at enum denormalization — that path is a request-mapping concern, exercised over HTTP.
 *
 * @internal
 */
#[CoversClass(ChangeUserStatusRequest::class)]
final class ChangeUserStatusRequestTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    }

    #[Test]
    #[DataProvider('provideALegalTransitionTargetPassesValidationCases')]
    public function aLegalTransitionTargetPassesValidation(PersonStatus $status): void
    {
        $this->assertCount(0, $this->validator->validate(new ChangeUserStatusRequest($status, 'the-current-password')));
    }

    /**
     * @return iterable<string, array{PersonStatus}>
     */
    public static function provideALegalTransitionTargetPassesValidationCases(): iterable
    {
        yield 'reinstate' => [PersonStatus::ACTIVE];
        yield 'suspend' => [PersonStatus::SUSPENDED];
        yield 'deactivate' => [PersonStatus::DEACTIVATED];
    }

    #[Test]
    public function aBlankCurrentPasswordIsRejected(): void
    {
        $violations = $this->validator->validate(new ChangeUserStatusRequest(PersonStatus::SUSPENDED));

        $this->assertCount(1, $violations);
        $this->assertSame('currentPassword', $violations->get(0)->getPropertyPath());
    }

    #[Test]
    #[DataProvider('provideAnIllegalTransitionTargetIsRejectedCases')]
    public function anIllegalTransitionTargetIsRejected(PersonStatus $status): void
    {
        $violations = $this->validator->validate(new ChangeUserStatusRequest($status, 'the-current-password'));

        $this->assertCount(1, $violations);
        $this->assertSame('status', $violations->get(0)->getPropertyPath());
    }

    /**
     * @return iterable<string, array{PersonStatus}>
     */
    public static function provideAnIllegalTransitionTargetIsRejectedCases(): iterable
    {
        yield 'invited' => [PersonStatus::INVITED];
        yield 'revoked' => [PersonStatus::REVOKED];
    }
}
