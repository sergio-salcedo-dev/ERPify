<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Infrastructure\Cli;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Infrastructure\Cli\CommandTenantListener;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Unit\Organization\Organization\Application\InMemoryOrganizationRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @internal
 */
#[CoversClass(CommandTenantListener::class)]
#[CoversClass(OrganizationOption::class)]
final class CommandTenantListenerTest extends TestCase
{
    private const string FIRST = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    private const string SECOND = '019877c2-4c5d-7ebf-9052-4d5e6f7a8b9c';

    private ScopedTenantContext $context;

    private InMemoryOrganizationRepository $organizations;

    private CommandTenantListener $listener;

    protected function setUp(): void
    {
        $this->context = new ScopedTenantContext();
        $this->organizations = new InMemoryOrganizationRepository();
        $this->listener = new CommandTenantListener($this->context, $this->organizations);
    }

    #[Test]
    public function theNamedOrganizationIsInContextUntilTheCommandEnds(): void
    {
        $this->provision(self::FIRST, self::SECOND);

        $this->listener->onCommand($this->invocation(['--organization' => self::SECOND]));
        $this->assertSame(self::SECOND, $this->context->organizationId());

        $this->listener->onTerminate();
        $this->assertNull($this->context->organizationIdIfAny());
    }

    #[Test]
    public function leavingItOutMeansTheOnlyOrganization(): void
    {
        $this->provision(self::FIRST);

        $this->listener->onCommand($this->invocation([]));

        $this->assertSame(self::FIRST, $this->context->organizationId());
    }

    #[Test]
    public function leavingItOutIsRefusedFromTheSecondOrganizationOn(): void
    {
        $this->provision(self::FIRST, self::SECOND);

        $this->expectException(InvalidOptionException::class);

        $this->listener->onCommand($this->invocation([]));
    }

    #[Test]
    public function withNoneProvisionedTheCommandRunsAndAnswersForItself(): void
    {
        $this->listener->onCommand($this->invocation([]));

        $this->assertNull($this->context->organizationIdIfAny());
    }

    #[Test]
    #[DataProvider('provideAValueThatNamesNoOrganizationIsRefusedWithoutRepeatingItCases')]
    public function aValueThatNamesNoOrganizationIsRefusedWithoutRepeatingIt(string $value): void
    {
        $this->provision(self::FIRST);

        try {
            $this->listener->onCommand($this->invocation(['--organization' => $value]));
            $this->fail('the value was accepted');
        } catch (InvalidOptionException $invalidOptionException) {
            $this->assertStringNotContainsString($value, $invalidOptionException->getMessage());
            $this->assertNull($this->context->organizationIdIfAny());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAValueThatNamesNoOrganizationIsRefusedWithoutRepeatingItCases(): iterable
    {
        yield 'not an id' => ['someone@erpify.test'];
        yield 'an id nothing backs' => [self::SECOND];
    }

    #[Test]
    public function aCommandThatDoesNotDeclareTheOptionActsForNoneWhateverWasInContext(): void
    {
        $this->provision(self::FIRST);
        $this->context->enter(self::FIRST);
        $command = new Command('platform:sweep');

        $this->listener->onCommand(new ConsoleCommandEvent($command, new ArrayInput([]), new NullOutput()));

        $this->assertNull($this->context->organizationIdIfAny());
    }

    private function provision(string ...$ids): void
    {
        foreach ($ids as $id) {
            $this->organizations->save(Organization::provision($id, 'ACME'));
        }
    }

    /**
     * @param array<string, string> $arguments
     */
    private function invocation(array $arguments): ConsoleCommandEvent
    {
        $command = new Command('tenant:act');
        $command->getDefinition()->addOption(OrganizationOption::definition());

        return new ConsoleCommandEvent(
            $command,
            new ArrayInput($arguments, $command->getDefinition()),
            new NullOutput(),
        );
    }
}
