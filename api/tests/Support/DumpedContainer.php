<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use RuntimeException;
use SimpleXMLElement;

/**
 * The compiled container as a debug kernel dumps it, and which classes of the application each service reaches: however
 * the wiring is spelled, a parameter's name, an attribute or a line of configuration, it ends there as one reference.
 *
 * @internal test support
 */
final readonly class DumpedContainer
{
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
     * @return list<string> the classes of the application among the services that reference one, directly or through
     *                      an alias or a locator of their own
     */
    public function holdersOf(string $service): array
    {
        $holders = [];
        $query = \sprintf('//*[local-name()="service"][@alias="%1$s" or .//*[@id="%1$s"]]', $service);

        foreach ($this->xml->xpath($query) ?: [] as $holder) {
            $class = (string) $holder['class'];
            $id = (string) $holder['id'];

            if (\str_starts_with($class, 'Erpify\\')) {
                $holders[] = $class;
            } elseif ('' !== (string) $holder['alias'] || \str_starts_with($id, '.service_locator.')) {
                $holders = [...$holders, ...$this->holdersOf($id)];
            }
        }

        \sort($holders);

        return \array_values(\array_unique($holders));
    }

    /**
     * @return list<string> the ids of the services built with exactly that class, whoever holds them
     */
    public function servicesOf(string $class): array
    {
        $query = \sprintf('//*[local-name()="service"][@id][@class="%s"][not(@abstract="true")]', $class);
        $ids = [];

        foreach ($this->xml->xpath($query) ?: [] as $service) {
            $ids[] = (string) $service['id'];
        }

        return $ids;
    }

    /**
     * Asks only what the application holds what it is, because asking loads the class and a vendor's may be deprecated.
     *
     * @param list<class-string> $types
     *
     * @return array<string, list<string>> by id, the holders of each service that is one of the types
     */
    public function heldServicesOf(array $types): array
    {
        $held = [];

        foreach ($this->referencedByTheApplication() as $id) {
            $service = ($this->xml->xpath(\sprintf('//*[local-name()="service"][@id="%s"]', $id)) ?: [])[0] ?? null;
            $class = (string) ($service['class'] ?? '');

            if (\array_any($types, static fn (string $type): bool => \is_a($class, $type, true))) {
                $held[$id] = $this->holdersOf($id);
            }
        }

        return $held;
    }

    /**
     * @return list<string>
     */
    private function referencedByTheApplication(): array
    {
        $ids = [];
        $pending = $this->xml->xpath('//*[local-name()="service"][starts-with(@class, "Erpify\")]') ?: [];

        while (null !== $service = \array_pop($pending)) {
            $references = './/*[@type="service" or @type="service_closure"]/@id | ./@alias';

            foreach ($service->xpath($references) ?: [] as $found) {
                $id = (string) $found;

                if (isset($ids[$id])) {
                    continue;
                }

                $ids[$id] = $id;
                $target = \sprintf('//*[local-name()="service"][@id="%s"]', $id);
                $isAStep = '[@alias or starts-with(@id, ".service_locator.")]';
                \array_push($pending, ...($this->xml->xpath($target . $isAStep) ?: []));
            }
        }

        return \array_values($ids);
    }
}
