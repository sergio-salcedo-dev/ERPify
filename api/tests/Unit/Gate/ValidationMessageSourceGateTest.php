<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Validation\Infrastructure\EnumTypeValidator;
use Erpify\Tests\Support\ConstraintMessages;
use Erpify\Tests\Support\ConstraintMessageSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The reader behind the coverage of the validation messages, over planted sources: each spelling of a sentence is
 * either read or refused, because one it skipped would leave {@see ValidationMessageCoverageGateTest} green.
 *
 * @internal
 */
#[CoversNothing]
final class ValidationMessageSourceGateTest extends TestCase
{
    #[Test]
    #[DataProvider('provideAMessageThatCannotBeReadIsRefusedCases')]
    public function aMessageThatCannotBeReadIsRefused(string $body): void
    {
        $this->expectException(RuntimeException::class);

        (new ConstraintMessageSource(self::class, self::planted($body)))->sentences();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAMessageThatCannotBeReadIsRefusedCases(): iterable
    {
        yield 'a violation from a variable' => ['$context->buildViolation($message)->addViolation();'];
        yield 'a concatenation' => ["\$context->buildViolation('a ' . 'b')->addViolation();"];
        yield 'a constraint given a call' => ['new Assert\NotBlank(message: \sprintf($a, $b));'];
        yield 'a violation built by hand' => ['new ConstraintViolation($message, null, [], null, null, null);'];
        yield 'a violation added in one call from a variable' => ['$context->addViolation($message);'];
        yield 'a violation of a qualified name with no template' => [
            'new \Symfony\Component\Validator\ConstraintViolation("Said.", null, [], null, null, null);',
        ];
        yield 'a positional message' => ["new Assert\\NotBlank(null, 'Said.');"];
        yield 'a positional constant' => ['new Assert\NotBlank(null, self::SAID);'];
        yield 'an array of options' => ["new Assert\\NotBlank(['message' => 'Said.']);"];
        yield 'a named array of options' => ["new Assert\\NotBlank(options: ['message' => 'Said.']);"];
        yield 'a message set afterwards' => ["\$constraint->message = 'Said.';"];
        yield 'an unknown constant' => ['$context->buildViolation(self::NOWHERE)->addViolation();'];
    }

    #[Test]
    public function aValidatorIsReadWhereItDoesNotHandOnItsConstraint(): void
    {
        $handedOn = self::planted('$this->context->buildViolation($constraint->message)->addViolation();');
        $this->assertSame(
            (new ConstraintMessageSource(EnumTypeValidator::class, self::planted('')))->sentences(),
            (new ConstraintMessageSource(EnumTypeValidator::class, $handedOn))->sentences(),
        );

        $this->expectException(RuntimeException::class);

        $fromAVariable = self::planted('$this->context->buildViolation($message)->addViolation();');
        (new ConstraintMessageSource(EnumTypeValidator::class, $fromAVariable))->sentences();
    }

    #[Test]
    public function aConstraintOnAMethodIsRead(): void
    {
        $planted = new class {
            #[Assert\IsTrue(message: 'Said on a method.')]
            public function isPlanted(): bool
            {
                return true;
            }
        };

        $this->assertContains('Said on a method.', ConstraintMessages::declaredOn($planted::class));
    }

    #[Test]
    public function aDenormalizersRefusalIsRead(): void
    {
        $source = self::planted(
            "throw NotNormalizableValueException::createForUnexpectedDataType('Said.', \$data, [], null, true);",
        );

        $this->assertSame(['Said.'], (new ConstraintMessageSource(self::class, $source))->hints());
    }

    #[Test]
    public function everyMessageASourceWritesIsRead(): void
    {
        $source = self::planted(<<<'BODY'
            $context->buildViolation("It's one.")->addViolation();
            new Assert\All([new Assert\Choice(callback: [1, 2], multipleMessage: 'Two.', max: 3)]);
            new ConstraintViolation(\sprintf('Said of %s.', $a), 'Three.', [], null, null, null);
            new ConstraintViolation(message: 'Said of 3.', messageTemplate: 'Four.');
            new \Symfony\Component\Validator\ConstraintViolation('Said of 4.', 'Five.', [], null, null, null);
            $context->addViolation('Six.');
            new ProblemViolation(message: $hint);
            BODY);

        $messages = (new ConstraintMessageSource(self::class, $source))->sentences();

        $this->assertSame(["It's one.", 'Two.', 'Three.', 'Four.', 'Five.', 'Six.'], \array_values(\array_filter(
            $messages,
            static fn (string $message): bool => \strlen($message) < 12,
        )));
        // The defaults of a constraint built in a body are what it says when nothing replaces them.
        $this->assertContains('The value you selected is not a valid choice.', $messages);
    }

    private static function planted(string $body): string
    {
        return '<?php use Symfony\Component\Validator\Constraints as Assert; class Planted { function a() { '
            . $body . ' } }';
    }
}
