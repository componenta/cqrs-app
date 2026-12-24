<?php

declare(strict_types=1);

namespace Componenta\CQRS\App\Tests\Integration;

require_once dirname(__DIR__, 2) . '/tests/BuildFixture.php';

use Componenta\App\Build\ApplicationBuildOrchestrator;
use Componenta\App\ConfigKey as AppKey;
use Componenta\ClassFinder\ClassIterator;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigKey as DIKey;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\CQRS\App\Build\CqrsBuilder;
use Componenta\CQRS\App\ConfigProvider;
use Componenta\CQRS\App\Exception\InvalidDiscoveryDeclarationException;
use Componenta\CQRS\App\Tests\BuildFixture;
use Componenta\CQRS\Policy\Queue\ActorAwareCommandCodec;
use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\CommandCodecInterface;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\DI\ContainerFactory;
use Componenta\Identity\IdentityInterface;
use Componenta\Identity\IdentityProviderInterface;
use Componenta\Identity\UuidFactory;
use Componenta\Identity\UuidInterface;
use Componenta\Policy\Actor\ActorAwareInterface;
use Componenta\Policy\Actor\Guest;
use Componenta\Queue\MessageType;
use Componenta\Tokenizer\ClassInfo;
use Generator;
use InvalidArgumentException;
use RuntimeException;

#[Async('report.generate', schemaVersion: 3, destination: 'reports', delayMilliseconds: 125)]
final readonly class GenerateReport
{
    public function __construct(public int $id) {}
}

final class PreviewReport {}

#[Async('report.generate', schemaVersion: 3, destination: 'another')]
final class ConflictingReport {}

#[Async('report.generate', schemaVersion: 4)]
final class NextReport {}

#[Async('report.abstract', codec: SampleCodec::class)]
abstract class AbstractReport {}

#[Async('report.private')]
final class PrivateReport
{
    private function __construct() {}
}

#[Async('report.first'), Async('report.second')]
final class AmbiguousReport {}

#[Async('report.approve')]
final readonly class ApproveReport implements ActorAwareInterface
{
    public function __construct(public object $actor) {}
}

final readonly class ReportAuthor implements IdentityInterface
{
    public function __construct(public UuidInterface $uuid, public string $name) {}
}

#[Async('report.sample', codec: SampleCodec::class)]
final readonly class SampleReport implements ActorAwareInterface
{
    private function __construct(public object $actor) {}

    public static function forGuest(): self
    {
        return new self(new Guest());
    }
}

final readonly class SampleCodec implements CommandCodecInterface
{
    public function __construct(private string $marker) {}

    public function encode(object $command): string
    {
        return $command instanceof SampleReport && $command->actor instanceof Guest
            ? $this->marker
            : throw new InvalidCommandPayloadException();
    }

    public function decode(string $payload): object
    {
        return $payload === $this->marker
            ? SampleReport::forGuest()
            : throw new InvalidCommandPayloadException();
    }
}

function asyncContainer(
    string $root,
    ?array $classes,
    array $services = [],
    bool $required = false,
    bool $forceSource = false,
): ContainerValue {
    $source = new ClassIterator((static function () use ($classes): Generator {
        if ($classes === null) {
            throw new RuntimeException('The prepared registry must not scan the source.');
        }
        foreach ($classes as $class) {
            yield $class => new ClassInfo($class);
        }
    })());
    $composition = (new ConfigFactory())->create(
        new Environment(['APP_ENV' => 'production', 'APP_DISCOVERY_SOURCE' => $forceSource ? '1' : '0']),
        new \Componenta\App\ConfigProvider(),
        new \Componenta\CQRS\ConfigProvider(),
        new ConfigProvider(),
        BuildFixture::provider($root, requiredArtifacts: $required ? [CqrsBuilder::ASYNC_ARTIFACT_ID] : []),
        static fn (): array => [DIKey::DEPENDENCIES => [DIKey::SERVICES => [
            AppKey::DISCOVERY_SOURCE => $source,
            ClassIteratorInterface::class => $source,
            ...$services,
        ]]],
    );

    return (new ContainerFactory())->create($composition->config, $composition->dependencies);
}

it('registers only attributed commands with the same JSON route from source and a prepared build', function (): void {
    $root = sys_get_temp_dir() . '/cqrs_async_' . bin2hex(random_bytes(8));
    try {
        $source = asyncContainer($root, [GenerateReport::class, PreviewReport::class]);
        foreach (['source', 'built'] as $mode) {
            $container = $mode === 'source' ? $source : asyncContainer($root, null);
            $registry = $container->service(CommandRegistry::class);
            $command = new GenerateReport(42);
            $route = $registry->forCommand($command);

            expect($registry->forCommand(new PreviewReport()))->toBeNull()
                ->and($route)->not->toBeNull()
                ->and($registry->forType(new MessageType('report.generate', 3)))->toBe($route)
                ->and($route->destination)->toBe('reports')
                ->and($route->delayMilliseconds)->toBe(125)
                ->and($route->codec)->toBeInstanceOf(JsonCommandCodec::class)
                ->and($route->codec->decode($route->codec->encode($command)))->toEqual($command);

            if ($mode === 'source') {
                $source->service(ApplicationBuildOrchestrator::class)->build();
            }
        }
    } finally {
        BuildFixture::remove($root);
    }
});

