<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where a mail links to. Outside the local environments only an https base is one: anything else is a deploy that
 * never declared its address, or one whose links travel in the clear.
 */
final readonly class AppBaseUrl
{
    /** Local stacks run over `http://localhost` by design. */
    private const array LOCAL_ENVIRONMENTS = ['dev', 'test'];

    public function __construct(
        #[Autowire(env: 'DEFAULT_URI')]
        private string $url,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
    ) {
    }

    /** The absolute address of a path of the application, or null when no mail may link to it. */
    public function linkTo(string $path): ?string
    {
        $isLinkable = \in_array($this->environment, self::LOCAL_ENVIRONMENTS, true)
            || \str_starts_with($this->url, 'https://');

        return $isLinkable ? \rtrim($this->url, '/') . $path : null;
    }
}
