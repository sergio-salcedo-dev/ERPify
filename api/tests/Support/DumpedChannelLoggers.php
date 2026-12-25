<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use LogicException;

/**
 * Which channel loggers of a dumped container push a given processor on the logger itself.
 *
 * @internal test support
 */
final class DumpedChannelLoggers
{
    private const string CONSTRUCTION = 'new \Monolog\Logger(';

    /**
     * A channel built in more than one factory is enrolled only when every one of them pushes the processor.
     *
     * @param list<string> $sources
     * @param class-string $processor
     *
     * @return array<string, bool> channel => whether its logger pushes the processor
     */
    public static function enrolledIn(array $sources, string $processor): array
    {
        $loggers = [];

        foreach ($sources as $source) {
            foreach (self::factories($source) as [$channel, $instructions]) {
                $loggers[$channel] = ($loggers[$channel] ?? true) && self::pushes($instructions, $processor);
            }
        }

        return $loggers;
    }

    /**
     * Each construction with the instructions after it, up to the end of its factory or the next construction.
     *
     * @return list<array{string, string}>
     */
    private static function factories(string $source): array
    {
        $factories = [];

        foreach (\array_slice(\explode(self::CONSTRUCTION, $source), 1) as $segment) {
            if (1 !== \preg_match("/^'([^']+)'\\)/", $segment, $match)) {
                throw new LogicException('A dumped channel logger does not carry its name as a single literal argument.');
            }

            $factories[] = [$match[1], \explode("\n        return ", $segment, 2)[0]];
        }

        return $factories;
    }

    private static function pushes(string $instructions, string $processor): bool
    {
        $class = \preg_quote(\addcslashes($processor, '\\'), '/');

        return 1 === \preg_match('/pushProcessor\([^\n]*' . $class . '/', $instructions);
    }
}
