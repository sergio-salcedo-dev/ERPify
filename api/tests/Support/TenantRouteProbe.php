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

    /** Every sort and every page of a list. */
    public const string COLLECTION = 'collection';

    /** A unique value another organization already holds. */
    public const string ACCEPTS = 'accepts';

    /** An assertion of the harness, for a route with neither an id nor a list. */
    public const string METHOD = 'method';

    /** The resource of a path parameter that may only name the caller. */
    public const string CALLER = 'self';

    /** What a route answers about an id that does not exist, unless its clause says otherwise. */
    public const int NOT_FOUND = 404;

    private const string GRAMMAR = '/^(?:'
        . '(?<named>path|fixed|body|accepts) (?<field>\w+)=(?<value>\S+)(?: answers (?<status>4\d\d))?'
        . '|(?<collection>collection) (?<resources>\w+(?:,\w+)*) by (?<sorts>\w+(?:,\w+)*)'
        . '|(?<method>method) (?<name>\w+)'
        . ')$/';

    /**
     * @param string       $subject the parameter, the payload property or the assertion; empty for a collection
     * @param string       $value   the resource sent there, or a `fixed` value; empty when the kind takes none
     * @param list<string> $shows   the resources a collection must show its owner
     * @param list<string> $sorts   every sort a collection accepts
     */
    private function __construct(
        public string $kind,
        public string $subject,
        public string $value,
        public int $refusal,
        public array $shows,
        public array $sorts,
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

        $status = $fields['status'] ?? null;

        // Only a refusal about an id has a status to declare; on any other kind it would be read by nobody.
        if (null !== $status && self::PATH !== $fields['named']) {
            throw new RuntimeException(\sprintf('"%s": only a `path` clause declares an answer.', $clause));
        }

        return new self(
            $fields['named'] ?? $fields['collection'] ?? self::METHOD,
            $fields['field'] ?? $fields['name'] ?? '',
            $fields['value'] ?? '',
            null === $status ? self::NOT_FOUND : (int) $status,
            self::listed($fields['resources'] ?? null),
            self::listed($fields['sorts'] ?? null),
            $clause,
        );
    }

    /**
     * @return list<string>
     */
    private static function listed(?string $names): array
    {
        return null === $names ? [] : \explode(',', $names);
    }
}
