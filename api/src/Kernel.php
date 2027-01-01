<?php

declare(strict_types=1);

namespace Erpify;

use Erpify\Shared\Event\Infrastructure\DependencyInjection\RegisterDomainEventsPass;
use Erpify\Shared\Monitoring\Infrastructure\DependencyInjection\ReportHandlerFailureFirstPass;
use Override;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait {
        configureContainer as private defaultConfigureContainer;
    }

    #[Override]
    protected function build(ContainerBuilder $container): void
    {
        // Builds the (eventName, eventVersion) ⇒ class map for the event store from a compile-time scan
        // of every concrete DomainEvent, failing the build on an eventName collision.
        $container->addCompilerPass(new RegisterDomainEventsPass());
        $container->addCompilerPass(new ReportHandlerFailureFirstPass());
    }

    #[Override]
    public function getCacheDir(): string
    {
        // Segregate Behat's compiled container from PHPUnit's: both run under
        // env=test, but only Behat imports services_behat.yaml, so the two
        // compile to different containers. Symfony keys the container cache on
        // env + debug alone, so a shared directory has each runner overwrite the
        // other's compiled container and rebuild on every alternating run.
        if ('1' === \getenv('BEHAT_RUNNING')) {
            return parent::getCacheDir() . '_behat';
        }

        // PHPUnit gets its own directory for a different reason, and it is load-bearing for the
        // deprecation gate rather than for speed. `trigger_deprecation` for a deprecated CLASS runs
        // at file scope, so it fires exactly once per process, while the container is compiled. Any
        // `bin/console` invocation under env=test compiles it first — `db.test.prepare`, a
        // prerequisite of `php.unit`, boots the console before the suite starts — and a warm
        // container means PHPUnit never autoloads the class, never sees the deprecation, and reports
        // green with `failOnDeprecation="true"` set. Sharing the directory therefore makes the gate
        // blind to the whole class of regression it exists for. Measured: same tree, same version,
        // red when PHPUnit compiles and green when the console compiled first.
        if ('1' === \getenv('PHPUNIT_RUNNING')) {
            return parent::getCacheDir() . '_phpunit';
        }

        return parent::getCacheDir();
    }

    /**
     * Reached only by reflection: `KernelTrait::registerContainerConfiguration()` looks the method up by name
     * and binds it with `ReflectionMethod::getClosure()`, which ignores visibility. It is `protected` rather
     * than the trait's `private` because no reader of the source can see that call — a private method with no
     * visible caller reads as dead code to every analyser, and the honest remedy is a visibility that does not
     * claim "nothing else calls this".
     */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        $this->defaultConfigureContainer($container);

        // Behat-only service definitions, kept out of services_test.yaml so the
        // PHPUnit container never wires the step contexts and the services they
        // pull in. BEHAT_RUNNING is set by api/tests/Behat/bootstrap.php.
        if ('1' === \getenv('BEHAT_RUNNING')) {
            $configDir = $this->getConfigDir();

            if (\is_file($configDir . '/services_behat.yaml')) {
                $container->import($configDir . '/services_behat.yaml');
            }
        }
    }
}
