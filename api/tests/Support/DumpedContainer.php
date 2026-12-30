<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use RuntimeException;
use SimpleXMLElement;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\RateLimiter\CompoundRateLimiterFactory;

/**
 * The compiled container as a debug kernel dumps it, and which classes of the application each service reaches: however
 * the wiring is spelled, a parameter's name, an attribute or a line of configuration, it ends there as one reference.
 *
 * @internal test support
 */
final readonly class DumpedContainer
{
    /** The vendor's classes that keep in another service what is kept in them, so whoever holds one holds the other. */
    private const array WRAPPERS = [
        CachingHttpClient::class,
        CompoundRateLimiterFactory::class,
        Psr16Cache::class,
        TagAwareAdapter::class,
    ];

    /** What the framework calls the locator it makes for one method, of a controller or of a service subscriber. */
    private const string LOCATOR_OF_A_METHOD = '/^\.service_locator\..*?(Erpify\\\[\w\\\]+)::\w+\(\)$/';

    private const string REFERENCES = './/*[@type="service" or @type="service_closure"]/@id | ./@alias'
        . ' | .//*[local-name()="factory" or local-name()="configurator"]/@service';

    public function __construct(private SimpleXMLElement $xml)
    {
    }

    public static function at(mixed $path): self
    {
        $xml = \is_string($path) ? \simplexml_load_file($path) : false;

        if (false === $xml) {
            throw new RuntimeException('The container left no dump: boot the kernel with debug on.');
        }

        return new self($xml);
    }

    /**
     * @return list<string> the classes of the application that reach a service: through a reference of their own, an
     *                      alias, a locator or a wrapper, or as an argument of a controller's action
     */
    public function holdersOf(string $service): array
    {
        $holders = [];
        $seen = [$service => true];
        $pending = [$service];

        while (null !== $id = \array_pop($pending)) {
            $query = \sprintf(
                '//*[local-name()="service"][@alias="%1$s" or .//*[@id="%1$s"] or .//*[@service="%1$s"]]',
                $id,
            );

            foreach ($this->xml->xpath($query) ?: [] as $referrer) {
                $class = self::applicationClassOf($referrer);
                $next = (string) $referrer['id'];

                if (null !== $class) {
                    $holders[$class] = $class;
                } elseif (!isset($seen[$next]) && self::isAStep($referrer)) {
                    $seen[$next] = true;
                    $pending[] = $next;
                }
            }
        }

        \sort($holders);

        return $holders;
    }

    /**
     * @return list<string> the ids of the services built with exactly that class, whoever holds them
     */
    public function servicesOf(string $class): array
    {
        $query = \sprintf('//*[local-name()="service"][@id][@class="%s"][not(@abstract="true")]', $class);

        return \array_map(
            static fn (SimpleXMLElement $service): string => (string) $service['id'],
            \array_values($this->xml->xpath($query) ?: []),
        );
    }

    /**
     * Asks only what the application holds what it is, because asking loads the class and a vendor's may be deprecated.
     *
     * @param list<string> $types
     *
     * @return array<string, list<string>> by id, the holders of each service that is one of the types
     */
    public function heldServicesOf(array $types): array
    {
        $held = [];

        foreach ($this->referencedByTheApplication() as $id => $service) {
            $class = (string) $service['class'];

            if (\array_any($types, static fn (string $type): bool => \is_a($class, $type, true))) {
                $held[$id] = $this->holdersOf($id);
            }
        }

        return $held;
    }

    /**
     * @return array<string, SimpleXMLElement> by id
     */
    private function referencedByTheApplication(): array
    {
        $services = [];

        foreach ($this->xml->xpath('//*[local-name()="service"]') ?: [] as $service) {
            $services[(string) $service['id']] = $service;
        }

        $pending = \array_filter(
            $services,
            static fn (SimpleXMLElement $service): bool => null !== self::applicationClassOf($service),
        );

        $found = [];

        while (null !== $service = \array_pop($pending)) {
            foreach ($service->xpath(self::REFERENCES) ?: [] as $reference) {
                $id = (string) $reference;
                $target = $services[$id] ?? null;

                if (null === $target || isset($found[$id])) {
                    continue;
                }

                $found[$id] = $target;

                if (self::isAStep($target)) {
                    $pending[] = $target;
                }
            }
        }

        return $found;
    }

    /** The class of the application a service is, or whose method it hands its arguments to. */
    private static function applicationClassOf(SimpleXMLElement $service): ?string
    {
        $class = (string) $service['class'];

        if (\str_starts_with($class, 'Erpify\\')) {
            return $class;
        }

        return 1 === \preg_match(self::LOCATOR_OF_A_METHOD, (string) $service['id'], $match) ? $match[1] : null;
    }

    /** Whether a service only stands between what it holds and whoever holds it. */
    private static function isAStep(SimpleXMLElement $service): bool
    {
        return '' !== (string) $service['alias']
            || \str_starts_with((string) $service['id'], '.service_locator.')
            || \in_array((string) $service['class'], self::WRAPPERS, true);
    }
}
