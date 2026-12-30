<?php

declare(strict_types=1);

namespace Erpify\Shared\Console\Infrastructure;

use SensitiveParameter;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reads the email address of a person from whoever runs a command, without an argument: the process list shows those,
 * and a record of the console may keep them.
 *
 * At a terminal it is asked for and then shown again to be confirmed, because the link goes to whoever reads the
 * address that was typed. It never waits for an answer where there is no terminal, which would hang a deployment.
 */
final class OperatorAddress
{
    /**
     * @param string $consequence what happens to whoever reads the address, said when it is to be confirmed
     * @param string $otherwise   how to give it where there is no terminal
     *
     * @throws InvalidArgumentException when there is no terminal to ask at, or the address was not confirmed
     *
     * @return string|null none when nothing was typed
     */
    public static function typed(
        InputInterface $input,
        SymfonyStyle $io,
        string $question,
        string $consequence,
        string $otherwise,
    ): ?string {
        if (!$input->isInteractive() || (null === self::answers($input) && !\stream_isatty(STDIN))) {
            throw new InvalidArgumentException('There is no terminal to ask for the email. ' . $otherwise);
        }

        $address = self::written($io->ask($question));

        if (null === $address) {
            return null;
        }

        if (!self::isRight($input, $io, \sprintf('Whoever reads %s %s Is it right?', $address, $consequence))) {
            throw new InvalidArgumentException('The email was not confirmed, and nothing was done.');
        }

        return $address;
    }

    /**
     * @throws InvalidArgumentException when the first line holds none
     */
    public static function piped(InputInterface $input): string
    {
        return self::written(\fgets(self::answers($input) ?? STDIN))
            ?? throw new InvalidArgumentException('Standard input held no email.');
    }

    /**
     * A stream handed to the input is one somebody has already written the answers to.
     *
     * @return resource|null
     */
    private static function answers(InputInterface $input)
    {
        return $input instanceof StreamableInputInterface ? $input->getStream() : null;
    }

    private static function written(#[SensitiveParameter] mixed $line): ?string
    {
        $address = \is_string($line) ? \trim($line) : '';

        return '' === $address ? null : $address;
    }

    /** A terminal that closes while it is asked turns the input off, and nobody answered. */
    private static function isRight(InputInterface $input, SymfonyStyle $io, string $question): bool
    {
        $confirmed = $io->confirm($question, false);

        return $input->isInteractive() && $confirmed;
    }
}
