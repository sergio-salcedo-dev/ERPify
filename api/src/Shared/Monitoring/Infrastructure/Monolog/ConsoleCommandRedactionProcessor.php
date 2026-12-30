<?php

declare(strict_types=1);

namespace Erpify\Shared\Monitoring\Infrastructure\Monolog;

use Erpify\Shared\ErrorContract\Application\CommandLineRedaction;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Override;
use Stringable;

/**
 * Reduces the console `command` context key — a failing process's full argv — to the command NAME, whoever
 * wrote the record.
 *
 * Symfony's console `ErrorListener` logs that argv on two paths, both measured against the installed
 * `symfony/console`: `:46` writes `['exception' => …, 'command' => $inputString, 'message' => …]` at CRITICAL
 * on a `ConsoleErrorEvent`, and `:67` writes the same string at DEBUG on ANY non-zero exit
 * (`ConsoleTerminateEvent`). The second is the wider path — it needs no exception at all — and the first is
 * the worse one: prod's `fingers_crossed` handler carries the `console` channel (it excludes only
 * `deprecation` and `observability`) and CRITICAL is above its `action_level: error`, so that record does not
 * merely sit in the buffer, it FLUSHES it to `php://stderr`.
 *
 * **Which invocations actually reach the CRITICAL path is narrower than "a command that fails" — and the
 * bound cannot be stated as a roster.** A command whose `execute()` catches `Throwable` and returns
 * `Command::FAILURE` reaches only `:67` at DEBUG; anything that escapes `execute()` reaches `:46` at
 * CRITICAL. That is a property of each call path, not of a command, and it is not stable per command: a
 * single collaborator invoked outside the `try` — a repository read taken before the guards, say — puts a
 * command that visibly catches `Throwable` back on the CRITICAL path. Any roster of "the safe commands" is
 * therefore a claim about code nobody re-reads when that code moves, which is the shape this class's own
 * "by structure, never by enumeration" argument refuses one paragraph down. The roster kept for the record
 * lives in `PRODUCTION_SECURITY_CHECKLIST.md` §7, where it is explicitly non-normative; nothing here depends
 * on it, and the redaction below is what holds regardless. A DEBUG record buffers without activating, and
 * `FingersCrossedHandler::flushBuffer()` DISCARDS the buffer when no `passthru_level` is configured, which is
 * this deployment. The producer of `:46` that needs no defect at all is an invocation the console cannot
 * BIND — an unknown option, a wrong arity, a mistyped command name — because that raises before the
 * command's own `try` exists to be entered. Its argv is the operator's, and it carries whatever they typed:
 * `identity:gdpr:erase-subject <uuid> --typo` puts a person's identifier into the record of the erasure the
 * command exists to perform, and `organization:administrator:create <email> <password> --typo` puts a
 * password IN CLEAR beside the address it belongs to. The DEBUG path is the second producer and needs no
 * error at all — it reaches the sink whenever something else in the same process activates the buffer.
 *
 * A processor rather than a fix at the listener, for the same reason its two siblings are one: the emitter
 * lives in `vendor/`, where a sweep of `api/src` cannot see it and a patch cannot reach it. Logger-scoped, so
 * it runs ahead of the buffer AND ahead of the handler-scoped `PsrLogMessageProcessor` that interpolates
 * `{command}` into the MESSAGE — which is what makes this the one carrier of the three whose message vector
 * closes with it. {@see PersonDataRedactionProcessor} names that interpolation as the live message-side leak
 * it cannot reach; this class is what reaches it.
 *
 * **By STRUCTURE, never by enumeration, and that is the whole design.** The discarded alternative was a list
 * of sensitive command names whose arguments get redacted while the rest pass intact. It reads as the
 * higher-fidelity option and it is the shape that has already failed twice here: Caddy's access-log `query`
 * filter matched parameter NAMES and let nine spellings of a value through, and the same class of defect is
 * what #389/#803 closed. An enumeration is a floor on accidents and never a ceiling on intent — the command
 * added next is in clear by default, and nothing reds. Keeping the name and dropping everything after it is
 * the same line Caddy's filter now draws at the `?`: the structure decides, so a value nobody anticipated is
 * covered by having been an argument at all.
 *
 * **What the operator keeps** is the only diagnostic this line actually carries — WHICH command failed. The
 * exit code, the exception, and the throwable's own message are untouched siblings, so a flushed buffer still
 * reads. What is spent is argv: an operator can no longer tell from this log which subject
 * `identity:gdpr:erase-subject` was run against. That is deliberate, and `audit_log` is where that question
 * belongs — it carries actor and resource ids and, unlike this sink, HAS an owner of erasure.
 *
 * **The degradation is real and is not hidden.** An invocation LEADING with a global option
 * (`bin/console -v <command>`, `--env=prod <command>`) loses the name too, because locating it past an
 * option would take the command's own input definition — whether `-e` consumes the next token or not — which
 * a processor does not have and must not guess. Measured over this repository, the shape IS invoked, once:
 * `api/frankenphp/docker-entrypoint.sh` runs `php bin/console -V`, the first console call the prod container
 * makes. (`make sf` and both compose `command:` arrays spell `bin/console <command>` first, and
 * `make/php-quality.mk`'s `cache:clear --env=prod` puts its option after the name.) That invocation carries
 * no argument at all, so what the degradation costs there is the string `-V` — and it fails toward a redacted
 * line rather than a leaked one, which is the direction to fail in.
 *
 * **What a green does not cover.** The `message` sibling key, which holds `$throwable->getMessage()` — a
 * throwable composed from a person datum reaches this sink through it, undefended here by construction and
 * by the same argument {@see PersonDataRedactionProcessor} records for `exception`. Nor the ARGV ITSELF
 * outside Monolog: the process list is the other reader of a command line, and no processor can reach it, so
 * a password passed positionally is disclosed to every local process regardless of this class. That residual
 * is recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §7 and is why
 * `organization:administrator:create` keeps its hidden prompt and says so in its own argument description.
 * And the one spelling {@see CommandLineRedaction} still admits: a value glued to the command name using only
 * the characters a command name may contain.
 */
