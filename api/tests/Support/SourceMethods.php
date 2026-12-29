<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * The source of `api/src` by file and by method, comments removed, for the gates that pin which of them may name
 * something.
 *
 * @internal test support
 */
final class SourceMethods
{
    /**
     * @return array<string, list<string>> the methods whose signature or body matches, by path under `src`
     */
    public static function matching(string $pattern): array
    {
        $found = [];

        foreach (self::code() as $file => $code) {
            // Each piece is one method: its name, its parameters and its body.
            foreach (\preg_split('/\bfunction\s+(?=\w)/', $code) ?: [] as $piece) {
                if (1 === \preg_match($pattern, $piece)) {
                    $found[$file][] = 1 === \preg_match('/^\w+(?=\s*\()/', $piece, $method) ? $method[0] : '';
                }
            }
        }

        \ksort($found);

        return $found;
    }

    /**
     * @return list<string>
     */
    public static function filesMatching(string $pattern): array
    {
        $found = [];

        foreach (self::code() as $file => $code) {
            if (1 === \preg_match($pattern, $code)) {
                $found[] = $file;
            }
        }

        return $found;
    }

    /**
     * @return iterable<string, string> the code of every source file, comments removed, by path under `src`
     */
    public static function code(): iterable
    {
        $prefix = \strlen(ApiSourceFiles::root()) + 1;

        foreach (ApiSourceFiles::phpFiles() as $file) {
            yield \substr($file->getPathname(), $prefix) => PhpSource::withoutComments(
                (string) \file_get_contents($file->getPathname()),
            );
        }
    }
}
