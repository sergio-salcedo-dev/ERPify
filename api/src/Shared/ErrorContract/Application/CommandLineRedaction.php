<?php

declare(strict_types=1);

namespace Erpify\Shared\ErrorContract\Application;

use SensitiveParameter;

/**
 * Reduces a console command line to the command NAME, for every sink that is handed one: the Monolog record and the
 * Sentry event.
 *
 * What follows the name is the operator's, and it holds whatever they typed: a person's id, an address, a password.
 * The structure decides and not a list of sensitive commands, so a value nobody anticipated is covered by having been
 * an argument at all.
 */
enum CommandLineRedaction
{
    /**
     * Sentinel and not strip: an argv reduced to its command name is indistinguishable from a command that genuinely
     * took no arguments, and those are different facts. The token is what keeps "arguments were here" readable.
     */
    public const string SENTINEL = 'REDACTED';

    /**
     * Unicode-aware, and the `u` modifier is the whole point. `\s` on its own is the BYTE class
     * `[ \t\n\r\f\v]`, so an argv separated by a non-breaking space (U+00A0), a figure space (U+2007) or an
     * ideographic space (U+3000) parsed as ONE token and was returned verbatim — measured, with a person's id
     * riding in it. `\p{Z}` is the separator category those three belong to.
     */
    private const string SEPARATOR = '/[\s\p{Z}]+/u';

    /**
     * What a Symfony command name may look like here: lowercase colon-separated segments, hyphens and
     * underscores inside a segment. Anything else is operator input wearing the first token's position.
     *
     * A value glued to the name using only characters this pattern admits — a bare uuid after a `-` or a `:` —
     * is indistinguishable from a longer command name by shape, and survives. It cannot carry an address (`@`
     * and `.` are refused) or a password with any symbol in it.
     *
     * In single quotes too, which is how `ArgvInput::__toString()` writes any name that holds a colon.
     */
    private const string COMMAND_NAME = "/^('?)([a-z][a-z0-9_-]*(?::[a-z0-9][a-z0-9_-]*)*)\\1$/";

    /**
     * Splitting on whitespace is safe DESPITE `ArgvInput::__toString()` quoting a token that holds a space
     * (`escapeToken` wraps anything outside `[\w-]` in single quotes): a mis-split can only ever produce MORE
     * fragments after the name, and every one of them is discarded. The split is used to find the boundary,
     * never to interpret what is past it.
     */
    public static function apply(#[SensitiveParameter] string $commandLine): string
    {
        $tokens = \preg_split(self::SEPARATOR, \trim($commandLine), -1, PREG_SPLIT_NO_EMPTY);
        $name = self::commandNameIn($tokens);

        if (false === $tokens || null === $name) {
            return self::SENTINEL;
        }

        // Nothing followed the name, so there is nothing to stand in for. Appending the sentinel here would
        // assert that arguments were hidden when none were passed.
        return 1 === \count($tokens) ? $name : $name . ' ' . self::SENTINEL;
    }

    /**
     * The first token, when it is a command name this rule can vouch for — the one thing it keeps. Every way
     * of answering null is redacted whole, which is the direction that fails safe:
     *
     *   - `false` is invalid UTF-8 under the `u` modifier, a value nothing here can read — the same verdict
     *     as any other unreadable carrier.
     *   - A leading option (`--env prod …`, `-vvv …`) means the name cannot be located without the command's
     *     input definition. {@see COMMAND_NAME} refuses it by its first character.
     *   - A single token that merely starts like a name: `identity:gdpr:erase-subject=<uuid>` and
     *     `organization:administrator:create:alice@example.test` are each ONE token — the shape an operator
     *     produces by typing the separator wrong, and the shape `Application::run()` hands to
     *     `ConsoleErrorEvent` on `CommandNotFoundException`, where no command bound and the whole token is
     *     operator input. The shape check is what keeps either from being returned verbatim at CRITICAL.
     *
     * @param false|list<string> $tokens
     */
    private static function commandNameIn(array|false $tokens): ?string
    {
        return 1 === \preg_match(self::COMMAND_NAME, $tokens[0] ?? '', $match) ? $match[2] : null;
    }
}
