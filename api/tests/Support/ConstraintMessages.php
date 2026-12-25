<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\ErrorContract\Infrastructure\Http\ViolationProjection;
use ReflectionClass;
use ReflectionClassConstant;
use RuntimeException;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\Validator\Constraint;

/**
 * Every sentence a validation failure of this application can be written from, before its placeholders are filled.
 *
 * Five places state one: a constraint declared as an attribute, read by reflection with its defaults resolved; a
 * constraint built with `new`, in a body or inside an attribute; a violation built by hand; a denormalizer's refusal,
 * which reaches the client as a hint; and the framework's argument resolver, for a payload that does not fit its
 * class. In those read as source, a sentence is a quoted literal or a class constant, and any other spelling is
 * refused rather than skipped.
 *
 * What it does not see: a sentence a vendor class builds by hand; `ConstraintViolation` or a constraint imported under
 * another name, or instantiated from a variable; arguments unpacked into a constraint; and a constraint configured
 * outside PHP.
 *
 * @internal test support
 */
final class ConstraintMessages
{
    /**
     * @return list<string> sorted, without duplicates
     */
    public static function ofTheApplication(): array
    {
        $messages = [...self::ofTheArgumentResolver()];

        foreach (self::classes() as $class => $file) {
            $written = new ConstraintMessageSource($class, (string) \file_get_contents($file));
            $messages = [
                ...$messages,
                ...\array_values(self::declaredOn($class)),
                ...$written->sentences(),
                ...$written->hints(),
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
     * Every message-bearing option of every constraint declared on the class itself, on one of its properties or on
     * one of its methods. The class level is not optional: `#[UniqueEntity]` sits there.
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

        foreach ($reflection->getMethods() as $reflectionMethod) {
            $sites[] = [$reflectionMethod->getName() . '()', $reflectionMethod->getAttributes()];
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
     * The options of a constraint that hold a sentence.
     *
     * @param array<array-key, mixed> $options
     *
     * @return array<string, string>
     */
    public static function messageOptionsOf(array $options): array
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
