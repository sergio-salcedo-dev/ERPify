<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use ReflectionClass;

/**
 * The value of an argument written as a constant expression: a quoted literal, or a class constant.
 *
 * Every other spelling answers null, and each caller decides what an argument nobody can read means.
 *
 * @internal test support
 */
final class PhpConstantExpression
{
    /**
     * @param class-string $class  resolves `self::` and the names of its namespace
     * @param string       $source the file's own source, whose imports resolve the other names
     */
    public static function valueAt(SignificantPhpTokens $tokens, int $index, string $class, string $source): ?string
    {
        $isLiteral = T_CONSTANT_ENCAPSED_STRING === $tokens->idAt($index);
        $end = $index + ($isLiteral ? 1 : 3);
        $value = $isLiteral
            ? self::unquoted($tokens->textAt($index))
            : self::constantAt($tokens, $index, $class, $source);

        return \is_string($value) && \in_array($tokens->textAt($end), [',', ')'], true) ? $value : null;
    }

    private static function unquoted(string $literal): string
    {
        $content = \substr($literal, 1, -1);

        return "'" === $literal[0]
            ? \strtr($content, ['\\\\' => '\\', "\\'" => "'"])
            : \stripcslashes($content);
    }

    /**
     * @param class-string $class
     */
    private static function constantAt(SignificantPhpTokens $tokens, int $index, string $class, string $source): mixed
    {
        if (T_DOUBLE_COLON !== $tokens->idAt($index + 1)) {
            return null;
        }

        $name = $tokens->textAt($index + 2);

        foreach (self::classesNamed($tokens->textAt($index), $class, $source) as $candidate) {
            $constants = (new ReflectionClass($candidate))->getConstants();

            if (\array_key_exists($name, $constants)) {
                return $constants[$name];
            }
        }

        return null;
    }

    /**
     * The existing classes a name written in the file can stand for, in the order PHP would not contradict: the
     * class itself, a neighbour of its namespace, an import.
     *
     * @param class-string $class
     *
     * @return list<class-string>
     */
    private static function classesNamed(string $name, string $class, string $source): array
    {
        $candidates = ['self' === $name ? $class : \substr($class, 0, (int) \strrpos($class, '\\')) . '\\' . $name];

        foreach (ClassImports::of($source) as $import) {
            if (\str_ends_with($import['name'], '\\' . $name)) {
                $candidates[] = $import['name'];
            }
        }

        return \array_values(\array_filter(
            $candidates,
            static fn (string $candidate): bool => \class_exists($candidate) || \interface_exists($candidate),
        ));
    }
}
