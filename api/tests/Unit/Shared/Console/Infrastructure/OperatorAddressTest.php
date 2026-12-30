<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Console\Infrastructure;

use Erpify\Shared\Console\Infrastructure\OperatorAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[CoversClass(OperatorAddress::class)]
final class OperatorAddressTest extends TestCase
{
    private const string ADDRESS = 'someone@erpify.test';

    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
    }

    #[Test]
    public function whatWasTypedIsShownAgainAndTakenOnceConfirmed(): void
    {
        $this->assertSame(self::ADDRESS, $this->typed('  ' . self::ADDRESS . " \nyes\n"));
        $this->assertStringContainsString(
            'Whoever reads ' . self::ADDRESS . ' runs the place. Is it right?',
            $this->output->fetch(),
        );
    }

    #[DataProvider('provideAnAddressNobodyConfirmedIsRefusedCases')]
    #[Test]
    public function anAddressNobodyConfirmedIsRefused(string $answers): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The email was not confirmed, and nothing was done.');

        $this->typed($answers);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnAddressNobodyConfirmedIsRefusedCases(): iterable
    {
        yield 'no' => [self::ADDRESS . "\nno\n"];
        yield 'only enter' => [self::ADDRESS . "\n\n"];
        yield 'the terminal closed' => [self::ADDRESS . "\n"];
    }

    #[Test]
    public function nothingTypedIsNoAddressAndIsNotAskedAbout(): void
    {
        $this->assertNull($this->typed("\n"));
        $this->assertStringNotContainsString('Is it right?', $this->output->fetch());
    }

    #[Test]
    public function withNobodyToAskItSaysHowToGiveIt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('There is no terminal to ask for the email. Pipe it in.');

        $input = $this->input(self::ADDRESS . "\nyes\n");
        $input->setInteractive(false);

        $this->typedOn($input);
    }

    #[Test]
    public function theFirstLinePipedInIsTheAddress(): void
    {
        $this->assertSame(
            self::ADDRESS,
            OperatorAddress::piped($this->input(' ' . self::ADDRESS . "\nanother@erpify.test\n")),
        );
    }

    #[DataProvider('provideAFirstLineThatHoldsNothingIsRefusedCases')]
    #[Test]
    public function aFirstLineThatHoldsNothingIsRefused(string $piped): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Standard input held no email.');

        OperatorAddress::piped($this->input($piped));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAFirstLineThatHoldsNothingIsRefusedCases(): iterable
    {
        yield 'nothing at all' => [''];
        yield 'spaces' => ["  \n"];
        yield 'an empty line before it' => ["\n" . self::ADDRESS . "\n"];
    }

    private function typed(string $answers): ?string
    {
        return $this->typedOn($this->input($answers));
    }

    private function typedOn(ArrayInput $input): ?string
    {
        return OperatorAddress::typed(
            $input,
            new SymfonyStyle($input, $this->output),
            'The email',
            'runs the place.',
            'Pipe it in.',
        );
    }

    private function input(string $content): ArrayInput
    {
        $stream = \fopen('php://memory', 'r+');
        \assert(\is_resource($stream));
        \fwrite($stream, $content);
        \rewind($stream);

        $input = new ArrayInput([]);
        $input->setStream($stream);

        return $input;
    }
}
