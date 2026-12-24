# Componenta CQRS App

`componenta/cqrs-app` discovers handlers, listeners and asynchronous commands from attributes and prepares application artifacts containing their registrations. The CQRS buses and locators are provided by [componenta/cqrs](https://github.com/componenta/cqrs).

## Installation

```bash
composer require componenta/cqrs-app
```

CQRS App 6 requires PHP 8.5.13+, App 6, Config 4, DI 6, CQRS 5 and Reflection 3.1. Class Finder supplies the shared class iterator and Tokenizer supplies class metadata. Install App Console 6 to run `app:build`.

Register providers in this order:

```php
return [
    new \Componenta\App\ConfigProvider(),
    new \Componenta\App\Console\ConfigProvider(),
    new \Componenta\CQRS\ConfigProvider(),
    new \Componenta\CQRS\App\ConfigProvider(),
    new ApplicationConfigProvider(),
];
```

The existing Composer provider list can register them automatically. Configure application discovery paths through App as usual. App exposes the lazy original class iterator as `Componenta\App\ConfigKey::DISCOVERY_SOURCE` (`app.discovery.source`).

## Handlers and listeners

```php
use Componenta\CQRS\Command\Attribute\AsCommandHandler;

final readonly class PublishPost
{
    public function __construct(public int $id) {}
}

#[AsCommandHandler]
final class PublishPostHandler
{
    public function __invoke(PublishPost $command): string
    {
        return 'published:' . $command->id;
    }
}
```

Use `AsQueryHandler` for query handlers. A handler attribute can be declared on the class or on its public, non-static method. A class-level handler uses `__invoke()`, or `handle()` when `__invoke()` is absent. The first parameter identifies the message unless the attribute specifies its name. Required additional parameters are not injected when the handler is invoked. Discovery resolves `self` and `parent` in the class declaring the method, including methods imported from traits.

Listeners implement `CommandListenerInterface`:

```php
use Componenta\CQRS\Command\Attribute\AsCommandListener;
use Componenta\CQRS\Command\Event\CommandFailedEvent;
use Componenta\CQRS\Command\Event\CommandListenerInterface;
use Componenta\CQRS\Command\Event\CommandProcessedEvent;
use Componenta\CQRS\Command\Event\CommandProcessEvent;

#[AsCommandListener(PublishPost::class, priority: 10, eventTypes: [CommandProcessedEvent::class])]
final class PublishPostListener implements CommandListenerInterface
{
    public function handleEvent(CommandProcessEvent|CommandProcessedEvent|CommandFailedEvent $event): void
    {
        // React to successful publication.
    }
}
```

Add `EventMiddleware::class` to `Componenta\CQRS\ConfigKey::COMMAND_MIDDLEWARES` to emit lifecycle events. Register handler/listener dependencies through normal DI factories or autowiring.

Explicit registrations use the core `cqrs.command_handlers`, `cqrs.query_handlers`, and `cqrs.command_listeners` lists. Identical explicit/discovered registrations collapse. Conflicting handlers fail. Identical attribute listener declarations collapse; duplicate explicit listener declarations fail. Listener order is priority descending, then service ID and canonical event list.

## Asynchronous commands

Install `componenta/cqrs-queue` and include the command classes in application discovery. Add `EnqueueMiddleware::class` to `Componenta\CQRS\ConfigKey::COMMAND_MIDDLEWARES` in the desired order. Configure each publisher once in the application's DI factories.

```php
use Componenta\Config\ContainerValue;
use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\EnqueueMiddleware;

#[Async('product.update', destination: 'products', codec: UpdateProductCodec::class)]
final readonly class UpdateProduct
{
    public function __construct(public string $id, public string $name) {}
}

$factories[EnqueueMiddleware::class] = static fn (ContainerValue $container) =>
    new EnqueueMiddleware($container->service(CommandRegistry::class), [
        'products' => $publisher,
    ]);
```

Pass the container's `CommandRegistry` to the worker's `QueueCommandHandler` for the same destination. A producer can discover a command without its handler. Commands without `#[Async]` pass through this middleware. Each message name and schema version pair must be unique across destinations.

- `codec` identifies a DI service implementing `CommandCodecInterface`. It takes precedence even for commands with an actor.
- With no override, commands implementing `Componenta\Policy\Actor\ActorAwareInterface` use `ActorAwareCommandCodec`. Install `componenta/cqrs-policy` and register `Componenta\Identity\IdentityProviderInterface`. Registry creation fails if either is missing.
- Other commands default to `JsonCommandCodec`. Register `ContextHeaders` in DI to share an explicit context mapping across discovered commands. The default mapping is empty.

## Runtime and building

The provider registers the following services.

| Service | Purpose |
|---|---|
| `cqrs.maps` | Shared arrays used by the core locator factories. |
| `CqrsDiscoveryIndex` | Lazily collects handlers, listeners and asynchronous commands in one pass. Concurrent or reentrant calls during an active scan throw `LogicException` without changing that scan's state. |
| `CommandRegistry` | Resolves command codecs and indexes routes when CQRS Queue is installed. |
| `CqrsBuilder` | Registered in `app.builders`; writes a complete artifact from original source. |

`CqrsBuilder` writes `cqrs.maps` and, with CQRS Queue installed, `cqrs.async` (both schema version 1). The latter stores route parameters and optional codec IDs. Services are resolved in each runtime container. Rebuild after changing attributes. Both artifacts support required mode, optional source fallback and `APP_DISCOVERY_SOURCE=1`. App owns the build directory, serialization, generation manifest and publication.

```bash
php bin/console.php app:build
```

The ordinary console command creates a fresh source composition for the build, independent of the running application’s selected snapshot. Listing commands or displaying help does not construct builders or start discovery for the build. Creating a builder only stores source dependencies.

`CqrsBuilder::build(BuildContext $build)` reads the original discovery index and explicit registrations and passes the complete normalized payload to `BuildContext::write()`. It never reads the currently selected runtime map. App publishes the complete generation only after every builder succeeds. A source, registration or storage error leaves the previous generation selected; a partial CQRS map is never published.

The `cqrs.maps` payload has three sections.

```php
return [
    'command_handlers' => [],
    'query_handlers' => [],
    'command_listeners' => [],
];
```

On the first locator resolution, the shared `cqrs.maps` factory validates explicit configuration and reads its artifact from the `PreparedBuild` selected by App. It checks the optional `App\ConfigKey::PREPARED_BUILD` service ID, not a potentially autowired class. A missing, skipped, incompatible or malformed optional artifact uses the runtime discovery index and explicit registrations. If App requires `cqrs.maps`, the artifact and its CQRS registrations must be valid. `APP_DISCOVERY_SOURCE=1` bypasses the snapshot. Configuration and source errors propagate. Runtime does not create directories, write files or invoke a builder.

A valid prepared payload is the complete registration snapshot: current explicit registrations are validated but are not merged over it. Rebuild after changing registrations. Command and query service instances are still resolved through the current container.

These rules apply in every environment. A current artifact avoids discovery while preserving the same handler selection, listener ordering and errors as source registrations. Rebuild or run `app:clean` when source/configuration changes, deploy the generation with matching code and configuration, and restart long-running processes. App can bind a snapshot to an explicit `APP_BUILD_ID`; cleanup unpublishes it for new bootstraps while existing readers retain their selected generation. The runtime does not scan files to detect a structurally valid but outdated artifact.

## Metadata

The core `ReflectionCommandMetadataProvider` creates fresh attribute instances on demand, including for commands absent from handler maps. Retry and lock middleware use this provider at runtime. CQRS App reads `#[Async]` during discovery and stores queue routes in `cqrs.async` during the build.

## Migration

Replace versioned `cqrs.map`/compiled configuration with explicit registration lists. Remove `cqrs.map_file` and `Componenta\CQRS\App\ConfigKey`; this package no longer owns a filesystem path. Replace `CqrsMap` and its providers with plain arrays or the shared `cqrs.maps` service. Remove metadata attribute registration and calls to `isKnown()`. Update custom factories to the array locator constructors described in the core README.

Remove the previous independent CQRS artifact during deployment and run `app:build` for the matching code/configuration. `CqrsBuilder` no longer takes a filename and its `build()` method requires a shared `BuildContext`. Individual cleanup was removed; use the application build store or `app:clean`.

## Integration tests

The cross-package suite uses the working copies of App, Config, DI, CQRS and its extensions from sibling directories. It verifies Composer loading, the application build command, and Queue delivery, policy, retry, locking and transactions with source and built maps. SQLite runs in memory.

With the companion repositories checked out beside this package, run:

```bash
composer --working-dir=integration install
composer test:integration
```

Use PHP 8.5.13 or later with `pdo_sqlite` and `mbstring`. Check out the matching Queue, CQRS Queue, CQRS Policy and Identity sources beside this package. The integration manifest admits these checkouts as Queue `1.1.x-dev`, CQRS Queue `1.1.x-dev`, CQRS Policy `5.0.x-dev` and Identity `1.3.x-dev`. CQRS Transaction Cycle 3.1, CQRS Retry 4, CQRS Lock 4 and Policy 4 also participate in the suite.
