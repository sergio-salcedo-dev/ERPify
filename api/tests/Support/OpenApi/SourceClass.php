<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Tests\Support\ApiSourceFiles;
use UnexpectedValueException;

/**
 * Finds the class a component schema is named after. A schema carries the short name only, so the class is
 * the one file under `api/src` with that name; none, or more than one, is an error.
 *
 * @internal contract-generator support
 */
final class SourceClass
{
    /**
     * @return class-string
     */
    public static function named(string $shortName): string
    {
        $matches = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            if ($file->getFilename() === $shortName . '.php') {
                $relative = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1, -4);
                $matches[] = 'Erpify\\' . \str_replace('/', '\\', $relative);
            }
        }

        $class = \array_first($matches);

        if (1 !== \count($matches) || !\is_string($class) || !\class_exists($class)) {
            throw new UnexpectedValueException(
                \sprintf('Schema "%s" must name exactly one class under api/src.', $shortName),
            );
        }

        return $class;
    }
}
