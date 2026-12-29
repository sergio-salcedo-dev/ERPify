<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Names how each `AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, …)` write in a source, or each
 * `$this->x->record(` where `x` is typed as one of {@see RECORDERS}, is serialised with the subject's `identity_user`
 * row, read from the call shapes around it:
 *  - `row-lock` — the write, or a method every call of which, sits inside the argument list of `->whileHeld(` or
 *    `->whileHeldByEmail(`;
 *  - `locking-read` — the write, or every call of the method holding it, sits inside a `->transactional(` argument
 *    list, after a `->…ForUpdate(` call in that same list;
 *  - `creates-subject` — the write, or every call of the method holding it, follows a `User::invite(` or a
 *    `User::register(` in the same method;
 *  - `erasure-pass` — no write at all: the resource is assigned to a variable handed to `->beginForSubject(`,
 *    the target of an anonymising pass over the trail, and that variable reaches no `->log(` in the file;
 *  - `unserialised` — none of these.
 *
 * Lexical, and nothing more: it never asks which row a `ForUpdate` read locks, nor follows a call through a
 * callable, a trait or another file. `erasure-pass` matches the variable by NAME across the file, so a second
 * variable of that name logged in another method reds the pass target too — the conservative direction.
 *
 * @internal test support
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
final class SubjectAuditWriteMechanisms
{
    public const string ROW_LOCK = 'row-lock';

    public const string LOCKING_READ = 'locking-read';

    public const string CREATES_SUBJECT = 'creates-subject';

    public const string ERASURE_PASS = 'erasure-pass';

    public const string UNSERIALISED = 'unserialised';

    /** The collaborators whose `record()` writes such a row for their caller. */
    public const array RECORDERS = ['RecordIdentityAudit', 'RecordGrantedRoles'];

    /**
     * @return list<string> one mechanism per subject write, in source order
     */
    public static function of(string $source): array
    {
        $tokens = new SignificantPhpTokens($source);
        $lockSpans = self::argumentSpans($tokens, ['whileHeld', 'whileHeldByEmail']);
        $recorders = self::propertiesTypedRecorder($tokens);
        $mechanisms = [];

        foreach ($tokens->indices() as $index) {
            if (self::isSubjectWriteAt($tokens, $index) || self::isRecordedThroughAt($tokens, $index, $recorders)) {
                $mechanisms[] = self::mechanismAt($tokens, $index, $lockSpans);
            }
        }

        return $mechanisms;
    }

    /**
     * @param list<array{int, int}> $lockSpans
     */
    private static function mechanismAt(SignificantPhpTokens $tokens, int $site, array $lockSpans): string
    {
        if (self::within($site, $lockSpans)) {
            return self::ROW_LOCK;
        }

        if (self::afterALockingRead($tokens, $site)) {
            return self::LOCKING_READ;
        }

        if (self::isErasurePassTargetAt($tokens, $site)) {
            return self::ERASURE_PASS;
        }

        if (self::afterACreation($tokens, $site)) {
            return self::CREATES_SUBJECT;
        }

        $callers = self::callsOf($tokens, $tokens->enclosingFunctionAt($site));

        $underLock = static fn (int $call): bool => self::within($call, $lockSpans);
        $afterLockingRead = static fn (int $call): bool => self::afterALockingRead($tokens, $call);
        $afterCreation = static fn (int $call): bool => self::afterACreation($tokens, $call);

        return match (true) {
            [] === $callers => self::UNSERIALISED,
            \array_all($callers, $underLock) => self::ROW_LOCK,
            \array_all($callers, $afterLockingRead) => self::LOCKING_READ,
            \array_all($callers, $afterCreation) => self::CREATES_SUBJECT,
            default => self::UNSERIALISED,
        };
    }

