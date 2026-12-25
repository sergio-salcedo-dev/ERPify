<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Infrastructure\Http\ProblemDetailsFactory;
use ReflectionClass;
use RuntimeException;

/**
 * Every Problem Details `type` the application can mint, read from the two places that mint one: the
 * {@see DomainException} subclasses, found by reflection, and {@see ProblemDetailsFactory}.
 *
 * A type is the value of a named `type:` argument. It is read as a quoted literal or as a class constant; any
 * other spelling, a class that declares none, and an override of `type()` are refused rather than skipped, so a
 * type nobody could read is never mistaken for one nobody mints.
 *
 * @internal test support
 */
final class ProblemTypes
{
    /** The factory's maps, whose values are types. */
    private const array FACTORY_MAPS = ['MARKER_DEFAULT_TYPE_MAP', 'HTTP_STATUS_TYPE_MAP'];

    /**
     * @return list<string> sorted, without duplicates
     */
    public static function ofTheApplication(): array
    {
        $types = self::ofTheFactory();

        foreach (self::domainExceptions() as $class) {
            $types = [...$types, ...self::ofDomainException($class, self::sourceOf($class))];
        }

        // An empty type is the marker's default, which the factory's map already contributed.
        $types = \array_values(\array_unique(\array_filter($types, static fn (string $type): bool => '' !== $type)));
        \sort($types);

        return $types;
    }

    /**
     * @return list<class-string<DomainException>>
     */
    public static function domainExceptions(): array
    {
        $classes = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $relative = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1, -\strlen('.php'));
            $class = 'Erpify\\' . \str_replace('/', '\\', $relative);

            if (\is_subclass_of($class, DomainException::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * @param class-string $class  resolves `self::` and the names of the file
     * @param string       $source the class's own source
     *
     * @return non-empty-list<string>
     */
    public static function ofDomainException(string $class, string $source): array
    {
        $tokens = new SignificantPhpTokens($source);
        $types = [];

        foreach ($tokens->indices() as $index) {
            if (T_FUNCTION === $tokens->idAt($index) && 'type' === $tokens->textAt($index + 1)) {
                throw new RuntimeException(\sprintf('%s overrides type(): pass it to the constructor.', $class));
            }

            if (self::isTypeArgumentAt($tokens, $index)) {
                $types[] = self::valueAt($tokens, $index + 2, $class, $source);
            }
        }

        return [] !== $types
            ? $types
            : throw new RuntimeException(\sprintf('%s states no `type:` argument this can read.', $class));
    }

    /**
     * The maps' values and every quoted literal the factory passes, or falls back to, as a `type`.
     *
     * @return list<string>
     */
    private static function ofTheFactory(): array
    {
        $reflection = new ReflectionClass(ProblemDetailsFactory::class);
        $types = [];

        foreach (self::FACTORY_MAPS as $map) {
            foreach ((array) $reflection->getConstant($map) as $type) {
                $types[] = \is_string($type) ? $type : throw new RuntimeException($map . ' holds a non-string type.');
            }
        }

        return [...$types, ...self::literalsPassedOrReturnedIn(self::sourceOf(ProblemDetailsFactory::class))];
    }

    /**
     * @return list<string>
     */
    private static function literalsPassedOrReturnedIn(string $source): array
    {
        $tokens = new SignificantPhpTokens($source);
        $literals = [];

        foreach ($tokens->indices() as $index) {
            if (T_RETURN === $tokens->idAt($index) && T_CONSTANT_ENCAPSED_STRING === $tokens->idAt($index + 1)) {
                $literals[] = \trim($tokens->textAt($index + 1), '\'"');
            }

            if (!self::isTypeArgumentAt($tokens, $index)) {
                continue;
            }

            for ($at = $index + 2; !\in_array($tokens->textAt($at), [',', ''], true); ++$at) {
                if (T_CONSTANT_ENCAPSED_STRING === $tokens->idAt($at)) {
                    $literals[] = \trim($tokens->textAt($at), '\'"');
                }
            }
        }

        return $literals;
    }

    private static function isTypeArgumentAt(SignificantPhpTokens $tokens, int $index): bool
    {
        return T_STRING === $tokens->idAt($index)
            && 'type' === $tokens->textAt($index)
            && ':' === $tokens->textAt($index + 1)
            && \in_array($tokens->textAt($index - 1), ['(', ','], true);
    }

    /**
     * @param class-string $class
     */
    private static function valueAt(SignificantPhpTokens $tokens, int $index, string $class, string $source): string
    {
        $isLiteral = T_CONSTANT_ENCAPSED_STRING === $tokens->idAt($index);
        $end = $index + ($isLiteral ? 1 : 3);
        $value = $isLiteral
            ? \trim($tokens->textAt($index), '\'"')
            : self::constantAt($tokens, $index, $class, $source);

        return \is_string($value) && \in_array($tokens->textAt($end), [',', ')'], true)
            ? $value
            : throw new RuntimeException(\sprintf(
                '%s passes a `type:` that is neither a quoted literal nor a class constant.',
                $class,
            ));
    }

    /**
     * @param class-string $class
     */
    private static function constantAt(SignificantPhpTokens $tokens, int $index, string $class, string $source): mixed
    {
        if (T_DOUBLE_COLON !== $tokens->idAt($index + 1)) {
            return null;
        }

        $owner = $tokens->textAt($index);
        $namespace = \substr($class, 0, (int) \strrpos($class, '\\'));
        $candidates = ['self' === $owner ? $class : $namespace . '\\' . $owner];

        foreach (ClassImports::of($source) as $import) {
            if (\str_ends_with($import['name'], '\\' . $owner)) {
                $candidates[] = $import['name'];
            }
        }

        foreach ($candidates as $candidate) {
            $constant = $candidate . '::' . $tokens->textAt($index + 2);

            if (\defined($constant)) {
                return \constant($constant);
            }
        }

        return null;
    }

    /**
     * @param class-string $class
     */
    private static function sourceOf(string $class): string
    {
        return (string) \file_get_contents((string) (new ReflectionClass($class))->getFileName());
    }
}
