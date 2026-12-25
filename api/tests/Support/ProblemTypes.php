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

    /** The factory's method whose returns are types. */
    private const string FACTORY_RESOLVER = 'resolveDomainType';

    /** What the factory hands on as a type without minting one, spelled exactly. */
    private const array FACTORY_PASSED_ON = [
        '$type',
        '$explicitType',
        '$base->type',
        '$problemDetails->type',
        '$this->resolveDomainType($throwable->type(),$firstMarker)',
    ];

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
     * The types a factory passes, or its resolver returns, as a constant expression.
     *
     * @param class-string $class  resolves `self::`
     * @param string       $source the class's own source
     *
     * @return list<string>
     */
    public static function ofFactory(string $class, string $source): array
    {
        $tokens = new SignificantPhpTokens($source);
        $types = [];
        $function = '';

        foreach ($tokens->indices() as $index) {
            if (T_FUNCTION === $tokens->idAt($index) && T_STRING === $tokens->idAt($index + 1)) {
                $function = $tokens->textAt($index + 1);
            }

            $start = match (true) {
                self::isTypeArgumentAt($tokens, $index) => $index + 2,
                T_RETURN === $tokens->idAt($index) && self::FACTORY_RESOLVER === $function => $index + 1,
                default => null,
            };

            if (null === $start) {
                continue;
            }

            $type = self::factoryTypeOf(self::expressionAt($tokens, $start), $class, $source);

            if (null !== $type) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * The maps' values and every type the factory writes itself.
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

        return [
            ...$types,
            ...self::ofFactory(ProblemDetailsFactory::class, self::sourceOf(ProblemDetailsFactory::class)),
        ];
    }

    /**
     * The type an expression adds, or null when it passes on one that is read elsewhere: a map of types, or one of
     * the values {@see self::FACTORY_PASSED_ON} names.
     *
     * @param class-string $class
     */
    private static function factoryTypeOf(string $expression, string $class, string $source): ?string
    {
        $map = 'self::(?:' . \implode('|', self::FACTORY_MAPS) . ')\[[^\]]+\]';

        if (
            \in_array($expression, self::FACTORY_PASSED_ON, true)
            || 1 === \preg_match('/^' . $map . '$/', $expression)
        ) {
            return null;
        }

        if (1 === \preg_match('/^' . $map . "\\?\\?'([^']+)'$/", $expression, $fallback)) {
            return $fallback[1];
        }

        return self::valueAt(new SignificantPhpTokens('<?php f(' . $expression . ')'), 3, $class, $source);
    }

    /**
     * The source of the expression at `$start`, without spaces, up to the `,`, `;` or bracket that ends it.
     */
    private static function expressionAt(SignificantPhpTokens $tokens, int $start): string
    {
        $depth = 0;
        $expression = '';

        for ($index = $start; '' !== $tokens->textAt($index); ++$index) {
            $text = $tokens->textAt($index);

            if (0 === $depth && \in_array($text, [',', ';', ')'], true)) {
                break;
            }

            $depth += match ($text) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            $expression .= $text;
        }

        return $expression;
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
            $constants = \class_exists($candidate) || \interface_exists($candidate)
                ? (new ReflectionClass($candidate))->getConstants()
                : [];

            $name = $tokens->textAt($index + 2);

            if (\array_key_exists($name, $constants)) {
                return $constants[$name];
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