    private static function afterALockingRead(SignificantPhpTokens $tokens, int $call): bool
    {
        foreach (self::argumentSpans($tokens, ['transactional']) as [$open, $close]) {
            if ($call <= $open || $call >= $close) {
                continue;
            }

            for ($index = $open; $index < $call; ++$index) {
                if (self::isLockingReadAt($tokens, $index)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function afterACreation(SignificantPhpTokens $tokens, int $call): bool
    {
        for ($index = $tokens->enclosingFunctionAt($call); $index < $call; ++$index) {
            if (self::isCreationAt($tokens, $index)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The argument list of every `->name(` call, as the indices of its opening and closing parenthesis.
     *
     * @param list<string> $names
     *
     * @return list<array{int, int}>
     */
    private static function argumentSpans(SignificantPhpTokens $tokens, array $names): array
    {
        $spans = [];

        foreach ($tokens->indices() as $index) {
            if ($tokens->isMethodCallAt($index) && \in_array($tokens->textAt($index + 1), $names, true)) {
                $spans[] = [$index + 2, $tokens->closingParenthesisOf($index + 2)];
            }
        }

        return $spans;
    }

    /**
     * Every `$this->name(` call of the named function declared at `$declaration`; none when there is none.
     *
     * @return list<int>
     */
    private static function callsOf(SignificantPhpTokens $tokens, int $declaration): array
    {
        if (0 === $declaration) {
            return [];
        }

        $method = $tokens->textAt($declaration + 1);

        return \array_values(\array_filter(
            $tokens->indices(),
            static fn (int $index): bool => '$this' === $tokens->textAt($index - 1)
                && $tokens->isMethodCallAt($index)
                && 0 === \strcasecmp($method, $tokens->textAt($index + 1)),
        ));
    }

    /**
     * `$var = AuditResource::of(…)` where `$var` is the first argument of a `->beginForSubject(` and appears in
     * no `->log(` argument list anywhere in the file.
     */
    private static function isErasurePassTargetAt(SignificantPhpTokens $tokens, int $site): bool
    {
        if ('=' !== $tokens->textAt($site - 1) || T_VARIABLE !== $tokens->idAt($site - 2)) {
            return false;
        }

        $variable = $tokens->textAt($site - 2);

        return self::isPassedToBeginForSubject($tokens, $variable) && !self::reachesALog($tokens, $variable);
    }

    private static function isPassedToBeginForSubject(SignificantPhpTokens $tokens, string $variable): bool
    {
        return \array_any(
            $tokens->indices(),
            static fn (int $index): bool => $tokens->isMethodCallAt($index)
                && 'beginForSubject' === $tokens->textAt($index + 1)
                && $variable === $tokens->textAt($index + 3),
        );
    }

    private static function reachesALog(SignificantPhpTokens $tokens, string $variable): bool
    {
        foreach (self::argumentSpans($tokens, ['log']) as [$open, $close]) {
            for ($index = $open; $index < $close; ++$index) {
                if ($variable === $tokens->textAt($index)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isLockingReadAt(SignificantPhpTokens $tokens, int $index): bool
    {
        return $tokens->isMethodCallAt($index)
            && \str_ends_with(\strtolower($tokens->textAt($index + 1)), 'forupdate');
    }

    private static function isCreationAt(SignificantPhpTokens $tokens, int $index): bool
    {
        return 'User' === $tokens->textAt($index)
            && T_DOUBLE_COLON === $tokens->idAt($index + 1)
            && \in_array(\strtolower($tokens->textAt($index + 2)), ['invite', 'register'], true);
    }

    private static function isSubjectWriteAt(SignificantPhpTokens $tokens, int $index): bool
    {
        return $tokens->namesClassAt($index, 'AuditResource')
            && T_DOUBLE_COLON === $tokens->idAt($index + 1)
            && 0 === \strcasecmp('of', $tokens->textAt($index + 2))
            && '(' === $tokens->textAt($index + 3)
            && $tokens->namesClassAt($index + 4, 'FulfilIdentityErasure')
            && T_DOUBLE_COLON === $tokens->idAt($index + 5)
            && 'SUBJECT_RESOURCE_TYPE' === $tokens->textAt($index + 6);
    }

    /**
     * @return list<string> without their `$`
     */
    private static function propertiesTypedRecorder(SignificantPhpTokens $tokens): array
    {
        $properties = [];

        foreach ($tokens->indices() as $index) {
            $isRecorder = \array_any(
                self::RECORDERS,
                static fn (string $recorder): bool => $tokens->namesClassAt($index, $recorder),
            );

            if ($isRecorder && T_VARIABLE === $tokens->idAt($index + 1)) {
                $properties[] = \substr($tokens->textAt($index + 1), 1);
            }
        }

        return $properties;
    }

    /**
     * @param list<string> $recorders
     */
    private static function isRecordedThroughAt(SignificantPhpTokens $tokens, int $index, array $recorders): bool
    {
        return $tokens->isMethodCallAt($index)
            && 0 === \strcasecmp('record', $tokens->textAt($index + 1))
            && '$this' === $tokens->textAt($index - 3)
            && \in_array($tokens->textAt($index - 1), $recorders, true);
    }

    /**
     * @param list<array{int, int}> $spans
     */
    private static function within(int $index, array $spans): bool
    {
        return \array_any($spans, static fn (array $span): bool => $index > $span[0] && $index < $span[1]);
    }
}
