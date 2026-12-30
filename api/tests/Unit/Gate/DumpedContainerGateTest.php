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
        $container = new DumpedContainer(new SimpleXMLElement(
            '<container><services>'
            . '<service id="s" class="Symfony\Component\Cache\Adapter\ArrayAdapter"/>'
            . '<service id="t" alias="s"/>'
            . '<service id="a" class="Erpify\A"><argument type="service" id="s"/></service>'
            . '<service id="b" class="Erpify\B"><argument type="collection"><argument type="service_closure" id="s"/>'
            . '</argument></service>'
            . '<service id="c" class="Erpify\C"><call method="with"><argument type="service" id="s"/></call></service>'
            . '<service id="d" class="Erpify\D"><argument>s</argument></service>'
            . '<service id="e" class="Vendor\E"><argument type="service" id="s"/></service>'
            . '<service id=".service_locator.x"><argument type="service_closure" id="s"/></service>'
            . '<service id="f" class="Erpify\F"><argument type="service" id=".service_locator.x"/></service>'
            . '<service id="g" class="Erpify\G"><argument type="service" id="t"/></service>'
            . '</services></container>',
        ));

        $this->assertSame(['Erpify\A', 'Erpify\B', 'Erpify\C', 'Erpify\F', 'Erpify\G'], $container->holdersOf('s'));
        $this->assertSame(['s'], $container->servicesOf(ArrayAdapter::class));
        $this->assertSame(
            ['s' => $container->holdersOf('s')],
            $container->heldServicesOf([CacheItemPoolInterface::class]),
        );
    }
}
