<?php

declare(strict_types=1);

namespace Componenta\CQRS\App\Discovery;

use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\Internal\CommandTypes;
use InvalidArgumentException;
use ReflectionClass;

/** @internal The build stores only route data. Runtime services belong to the container. */
final class AsyncCommandMap
{
    /** @param ReflectionClass<covariant object> $class */
    public static function supports(ReflectionClass $class, Async $route): bool
    {
        // A custom codec can use a named constructor instead of calling new.
        return $class->isInstantiable() || ($route->codec !== null
            && !$class->isAbstract() && !$class->isInterface() && !$class->isTrait());
    }

    /**
     * @param array<class-string, Async> $routes
     * @return array<class-string, array<string, int|string|null>>
     */
    public static function export(array $routes): array
    {
        CommandTypes::index($routes);

        return array_map(static fn (Async $route): array => [
            'name' => $route->type->name,
            'schemaVersion' => $route->type->schemaVersion,
            'destination' => $route->destination,
            'delayMilliseconds' => $route->delayMilliseconds,
            'codec' => $route->codec,
        ], $routes);
    }

    /**
     * @param array<array-key, mixed> $map
     * @return array<class-string, Async>
     */
    public static function load(array $map): array
    {
        $routes = [];
        foreach ($map as $command => $fields) {
            if (!is_string($command) || !class_exists($command) || !is_array($fields)
                || count($fields) !== 5
                || !is_string($fields['name'] ?? null)
                || !is_int($fields['schemaVersion'] ?? null)
                || !is_string($fields['destination'] ?? null)
                || !is_int($fields['delayMilliseconds'] ?? null)
                || !array_key_exists('codec', $fields)
                || ($fields['codec'] !== null && !is_string($fields['codec']))
            ) {
                throw new InvalidArgumentException('Invalid asynchronous command registration.');
            }
            $route = new Async(
                $fields['name'],
                $fields['schemaVersion'],
                $fields['destination'],
                $fields['delayMilliseconds'],
                $fields['codec'],
            );
            $class = new ReflectionClass($command);
            if ($class->getName() !== $command || !self::supports($class, $route)) {
                throw new InvalidArgumentException(sprintf('Invalid async command class "%s".', $command));
            }
            $routes[$command] = $route;
        }
        CommandTypes::index($routes);

        return $routes;
    }
}
