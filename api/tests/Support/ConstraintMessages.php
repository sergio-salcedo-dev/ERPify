<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\ErrorContract\Infrastructure\Http\ViolationProjection;
use ReflectionClass;
use ReflectionClassConstant;
use RuntimeException;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Every sentence a validation failure of this application can be written from, before its placeholders are filled.
 *
 * Four places state one: a constraint declared as an attribute, read by reflection with its defaults resolved; a
 * constraint built in a method body; a violation built by hand; and the framework's argument resolver, for a payload
 * that does not fit its class. In the two read as source, a sentence is a quoted literal or a class constant, and
 * any other spelling is refused rather than skipped.
 *
 * @internal test support
 */
final class ConstraintMessages
{
    /** What is handed on as a message without stating one, spelled exactly: it was read where it was stated. */
    private const array PASSED_ON = ['$violation->getMessage()', '$violation->getMessageTemplate()'];

    /** The one callee whose `message` is a sentence already written, not one it is written from. */
    private const string ENTRY = 'ProblemViolation';

    /**
     * @return list<string> sorted, without duplicates
     */
    public static function ofTheApplication(): array
    {
        $messages = [...self::ofTheArgumentResolver()];

        foreach (self::classes() as $class => $file) {
            $messages = [
                ...$messages,
                ...\array_values(self::declaredOn($class)),
                ...self::writtenIn($class, (string) \file_get_contents($file)),
            ];
        }

        $messages = \array_values(\array_unique($messages));
        \sort($messages);

        return $messages;
    }

    /**
     * @return array<class-string, string> the file of every class under `src`
     */
    public static function classes(): array
    {
        $classes = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $relative = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1, -\strlen('.php'));
            $class = 'Erpify\\' . \str_replace('/', '\\', $relative);

