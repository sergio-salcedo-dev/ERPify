<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Console;

use Symfony\Component\Console\Input\InputOption;

/**
 * The option by which a console command declares that it acts for one organization.
 *
 * Declaring it is all a command does: the organization is resolved, checked and put in context before the
 * command runs. It may be left out while the installation holds exactly one, and is required from the second.
 */
final readonly class OrganizationOption
{
    public const string NAME = 'organization';

    public static function definition(): InputOption
    {
        return new InputOption(
            self::NAME,
            null,
            InputOption::VALUE_REQUIRED,
            'The id of the organization to act for (required when the installation holds more than one)',
        );
    }
}
