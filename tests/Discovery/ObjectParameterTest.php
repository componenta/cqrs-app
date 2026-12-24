<?php

declare(strict_types=1);

use Componenta\ClassFinder\ClassIterator;
use Componenta\CQRS\App\Tests\BuildFixture;
use Componenta\CQRS\App\Build\CqrsBuilder;
use Componenta\CQRS\App\Discovery\CqrsDiscoveryIndex;
use Componenta\CQRS\App\Exception\InvalidDiscoveryDeclarationException;
use Componenta\CQRS\Command\Attribute\AsCommandHandler;
use Componenta\CQRS\Command\Locator\CommandHandlerLocator;
use Componenta\CQRS\Query\Attribute\AsQueryHandler;
use Componenta\CQRS\Query\Locator\QueryHandlerLocator;
use Componenta\Tokenizer\ClassInfo;

final class IterableObjectMessage extends ArrayObject
{
}
trait HandlesSelf
{
    public function __invoke(SeLf $message): string
    {
        return 'self';
    }
}
#[AsCommandHandler]
#[AsQueryHandler]
final class SelfMessageHandler
{
    use HandlesSelf;
}
class ParentMessage
{
}
trait HandlesParent
{
    public function __invoke(PaReNt $message): string
    {
        return 'parent';
    }
}
#[AsCommandHandler(ParentMessage::class)]
#[AsQueryHandler(ParentMessage::class)]
final class ParentMessageHandler extends ParentMessage
{
    use HandlesParent;
}
final class CallableObjectMessage
{
    public function __invoke(): string
    {
        return 'callable result';
    }
}
#[AsCommandHandler(IterableObjectMessage::class)]
#[AsQueryHandler(IterableObjectMessage::class)]
final class IterableObjectHandler
{
    public function __invoke(iterable $message): string
    {
        foreach ($message as $value) {
            return $value;
        }
        return 'empty';
    }
}
#[AsCommandHandler(CallableObjectMessage::class)]
#[AsQueryHandler(CallableObjectMessage::class)]
final class CallableObjectHandler
{
    public function __invoke(callable $message): string
    {
        return $message();
    }
}
#[AsCommandHandler(IterableObjectMessage::class)]
#[AsQueryHandler(IterableObjectMessage::class)]
final class CompoundObjectHandler
{
    public function __invoke((Countable&Traversable)|CallableObjectMessage $message): string
    {
        return $message instanceof CallableObjectMessage ? $message() : 'count:' . count($message);
    }
}
final class CountOnlyMessage implements Countable
{
    public function count(): int
    {
        return 1;
    }
}
#[AsCommandHandler(CountOnlyMessage::class)]
final class IncompleteIntersectionHandler
{
    public function __invoke((Countable&Traversable)|CallableObjectMessage $message): void
    {
    }
}
#[AsCommandHandler(stdClass::class)]
final class NonIterableObjectHandler
{
    public function __invoke(iterable $message): void
    {
    }
}
#[AsQueryHandler(stdClass::class)]
final class NonCallableObjectHandler
{
    public function __invoke(callable $message): void
    {
    }
}

it('dispatches object parameter types from source and built maps', function (
    string $handlerClass,
    object $message,
    string $expected,
    bool $built,
): void {
    $index = new CqrsDiscoveryIndex(new ClassIterator([$handlerClass => new ClassInfo($handlerClass)]));
    $composition = (new \Componenta\Config\ConfigFactory())->create(
        new \Componenta\Config\Environment([]),
    );
    $container = (new \Componenta\DI\ContainerFactory())->create($composition->config, $composition->dependencies);
    $root = sys_get_temp_dir() . '/cqrs_object_parameter_' . bin2hex(random_bytes(8));
    try {
        if ($built) {
            BuildFixture::build($root, new CqrsBuilder($index));
            $maps = BuildFixture::read($root);
        } else {
            $maps = ['command_handlers' => $index->commandHandlers(), 'query_handlers' => $index->queryHandlers()];
        }
        $commands = new CommandHandlerLocator($maps['command_handlers'], $container);
        $queries = new QueryHandlerLocator($maps['query_handlers'], $container);
        expect(($commands->locateFor($message))($message))->toBe($expected)
            ->and(($queries->locateFor($message))($message))->toBe($expected);
    } finally {
        BuildFixture::remove($root);
    }
})->with([
    'iterable' => [IterableObjectHandler::class, new IterableObjectMessage(['iterable result']), 'iterable result'],
    'callable' => [CallableObjectHandler::class, new CallableObjectMessage(), 'callable result'],
    'compound type' => [CompoundObjectHandler::class, new IterableObjectMessage(['first', 'second']), 'count:2'],
    'inferred relative type' => [SelfMessageHandler::class, new SelfMessageHandler(), 'self'],
    'explicit relative type' => [ParentMessageHandler::class, new ParentMessage(), 'parent'],
])->with([false, true]);

it('rejects an explicit object class incompatible with its parameter type', function (string $handlerClass): void {
    $index = new CqrsDiscoveryIndex(new ClassIterator([$handlerClass => new ClassInfo($handlerClass)]));
    expect(fn () => $index->commandHandlers())->toThrow(InvalidDiscoveryDeclarationException::class, 'is incompatible');
})->with([NonIterableObjectHandler::class, NonCallableObjectHandler::class, IncompleteIntersectionHandler::class]);
