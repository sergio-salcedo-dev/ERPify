<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * One route as the router declares it: its public path, the methods it admits and the action behind it.
 *
 * @internal contract-generator support
 */
final readonly class RoutedAction
{
    /**
     * @param list<string> $methods    upper-case, sorted
     * @param class-string $controller
     */
    public function __construct(
        public string $name,
        public string $path,
        public array $methods,
        public string $controller,
        public string $action,
    ) {
    }

    /**
     * @return list<string> placeholder names, in path order
     */
    public function pathParameters(): array
    {
        \preg_match_all('/\{(\w+)\}/', $this->path, $matches);

        return $matches[1];
    }
}
