<?php

declare(strict_types=1);

namespace Componenta\CQRS\App\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\App\Build\CqrsBuilder;
use Componenta\CQRS\App\Build\PreparedMap;
use Componenta\CQRS\App\Discovery\AsyncCommandMap;
use Componenta\CQRS\App\Discovery\CqrsDiscoveryIndex;
use Componenta\CQRS\Policy\Queue\ActorAwareCommandCodec;
use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\CommandCodecInterface;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\Identity\IdentityProviderInterface;
use Componenta\Policy\Actor\ActorAwareInterface;
use RuntimeException;

final class CommandRegistryFactory
{
    public function __invoke(ContainerValue $container): CommandRegistry
    {
        $routes = PreparedMap::read(
            $container,
            CqrsBuilder::ASYNC_ARTIFACT_ID,
            CqrsBuilder::ASYNC_SCHEMA_VERSION,
            AsyncCommandMap::load(...),
        ) ?? $container->service(CqrsDiscoveryIndex::class)->asyncCommands();

        $context = $container->findService(ContextHeaders::class) ?? new ContextHeaders();
        $registrations = [];
        foreach ($routes as $command => $route) {
            $registrations[] = new CommandRegistration(
                $command,
                $route->type,
                $route->destination,
                self::codec($container, $command, $route),
                $context,
                $route->delayMilliseconds,
            );
        }

        return new CommandRegistry($registrations);
    }

    /** @param class-string $command */
    private static function codec(ContainerValue $container, string $command, Async $route): CommandCodecInterface
    {
        if ($route->codec !== null) {
            return $container->service($route->codec, CommandCodecInterface::class);
        }

        if (!is_a($command, ActorAwareInterface::class, true)) {
            return new JsonCommandCodec($command);
        }

        if (!class_exists(ActorAwareCommandCodec::class) || !$container->has(IdentityProviderInterface::class)) {
            throw new RuntimeException(sprintf(
                'Async command "%s" requires componenta/cqrs-policy and a registered %s.',
                $command,
                IdentityProviderInterface::class,
            ));
        }

        return new ActorAwareCommandCodec($command, $container->service(IdentityProviderInterface::class));
    }
}