final readonly class ConsoleCommandRedactionProcessor implements ProcessorInterface
{
    /**
     * The key Symfony's console `ErrorListener` writes on both of its paths. Anything else adopting the
     * convention is covered by having done so.
     */
    private const string FIELD = 'command';

    #[Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        $command = $record->context[self::FIELD] ?? null;

        // Accepted as `Stringable` for the same reason the sibling accepts a `UriInterface`: the formatter
        // stringifies it downstream of every processor, so refusing a non-string here would cover the emitter
        // we measured and let the next one through intact.
        if ($command instanceof Stringable) {
            $command = (string) $command;
        }

        // Fails CLOSED on a value of any other type, which is the direction the sibling argues for and this
        // class originally got wrong: `context['command'] = ['identity:gdpr:erase-subject', '<uuid>']` was
        // returned untouched and `JsonFormatter` emitted the array verbatim. A carrier this rule cannot read
        // is a carrier it cannot vouch for. Only a genuinely absent or empty one is left alone.
        if (null === $command || '' === $command) {
            return $record;
        }

        $redacted = \is_string($command) ? CommandLineRedaction::apply($command) : CommandLineRedaction::SENTINEL;

        // A value the rule leaves as it is — a bare command name — keeps the record it arrived in, unrebuilt.
        if ($redacted === $command) {
            return $record;
        }

        // Assigned rather than spread: `[...$context]` renumbers integer keys, which would detach a `{5}`
        // placeholder the message processor resolves downstream from the value it names.
        $context = $record->context;
        $context[self::FIELD] = $redacted;

        return $record->with(context: $context);
    }
}
