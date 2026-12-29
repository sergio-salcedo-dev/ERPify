<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Cli;

use Erpify\Shared\Persistence\Infrastructure\Role\DatabaseCredential;
use Erpify\Shared\Persistence\Infrastructure\Role\DatabaseRoleProvisioner;
use Override;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Run through `bin/as-database-owner`, which connects as the owner and hands over the URL the application uses.
 * The container entrypoint does, around the migrations.
 */
#[AsCommand(
    name: 'database:roles:provision',
    description: 'Create or repair the database roles the application and its sweeps connect as',
)]
final class ProvisionDatabaseRolesCommand extends Command
{
    public function __construct(
        private readonly DatabaseRoleProvisioner $provisioner,
        #[SensitiveParameter]
        #[Autowire(env: 'default::DATABASE_RUNTIME_URL')]
        private readonly ?string $runtimeUrl,
        #[SensitiveParameter]
        #[Autowire(env: 'default::DATABASE_SWEEP_URL')]
        private readonly ?string $sweepUrl,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $runtime = DatabaseCredential::fromUrl('DATABASE_RUNTIME_URL', $this->runtimeUrl ?? '');
        $sweep = DatabaseCredential::fromUrl('DATABASE_SWEEP_URL', $this->sweepUrl ?? '');

        $this->provisioner->provision($runtime, $sweep);

        (new SymfonyStyle($input, $output))->success(\sprintf(
            'The database roles %s (runtime) and %s (sweeps) are in place.',
            $runtime->role,
            $sweep->role,
        ));

        return Command::SUCCESS;
    }
}
