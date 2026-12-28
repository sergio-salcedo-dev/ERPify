<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * The names under which one source refers to the entities of tenant-owned tables: imported plainly, in a group or
 * under an alias, written in full, or used from their own namespace.
 *
 * @internal test support
 */
final readonly class OwnedEntityNames
{
    /** @var array<string, string> the class by the name the source uses for it */
    private array $local;

    /**
     * @param array<string, string> $entities the table of each entity, by class name
     */
    public function __construct(string $source, private array $entities)
    {
        $code = PhpSource::withoutComments($source);
        $imported = \array_column(ClassImports::of($source), 'name');
        $namespace = 1 === \preg_match('/^\s*namespace\s+([\w\\\]+)\s*;/m', $code, $match) ? $match[1] : '';
        $local = [];

        foreach (\array_keys($entities) as $entity) {
            $separator = (int) \strrpos($entity, '\\');
            $short = \substr($entity, $separator + 1);

            if (\in_array($entity, $imported, true) || \substr($entity, 0, $separator) === $namespace) {
                $local[$short] = $entity;
                \preg_match_all('/\b' . $short . '\s+as\s+(\w+)/i', $code, $aliases);
                $local += \array_fill_keys($aliases[1] ?? [], $entity);
            }
        }

        $this->local = $local;
    }

    /** The table of the entity whose `::class`, or whose full name in a string, is at `$index`. */
    public function at(SignificantPhpTokens $tokens, int $index): ?string
    {
        $text = $tokens->textAt($index);

        if (T_DOUBLE_COLON === $tokens->idAt($index + 1) && T_CLASS === $tokens->idAt($index + 2)) {
            return $this->entities[$this->local[$text] ?? $this->writtenOut($text)] ?? null;
        }

        if (T_CONSTANT_ENCAPSED_STRING !== $tokens->idAt($index)) {
            return null;
        }

        foreach ($this->entities as $entity => $table) {
            if (1 === \preg_match('/' . \preg_quote($entity, '/') . '\b/', \str_replace('\\\\', '\\', $text))) {
                return $table;
            }
        }

        return null;
    }

    public function anywhere(SignificantPhpTokens $tokens): ?string
    {
        foreach ($tokens->indices() as $index) {
            $table = $this->at($tokens, $index);

            if (null !== $table) {
                return $table;
            }
        }

        return null;
    }

    /** A qualified name is matched by its last segment, so a partly imported namespace is not a way round. */
    private function writtenOut(string $name): string
    {
        $separator = \strrpos($name, '\\');

        if (false === $separator) {
            return '';
        }

        $tail = \substr($name, $separator);

        return \array_find(
            \array_keys($this->entities),
            static fn (string $entity): bool => \str_ends_with($entity, $tail),
        ) ?? '';
    }
}
