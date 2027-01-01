<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\DumpedContainer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use SimpleXMLElement;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The reader the gates over the compiled container share, over a small one of its own.
 *
 * @internal
 */
#[CoversNothing]
final class DumpedContainerGateTest extends TestCase
{
    #[Test]
    public function theReaderFollowsAnAliasAndALocatorToWhoHoldsThem(): void
    {
        $container = $this->containerOf(
            '<service id="s" class="Symfony\Component\Cache\Adapter\ArrayAdapter"/>'
            . '<service id="t" alias="s"/>'
            . '<service id="a" class="Erpify\A"><argument type="service" id="s"/></service>'
            . '<service id="b" class="Erpify\B"><argument type="collection"><argument type="service_closure" id="s"/>'
            . '</argument></service>'
            . '<service id="c" class="Erpify\C"><call method="with"><argument type="service" id="s"/></call></service>'
            . '<service id="d" class="Erpify\D"><argument>s</argument></service>'
            . '<service id="e" class="Vendor\E"><argument type="service" id="s"/></service>'
            . '<service id=".service_locator.x"><argument type="service_closure" id="s"/></service>'
            . '<service id="f" class="Erpify\F"><argument type="service" id=".service_locator.x"/></service>'
            . '<service id="g" class="Erpify\G"><argument type="service" id="t"/></service>',
        );

        $this->assertSame(['Erpify\A', 'Erpify\B', 'Erpify\C', 'Erpify\F', 'Erpify\G'], $container->holdersOf('s'));
        $this->assertSame(['s'], $container->servicesOf(ArrayAdapter::class));
        $this->assertSame(
            ['s' => $container->holdersOf('s')],
            $container->heldServicesOf([CacheItemPoolInterface::class]),
        );
    }

    /**
     * What a controller's action takes as an argument is held by a locator the framework makes for that action, and
     * nothing of the application is among what holds the locator. Its reference is written both ways here.
     */
    #[Test]
    public function theReaderFindsTheControllerWhoseActionTakesAService(): void
    {
        $container = $this->containerOf(
            '<service id="s" class="Symfony\Component\Cache\Adapter\ArrayAdapter"/>'
            . '<service id=".service_locator.x"><argument key="pool" type="service_closure" id="s"/></service>'
            . '<service id=".service_locator.x.Erpify\A::__invoke()"><factory service=".service_locator.x"'
            . ' method="withContext"/></service>'
            . '<service id=".service_locator.y"><argument type="service_closure"'
            . ' id=".service_locator.x.Erpify\A::__invoke()"/></service>'
            . '<service id="argument_resolver.service" class="Vendor\R"><argument type="service"'
            . ' id=".service_locator.y"/></service>',
        );

        $this->assertSame(['Erpify\A'], $container->holdersOf('s'));
        $this->assertSame(['s' => ['Erpify\A']], $container->heldServicesOf([CacheItemPoolInterface::class]));
    }

    #[Test]
    public function theReaderFollowsAFactoryAConfiguratorAndTheWrappersItKnows(): void
    {
        $container = $this->containerOf(
            '<service id="s" class="Symfony\Component\Cache\Adapter\ArrayAdapter"/>'
            . '<service id="a" class="Erpify\A"><factory service="s" method="make"/></service>'
            . '<service id="b" class="Erpify\B"><configurator service="s" method="set"/></service>'
            . '<service id="w" class="Symfony\Component\Cache\Adapter\TagAwareAdapter">'
            . '<argument type="service" id="s"/></service>'
            . '<service id="c" class="Erpify\C"><argument type="service" id="w"/></service>'
            . '<service id="v" class="Vendor\V"><argument type="service" id="s"/></service>'
            . '<service id="d" class="Erpify\D"><argument type="service" id="v"/></service>',
        );

        $this->assertSame(['Erpify\A', 'Erpify\B', 'Erpify\C'], $container->holdersOf('s'));
        $this->assertSame(
            ['w' => ['Erpify\C'], 's' => $container->holdersOf('s')],
            $container->heldServicesOf([CacheItemPoolInterface::class]),
        );
    }

    private function containerOf(string $services): DumpedContainer
    {
        return new DumpedContainer(new SimpleXMLElement(
            '<container><services>' . $services . '</services></container>',
        ));
    }
}
