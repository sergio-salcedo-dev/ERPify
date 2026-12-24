<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Tests\Support\Dig;
use JsonException;
use UnexpectedValueException;

/**
 * Reads `debug:router --format=json` into the routes a contract can be written for.
 *
 * The dump is the input, not the `#[Route]` attributes: the public path of a controller is the attribute's
 * path under a prefix `config/routes.yaml` applies per directory, and which routes exist at all depends on
 * the environment the router was asked in. A route with no method restriction, or with several, is refused —
 * an operation is a path and one verb.
 *
 * @internal contract-generator support
 */
final class RouterDump
{
    /**
     * @return list<RoutedAction> sorted by route name
     */
    public static function actions(string $json): array
    {
        try {
            $routes = \json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new ContractDerivationFailed(
                'the router dump is not JSON: ' . $jsonException->getMessage(),
                0,
                $jsonException,
            );
        }

        if (!\is_array($routes) || [] === $routes) {
            throw new ContractDerivationFailed('the router dump declares no routes');
        }

        $actions = [];

        foreach ($routes as $name => $route) {
            $actions[$name] = self::action((string) $name, $route);
        }

        \ksort($actions);

        return \array_values($actions);
    }

    private static function action(string $name, mixed $route): RoutedAction
    {
        try {
            $path = Dig::string($route, 'path');
            $method = Dig::string($route, 'method');
            $controller = Dig::string($route, 'defaults', '_controller');
        } catch (UnexpectedValueException $unexpectedValueException) {
            throw new ContractDerivationFailed(
                \sprintf('route "%s" is missing its path, method or controller', $name),
                0,
                $unexpectedValueException,
            );
        }

        if (\str_contains($method, '|')) {
            throw new ContractDerivationFailed(
                \sprintf(
                    'route "%s" admits several methods (%s). One action then answers each with the same body, and the'
                    . ' untyped registry is keyed by route: give each verb a route of its own.',
                    $name,
                    $method,
                ),
            );
        }

        if ('ANY' === $method) {
            throw new ContractDerivationFailed(
                \sprintf('route "%s" admits any method; an operation needs the verbs it answers', $name),
            );
        }

        $parts = \explode('::', $controller, 2);
        $class = $parts[0];
        $action = $parts[1] ?? '__invoke';

        if (!\class_exists($class) || !\method_exists($class, $action)) {
            throw new ContractDerivationFailed(
                \sprintf('route "%s" points at %s, which is not a loadable action', $name, $controller),
            );
        }

        return new RoutedAction($name, $path, $method, $class, $action);
    }
}
