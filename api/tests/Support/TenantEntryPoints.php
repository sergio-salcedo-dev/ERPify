<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Every console command, message handler and schedule message `api/src` declares, read by reflection off the
 * attributes that register them, so an entry point cannot arrive without appearing here.
 *
 * A shape this reader does not understand throws instead of being passed over: a method-level command and a
 * task attribute (a tick with no schedule class) are entry points the registry could otherwise not name.
 *
 * @internal test support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it names every attribute that registers an entry point
 */
final class TenantEntryPoints
{
    /**
     * @return array<string, TenantEntryPoint> commands by name, handlers and messages by class
     */
    public static function inSource(): array
    {
        $entryPoints = [];

        foreach (self::classes() as $class) {
            $entryPoints += self::declaredBy($class);
        }

        \ksort($entryPoints);

        return $entryPoints;
    }

    /**
     * @param class-string $name
     *
     * @return array<string, TenantEntryPoint>
     */
    public static function declaredBy(string $name): array
    {
        $class = new ReflectionClass($name);

        foreach ([AsPeriodicTask::class, AsCronTask::class] as $task) {
            if (self::carries($class, $task)) {
                throw new RuntimeException(\sprintf('%s uses #[%s]; teach this reader first.', $class->name, $task));
            }
        }

        $entryPoints = [];

        if (self::carries($class, AsMessageHandler::class)) {
            $entryPoints[$class->name] = new TenantEntryPoint(
                TenantEntryPoint::HANDLER,
                [] !== $class->getAttributes(TenantBound::class),
                self::messagesHandledBy($class),
            );
        }

        if (self::carries($class, AsCommand::class)) {
            $command = self::command($class);
            $entryPoints[(string) $command->getName()] = new TenantEntryPoint(
                TenantEntryPoint::COMMAND,
                $command->getDefinition()->hasOption(OrganizationOption::NAME),
            );
        }

        foreach (self::messagesScheduledBy($class) as $message) {
            $entryPoints[$message] = new TenantEntryPoint(TenantEntryPoint::SCHEDULED, false);
        }

        return $entryPoints;
    }

    /**
     * What each `#[AsMessageHandler]` of the class handles: the message it names, or the type of the parameter.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<string>
     */
    private static function messagesHandledBy(ReflectionClass $class): array
    {
        $handled = [];

        foreach ($class->getAttributes(AsMessageHandler::class) as $attribute) {
            $handler = $attribute->newInstance();
            $handled[] = $handler->handles ?? self::typeHandledBy($class->getMethod($handler->method ?? '__invoke'));
        }

        foreach ($class->getMethods() as $method) {
            foreach ($method->getAttributes(AsMessageHandler::class) as $attribute) {
                $handled[] = $attribute->newInstance()->handles ?? self::typeHandledBy($method);
            }
        }

        return $handled;
    }

    private static function typeHandledBy(ReflectionMethod $method): string
    {
        $type = ($method->getParameters()[0] ?? null)?->getType();

        return $type instanceof ReflectionNamedType && !$type->isBuiltin()
            ? $type->getName()
            : throw new RuntimeException(\sprintf('%s handles a message this reader cannot name.', $method->class));
    }

    /**
     * The command with its name and definition and none of its collaborators: only the base constructor runs,
     * which is the one that reads the attribute and calls `configure()`.
     *
     * @param ReflectionClass<object> $class
     */
    private static function command(ReflectionClass $class): Command
    {
        $command = $class->newInstanceWithoutConstructor();

        if (!$command instanceof Command || [] === $class->getAttributes(AsCommand::class)) {
            throw new RuntimeException($class->name . ' is a command this reader cannot open; teach it first.');
        }

        (new ReflectionMethod(Command::class, '__construct'))->invoke($command);

        return $command;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<class-string>
     */
    private static function messagesScheduledBy(ReflectionClass $class): array
    {
        if ([] === $class->getAttributes(AsSchedule::class)) {
            return [];
        }

        $provider = $class->newInstance(new ArrayAdapter());

        if (!$provider instanceof ScheduleProviderInterface) {
            throw new RuntimeException($class->name . ' carries #[AsSchedule] and provides no schedule.');
        }

        return \array_map(
            static fn (array $tick): string => $tick['message']::class,
            ScheduledTicks::of($provider->getSchedule()),
        );
    }

    /**
     * On the class or on any of its methods.
     *
     * @param ReflectionClass<object> $class
     * @param class-string            $attribute
     */
    private static function carries(ReflectionClass $class, string $attribute): bool
    {
        return [] !== $class->getAttributes($attribute) || \array_any(
            $class->getMethods(),
            static fn (ReflectionMethod $method): bool => [] !== $method->getAttributes($attribute),
        );
    }

    /**
     * @return iterable<class-string>
     */
    private static function classes(): iterable
    {
        $prefix = \strlen(ApiSourceFiles::root()) + 1;

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $class = 'Erpify\\' . \str_replace('/', '\\', \substr($file->getPathname(), $prefix, -4));

            if (\class_exists($class)) {
                yield $class;
            }
        }
    }
}