it('restores the current actor by UUID through the runtime provider', function (): void {
    $root = sys_get_temp_dir() . '/cqrs_actor_' . bin2hex(random_bytes(8));
    try {
        $uuid = (new UuidFactory())->generate();
        $current = new ReportAuthor($uuid, 'Current');
        $provider = new class ($current) implements IdentityProviderInterface {
            public function __construct(private ReportAuthor $author) {}
            public function findByUuid(UuidInterface $uuid): ?IdentityInterface
            {
                return $uuid->equals($this->author->uuid) ? $this->author : null;
            }
        };
        asyncContainer($root, [ApproveReport::class])->service(ApplicationBuildOrchestrator::class)->build();
        $registry = asyncContainer($root, null, [IdentityProviderInterface::class => $provider])
            ->service(CommandRegistry::class);
        $command = new ApproveReport(new ReportAuthor($uuid, 'Outdated'));
        $codec = $registry->forCommand($command)->codec;

        expect($codec)->toBeInstanceOf(ActorAwareCommandCodec::class);
        $payload = $codec->encode($command);
        expect($payload)->toContain($uuid->toString())->not->toContain('Outdated')
            ->and($codec->decode($payload)->actor)->toBe($current);
    } finally {
        BuildFixture::remove($root);
    }
});

it('resolves a custom codec before actor defaults in each runtime container', function (): void {
    $root = sys_get_temp_dir() . '/cqrs_custom_' . bin2hex(random_bytes(8));
    try {
        $command = SampleReport::forGuest();
        foreach (['source', 'built'] as $mode) {
            $codec = new SampleCodec($mode);
            $container = asyncContainer($root, $mode === 'source' ? [SampleReport::class] : null, [
                SampleCodec::class => $codec,
            ]);
            $route = $container->service(CommandRegistry::class)->forCommand($command);
            expect($route->codec)->toBe($codec)
                ->and($route->codec->encode($command))->toBe($mode)
                ->and($route->codec->decode($mode))->toEqual($command);
            if ($mode === 'source') {
                $container->service(ApplicationBuildOrchestrator::class)->build();
            }
        }

        $invalid = asyncContainer($root, null, [SampleCodec::class => new PreviewReport()]);
        expect(fn () => $invalid->service(CommandRegistry::class))
            ->toThrow(RuntimeException::class, CommandCodecInterface::class);
    } finally {
        BuildFixture::remove($root);
    }
});

it('rejects a blank codec and never uses plain JSON for an actor without a provider', function (): void {
    $root = sys_get_temp_dir() . '/cqrs_missing_' . bin2hex(random_bytes(8));
    try {
        $container = asyncContainer($root, [ApproveReport::class]);
        expect(fn () => new Async('report.empty', codec: '  '))->toThrow(InvalidArgumentException::class, 'codec')
            ->and(fn () => $container->service(CommandRegistry::class))
            ->toThrow(RuntimeException::class, IdentityProviderInterface::class);
    } finally {
        BuildFixture::remove($root);
    }
});

it('rejects invalid command declarations during the build', function (string $command): void {
    $root = sys_get_temp_dir() . '/cqrs_invalid_' . bin2hex(random_bytes(8));
    try {
        $container = asyncContainer($root, [$command]);
        expect(fn () => $container->service(ApplicationBuildOrchestrator::class)->build())
            ->toThrow(InvalidDiscoveryDeclarationException::class, $command);
    } finally {
        BuildFixture::remove($root);
    }
})->with([AbstractReport::class, PrivateReport::class, AmbiguousReport::class]);

it('keeps the previous generation when a duplicate alias and schema would be published', function (): void {
    $root = sys_get_temp_dir() . '/cqrs_conflict_' . bin2hex(random_bytes(8));
    try {
        $valid = asyncContainer($root, [GenerateReport::class, NextReport::class]);
        $valid->service(ApplicationBuildOrchestrator::class)->build();
        $invalid = asyncContainer($root, [GenerateReport::class, ConflictingReport::class]);
        expect(fn () => $invalid->service(ApplicationBuildOrchestrator::class)->build())
            ->toThrow(InvalidArgumentException::class, 'alias/schema');

        $registry = asyncContainer($root, null, required: true)->service(CommandRegistry::class);
        expect($registry->forType(new MessageType('report.generate', 3))->commandClass)->toBe(GenerateReport::class)
            ->and($registry->forType(new MessageType('report.generate', 4))->commandClass)->toBe(NextReport::class);
        $forced = asyncContainer($root, [SampleReport::class], [SampleCodec::class => new SampleCodec('source')], forceSource: true);
        expect($forced->service(CommandRegistry::class)->forCommand(new GenerateReport(1)))->toBeNull();
    } finally {
        BuildFixture::remove($root);
    }
});

it('uses source only for an optional malformed async artifact', function (string $command, int|string $version): void {
    $root = sys_get_temp_dir() . '/cqrs_corrupt_' . bin2hex(random_bytes(8));
    try {
        $store = BuildFixture::store($root);
        $build = $store->begin();
        $build->write(CqrsBuilder::ASYNC_ARTIFACT_ID, [$command => [
            'name' => 'report.generate', 'schemaVersion' => $version, 'destination' => 'other',
            'delayMilliseconds' => 0, 'codec' => null,
        ]]);
        $store->publish($build);
        $optional = asyncContainer($root, [GenerateReport::class]);
        $required = asyncContainer($root, null, required: true);
        expect($optional->service(CommandRegistry::class)->forCommand(new GenerateReport(1))->destination)->toBe('reports')
            ->and(fn () => $required->service(CommandRegistry::class))->toThrow(RuntimeException::class, 'cqrs.async');
    } finally {
        BuildFixture::remove($root);
    }
})->with([
    'string schema version' => [GenerateReport::class, '3'],
    'private constructor without a codec' => [PrivateReport::class, 3],
    'non-canonical command name' => [strtolower(GenerateReport::class), 3],
]);
