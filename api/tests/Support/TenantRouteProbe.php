<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use RuntimeException;
use Stringable;

/**
 * One probe clause of `api/.tenant-isolation-policy`, whose header states the grammar.
 *
 * @internal test support
 */
final readonly class TenantRouteProbe implements Stringable
{
    /** A row of another organization named in the path. */
    public const string PATH = 'path';

    /** A path parameter that names no row, and the value it is sent with. */
    public const string FIXED = 'fixed';

    /** A row of another organization named in the payload. */
    public const string BODY = 'body';

    /** A row of another organization named by a parameter of the query string. */
    public const string QUERY = 'query';

    /** A row of another organization named by a filter of a list. */
    public const string FILTER = 'filter';

    /** Every sort and every page of a list. */
    public const string COLLECTION = 'collection';

    /** How many rows the list says it has. */
    public const string COUNT = 'count';

    /** The place in the list that a page hands out. */
    public const string CURSOR = 'cursor';

    /** A unique value another organization already holds. */
    public const string ACCEPTS = 'accepts';

    /** An assertion of the harness, for a route with neither an id nor a list. */
    public const string METHOD = 'method';

    /** The resource of a path parameter that may only name the caller. */
    public const string CALLER = 'self';

    /** What a route answers about an id that does not exist, unless its clause says otherwise. */
    public const int NOT_FOUND = 404;

    /** The kinds that name a row by id, and so can name another organization's. */
    private const array NAMES_A_ROW = [self::PATH, self::BODY, self::QUERY];

    private const string GRAMMAR = '/^(?:'
        . '(?<named>path|fixed|body|query|filter|accepts) (?<field>\w+)=(?<values>\w+(?:,\w+)*)'
        . '(?: answers (?<status>[24]\d\d))?'
        . '(?: files (?<unowned>\w+) of nobody)?'
        . '|(?<collection>collection) (?<resources>\w+(?:,\w+)*) by (?<sorts>\w+(?:,\w+)*)'
        . '|(?<bare>count|cursor)'
        . '|(?<method>method) (?<name>\w+)'
        . ')(?: until (?<owed>mt-\d+))?$/';

    /**
     * @param string       $subject   the parameter, the payload property or the assertion; empty for a collection
     * @param list<string> $resources the rows named there, or a collection must show; a `fixed` value
     * @param list<string> $sorts     every sort a collection accepts
     * @param string|null  $unowned   the table where its owner's request files a row that no organization owns
     * @param string|null  $owedTo    the story that has yet to make the probe pass
     */
    private function __construct(
        public string $kind,
        public string $subject,
        public array $resources,
        public int $refusal,
        public array $sorts,
        public ?string $unowned,
        public ?string $owedTo,
        private string $clause,
    ) {
    }

    public function __toString(): string
    {
        return $this->clause;
    }

    public static function parse(string $clause): self
    {
        if (1 !== \preg_match(self::GRAMMAR, $clause, $fields, PREG_UNMATCHED_AS_NULL)) {
            throw new RuntimeException(\sprintf('"%s" is not a probe clause.', $clause));
        }

        $kind = $fields['named'] ?? $fields['collection'] ?? $fields['bare'] ?? self::METHOD;
        $status = $fields['status'] ?? null;

        self::ensureStatusIsRead($clause, $kind, $status);

        $probe = new self(
            $kind,
            $fields['field'] ?? $fields['name'] ?? '',
            self::listed($fields['values'] ?? $fields['resources'] ?? null),
            null === $status ? self::NOT_FOUND : (int) $status,
            self::listed($fields['sorts'] ?? null),
            $fields['unowned'] ?? null,
            $fields['owed'] ?? null,
            $clause,
        );

        if (\count($probe->resources) > 1 && \in_array($kind, [self::FIXED, self::ACCEPTS], true)) {
            throw new RuntimeException(\sprintf('"%s": a `%s` clause takes one value.', $clause, $kind));
        }

        if (null !== $probe->unowned && self::PATH !== $kind) {
            throw new RuntimeException(\sprintf('"%s": only a `path` clause files a row of nobody.', $clause));
        }

        return $probe;
    }

    /**
     * What the owner's own request names, and the only value of a `fixed` clause.
     */
    public function resource(): string
    {
        return $this->resources[0] ?? '';
    }

    public function isOwed(): bool
    {
        return null !== $this->owedTo;
    }

    /**
     * A clause judged over the walk of the collection before it.
     */
    public function continuesACollection(): bool
    {
        return \in_array($this->kind, [self::COUNT, self::CURSOR], true);
    }

    private static function ensureStatusIsRead(string $clause, string $kind, ?string $status): void
    {
        if (null === $status) {
            return;
        }

        // Only an answer about an id has a status to declare; on any other kind it would be read by nobody.
        if (!\in_array($kind, self::NAMES_A_ROW, true)) {
            throw new RuntimeException(\sprintf('"%s": a `%s` clause declares no answer.', $clause, $kind));
        }

        // A list with a foreign id for a parameter may be empty; a path or a payload that names nothing is refused.
        if (self::QUERY !== $kind && '4' !== $status[0]) {
            throw new RuntimeException(\sprintf('"%s": an id that names nothing is refused.', $clause));
        }
    }

    /**
     * @return list<string>
     */
    private static function listed(?string $names): array
    {
        return null === $names ? [] : \explode(',', $names);
    }
}
