<?php

declare(strict_types=1);

namespace Componenta\CQRS\App\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\App\Build\CqrsBuilder;
use Componenta\CQRS\App\Build\PreparedMap;
use Componenta\CQRS\App\Discovery\CqrsDiscoveryIndex;
use Componenta\CQRS\Internal\RegistrationNormalizer;

/** @phpstan-import-type Maps from RegistrationNormalizer */
final class CqrsMapsFactory
{
    /** @return Maps */
    public function __invoke(ContainerValue $container): array
    {
        $explicit = RegistrationNormalizer::fromConfig($container->config);
        $maps = PreparedMap::read(
            $container,
            CqrsBuilder::ARTIFACT_ID,
            CqrsBuilder::SCHEMA_VERSION,
            RegistrationNormalizer::maps(...),
        );
        if ($maps !== null) {
            return $maps;
        }
        $index = $container->service(CqrsDiscoveryIndex::class);
        return RegistrationNormalizer::merge([
            'command_handlers' => $index->commandHandlers(),
            'query_handlers' => $index->queryHandlers(),
            'command_listeners' => $index->commandListeners(),
        ], $explicit);
    }
}
