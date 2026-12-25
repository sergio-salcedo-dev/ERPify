<?php

declare(strict_types=1);

namespace Erpify\Shared\ErrorContract\Application;

/**
 * Wire-shape value object for an RFC 9457 Problem Details body.
 *
 * Owns the deterministic key order (`type`, `title`, `status`, `detail`, `instance`,
 * `correlation-id`, then extension members at the top level) and the camelCase →
 * kebab-case mapping for `correlationId`. Stays framework-free on purpose so it can
 * be constructed and snapshot-tested from anywhere; HTTP wrapping happens upstream.
 */
final readonly class ProblemDetails
{
    /** The extension member that lists what a refused payload got wrong. */
    public const string VIOLATIONS = 'violations';

    /**
     * @param array<string, mixed> $extensions
     */
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
        public ?string $detail,
        public string $instance,
        public string $correlationId,
        public array $extensions = [],
    ) {
    }

    /**
     * The entries of a refused payload, in the order the body lists them. Empty for any other problem.
     *
     * @return list<mixed> {@see ProblemViolation} from every producer; an extension is not typed, so a reader checks
     */
    public function violations(): array
    {
        $violations = $this->extensions[self::VIOLATIONS] ?? [];

        return \is_array($violations) ? \array_values($violations) : [];
    }

    /**
     * The same problem in other words; every machine-readable member is kept.
     *
     * @param list<ProblemViolation> $violations the same entries, reworded; none for a problem that lists none
     */
    public function reworded(string $title, array $violations): self
    {
        return new self(
            type: $this->type,
            title: $title,
            status: $this->status,
            detail: $this->detail,
            instance: $this->instance,
            correlationId: $this->correlationId,
            extensions: \array_key_exists(self::VIOLATIONS, $this->extensions)
                ? \array_replace($this->extensions, [self::VIOLATIONS => $violations])
                : $this->extensions,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $body = [
            'type' => $this->type,
            'title' => $this->title,
            'status' => $this->status,
        ];

        if (null !== $this->detail) {
            $body['detail'] = $this->detail;
        }

        $body['instance'] = $this->instance;
        $body['correlation-id'] = $this->correlationId;

        return $body + $this->extensions;
    }
}