            if (\class_exists($class)) {
                $classes[$class] = $file->getPathname();
            }
        }

        return $classes;
    }

    /**
     * Every message-bearing option of every constraint declared on the class itself or on one of its properties. The
     * class level is not optional: `#[UniqueEntity]` sits there.
     *
     * @param class-string $class
     *
     * @return array<string, string> by where it is declared
     */
    public static function declaredOn(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $sites = [['(class)', $reflection->getAttributes()]];

        foreach ($reflection->getProperties() as $reflectionProperty) {
            $sites[] = ['$' . $reflectionProperty->getName(), $reflectionProperty->getAttributes()];
        }

        $messages = [];

        foreach ($sites as [$site, $attributes]) {
            foreach ($attributes as $attribute) {
                if (!\is_subclass_of($attribute->getName(), Constraint::class)) {
                    continue;
                }

                foreach (self::messageOptionsOf(\get_object_vars($attribute->newInstance())) as $option => $message) {
                    $messages[\sprintf('%s::%s %s::$%s', $class, $site, $attribute->getName(), $option)] = $message;
                }
            }
        }

        return $messages;
    }

    /**
     * The sentences a class's source writes: the first argument of `buildViolation()`, the arguments of a violation
     * built by hand, every `…message:` argument given to a constraint, and the defaults of a constraint built in a
     * body. A validator hands on what its constraint states, so its constraint's sentences are read instead.
     *
     * @param class-string $class  resolves `self::` and the names of the file
     * @param string       $source the class's own source
     *
     * @return list<string>
     */
    public static function writtenIn(string $class, string $source): array
    {
        if (!\str_contains($source, 'Symfony\Component\Validator\\')) {
            return [];
        }

        $isValidator = \is_subclass_of($class, ConstraintValidator::class);
        $messages = $isValidator ? self::statedByTheConstraintOf($class) : [];
        $tokens = new SignificantPhpTokens($source);

        foreach ($tokens->indices() as $index) {
            $start = self::messageStartAt($tokens, $index);

            if (null === $start || ($isValidator && T_VARIABLE === $tokens->idAt($start))) {
                $messages = [...$messages, ...self::defaultsOfTheConstraintBuiltAt($tokens, $index)];

                continue;
            }

            if (!self::isPassedOnAt($tokens, $start)) {
                $messages[] = PhpConstantExpression::valueAt($tokens, $start, $class, $source)
                    ?? throw new RuntimeException(\sprintf(
                        '%s writes a validation message that is neither a quoted literal nor a class constant.',
                        $class,
                    ));
            }
        }

        return $messages;
    }

    /**
     * @return non-empty-list<string>
     */
    public static function ofTheArgumentResolver(): array
    {
        $source = (string) \file_get_contents(
            (string) (new ReflectionClass(RequestPayloadValueResolver::class))->getFileName(),
        );
        $opening = (new ReflectionClassConstant(ViolationProjection::class, 'ENUM_HINT_OPENING'))->getValue();

        if (\preg_match_all('/\$template = \'([^\']+)\';/', $source, $templates) < 1 || !\is_string($opening)) {
            throw new RuntimeException('The argument resolver states no template this can read.');
        }

        return [...$templates[1], $opening . '{{ choices }}'];
    }

    /**
     * Where the message begins, when `$index` opens an argument that is one.
     */
    private static function messageStartAt(SignificantPhpTokens $tokens, int $index): ?int
    {
        $isNamedArgument = T_STRING === $tokens->idAt($index)
            && 1 === \preg_match('/message(?:Template)?$/i', $tokens->textAt($index))
            && ':' === $tokens->textAt($index + 1)
            && \in_array($tokens->textAt($index - 1), ['(', ','], true)
            && self::ENTRY !== self::calleeAt($tokens, $index);

        return match (true) {
            $isNamedArgument => $index + 2,
            $tokens->isMethodCallAt($index) && 'buildViolation' === $tokens->textAt($index + 1),
            T_NEW === $tokens->idAt($index)
                && 'ConstraintViolation' === $tokens->textAt($index + 1)
                && ':' !== $tokens->textAt($index + 4) => $index + 3,
            default => null,
        };
    }

    /**
     * The name before the parenthesis an argument sits in.
     */
    private static function calleeAt(SignificantPhpTokens $tokens, int $index): string
    {
        $depth = 0;

        for ($cursor = $index - 1; $cursor > 0; --$cursor) {
            $depth += match ($tokens->textAt($cursor)) {
                ')', ']', '}' => 1,
                '(', '[', '{' => -1,
                default => 0,
            };

            if ($depth < 0) {
                return $tokens->textAt($cursor - 1);
            }
        }

        return '';
    }

    private static function isPassedOnAt(SignificantPhpTokens $tokens, int $start): bool
    {
        $expression = '';

        for ($index = $start; $index < $start + 5; ++$index) {
            $expression .= $tokens->textAt($index);
        }

        return \in_array($expression, self::PASSED_ON, true);
    }

    /**
     * The untouched messages of a constraint built with `new`. Those a caller replaces are listed too, which asks for
     * a translation nobody reads and hides none.
     *
     * @return list<string>
     */
    private static function defaultsOfTheConstraintBuiltAt(SignificantPhpTokens $tokens, int $index): array
    {
        if (T_NEW !== $tokens->idAt($index)) {
            return [];
        }

        $name = $tokens->textAt($index + 1);
        $shortName = \substr('\\' . $name, (int) \strrpos('\\' . $name, '\\') + 1);
        $class = 'Symfony\Component\Validator\Constraints\\' . $shortName;

        return \is_subclass_of($class, Constraint::class)
            ? \array_values(self::messageOptionsOf((new ReflectionClass($class))->getDefaultProperties()))
            : [];
    }

    /**
     * @param class-string<ConstraintValidator> $validator
     *
     * @return non-empty-list<string>
     */
    private static function statedByTheConstraintOf(string $validator): array
    {
        $constraint = \substr($validator, 0, -\strlen('Validator'));

        if (!\is_subclass_of($constraint, Constraint::class)) {
            throw new RuntimeException($validator . ' validates a constraint this cannot find by name.');
        }

        $reflection = new ReflectionClass($constraint);
        $messages = \array_values(self::messageOptionsOf([
            ...$reflection->getConstants(),
            ...$reflection->getDefaultProperties(),
        ]));

        return [] !== $messages ? $messages : throw new RuntimeException($constraint . ' states no message.');
    }

    /**
     * @param array<array-key, mixed> $options
     *
     * @return array<string, string>
     */
    private static function messageOptionsOf(array $options): array
    {
        $messages = [];

        foreach ($options as $option => $value) {
            if (\is_string($option) && \is_string($value) && \str_contains(\strtolower($option), 'message')) {
                $messages[$option] = $value;
            }
        }

        return $messages;
    }
}
