<?php

declare(strict_types=1);

namespace Componenta\CQRS\App\Build;

use Componenta\App\Build\PreparedBuild;
use Componenta\App\ConfigKey as AppConfigKey;
use Componenta\Config\ContainerValue;
use InvalidArgumentException;
use RuntimeException;

/** @internal Applies the same source and required-artifact policy to both CQRS maps. */
final class PreparedMap
{
    /**
     * @template T of array<array-key, mixed>
     * @param callable(array<array-key, mixed>): T $normalize
     * @return T|null
     */
    public static function read(ContainerValue $container, string $id, int $schema, callable $normalize): ?array
    {
        if ($container->config->environment->bool('APP_DISCOVERY_SOURCE', false)
            || !$container->has(AppConfigKey::PREPARED_BUILD)
        ) {
            return null;
        }

        $prepared = $container->service(AppConfigKey::PREPARED_BUILD, PreparedBuild::class);
        $map = $prepared->read($id, $schema);
        if ($map === null) {
            return null;
        }

        try {
            return $normalize($map);
        } catch (InvalidArgumentException $error) {
            if ($prepared->isRequired($id)) {
                throw new RuntimeException(
                    sprintf('Required build artifact "%s" contains an invalid CQRS map.', $id),
                    previous: $error,
                );
            }

            return null;
        }
    }
}
