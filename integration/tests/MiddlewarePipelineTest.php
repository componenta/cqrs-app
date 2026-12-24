<?php

declare(strict_types=1);

namespace Componenta\CQRS\App\Tests\Integration;

require_once dirname(__DIR__, 2) . '/tests/BuildFixture.php';

use Componenta\CQRS\App\Tests\BuildFixture;

use Generator;
use LogicException;
use RuntimeException;
use PHPUnit\Framework\Assert;
use Componenta\App\Build\ApplicationBuildOrchestrator;
use Componenta\Backoff\FixedBackoff;
use Componenta\ClassFinder\ClassIterator;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigKey as DIKey;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\CQRS\Command\Attribute\AsCommandHandler;
use Componenta\CQRS\Command\Attribute\AsCommandListener;
use Componenta\CQRS\Command\CommandBusInterface;
use Componenta\CQRS\Command\Event\CommandListenerInterface;
use Componenta\CQRS\Command\Event\CommandProcessEvent;
use Componenta\CQRS\Command\Event\CommandProcessedEvent;
use Componenta\CQRS\Command\Event\CommandFailedEvent;
use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Command\Middleware\PolicyMiddleware;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Middleware\TransactionMiddleware;
use Componenta\CQRS\Command\Middleware\EventMiddleware;
use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\ExecutionMode;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\CQRS\Query\Attribute\AsQueryHandler;
use Componenta\CQRS\Query\QueryBusInterface;
use Componenta\DI\ContainerFactory;
use Componenta\Identity\IdentityInterface;
use Componenta\Identity\IdentityProviderInterface;
use Componenta\Identity\UuidInterface;
use Componenta\Lock\LeaseManagerInterface;
use Componenta\Lock\MemoryLockManager;
use Componenta\Policy\Actor\ActorAwareInterface;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Policies\Allow;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\Clock\Clock;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureReason;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;
use Componenta\Stdlib\PathResolver;
use Componenta\Stdlib\PathResolverInterface;
use Componenta\Tokenizer\ClassInfo;
use Cycle\Database\Database;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Driver\SQLite\SQLiteDriver;

function check(mixed $actual, mixed $expected, string $context): void
{
    Assert::assertSame($expected, $actual, $context);
}
#[Async('audit.integrated', destination: 'audit'), Retry(maxAttempts: 2, backoff: new FixedBackoff(0)), Lock('audit:{id}', waitMilliseconds: 0), Allow]
final readonly class IntegratedCommand implements ActorAwareInterface
{
    public function __construct(public object $actor, public string $id, public bool $alwaysFail = false)
    {
    }
}
#[Allow]
final readonly class IntegratedQuery
{
}
final class TransientFailure extends RuntimeException implements RetryableExceptionInterface
{
}
final class IntegrationState
{
    public array $attempts = [];
    public array $events = [];
    public array $originalIds = [];
    public array $traceIds = [];
    public array $completed = [];
}
#[AsCommandHandler]
final readonly class IntegratedHandler
{
    public function __construct(private DatabaseInterface $database, private IntegrationState $state, private LeaseManagerInterface $locks)
    {
    }
    public function __invoke(IntegratedCommand $command): string
    {
        $probe = $this->locks->tryAcquireLease('audit:' . $command->id, 1_000);
        check($probe, null, 'lock held during handler');
        $attempt = $this->state->attempts[$command->id] = ($this->state->attempts[$command->id] ?? 0) + 1;
        $this->database->execute('INSERT INTO audit_results (id, attempt) VALUES (?, ?)', [$command->id, $attempt]);
        if ($command->alwaysFail || $attempt === 1) {
            throw new TransientFailure('first attempt rolls back');
        }
        return $command->id;
    }
}
#[AsQueryHandler]
final readonly class IntegratedQueryHandler
{
    public function __construct(private DatabaseInterface $database)
    {
    }
    public function __invoke(IntegratedQuery $query): array
    {
        return $this->database->query('SELECT id, attempt FROM audit_results ORDER BY id')->fetchAll();
    }
}
#[AsCommandListener(IntegratedCommand::class)]
final readonly class IntegratedListener implements CommandListenerInterface
{
    public function __construct(private IntegrationState $state)
    {
    }
    public function handleEvent(CommandProcessEvent|CommandProcessedEvent|CommandFailedEvent $event): void
    {
        $this->state->events[] = $event::class;
        $this->state->completed[] = $event->operation->isCompleted;
        $this->state->originalIds[] = $event->operation->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID] ?? null;
        $this->state->traceIds[] = $event->operation->attributes['trace'] ?? null;
    }
}
it('preserves Queue delivery, policy, retry, locking and transaction semantics with source and built maps', function (): void {
    $root = sys_get_temp_dir() . '/cqrs_all_' . bin2hex(random_bytes(8));
    try {
        foreach (['source', 'built'] as $mode) {
            $database = new Database('audit', '', SQLiteDriver::create(new SQLiteDriverConfig()));
            $database->execute('CREATE TABLE audit_results (id TEXT NOT NULL, attempt INTEGER NOT NULL)');
            $wire = new JsonMessageCodec(new MessageLimits(4096, 16384, 2048, 8));
            $queue = new InMemoryQueue('audit', $wire, new Clock(), 60_000, 3);
            $state = new IntegrationState();
            $locks = new MemoryLockManager();
            $visits = 0;
            $classes = new ClassIterator((static function () use (&$visits, $mode): Generator {
                ++$visits;
                if ($mode === 'built') {
                    throw new RuntimeException('Built integration scanned source.');
                }
                foreach ([IntegratedCommand::class, IntegratedHandler::class, IntegratedQueryHandler::class, IntegratedListener::class] as $class) {
                    yield $class => new ClassInfo($class);
                }
            })());
            $actors = new class () implements IdentityProviderInterface {
                public function findByUuid(UuidInterface $uuid): ?IdentityInterface
                {
                    throw new LogicException('Guest needs no repository.');
                }
            };
            $composition = (new ConfigFactory())->create(
                new Environment(['APP_ENV' => 'production']),
                new \Componenta\App\ConfigProvider(),
                new \Componenta\CQRS\ConfigProvider(),
                new \Componenta\CQRS\App\ConfigProvider(),
                BuildFixture::provider($root),
                new \Componenta\Policy\ConfigProvider(),
                new \Componenta\CQRS\Policy\ConfigProvider(),
                new \Componenta\CQRS\Retry\ConfigProvider(),
                new \Componenta\CQRS\Lock\ConfigProvider(),
                static fn (): array => [
                    \Componenta\CQRS\ConfigKey::COMMAND_MIDDLEWARES => [
                        PolicyMiddleware::class, EnqueueMiddleware::class, RetryMiddleware::class,
                        ResourceLockMiddleware::class, TransactionMiddleware::class, EventMiddleware::class,
                    ],
                    \Componenta\CQRS\ConfigKey::QUERY_MIDDLEWARES => [\Componenta\CQRS\Query\Middleware\PolicyMiddleware::class],
                    DIKey::DEPENDENCIES => [
                        DIKey::SERVICES => [
                            PathResolverInterface::class => new PathResolver($root),
                            \Componenta\App\ConfigKey::DISCOVERY_SOURCE => $classes,
                            ClassIteratorInterface::class => $classes,
                            DatabaseInterface::class => $database,
                            LeaseManagerInterface::class => $locks,
                            IntegrationState::class => $state,
                            IdentityProviderInterface::class => $actors,
                            ContextHeaders::class => new ContextHeaders(jsonAttributes: ['trace' => 'trace']),
                        ],
                        DIKey::FACTORIES => [
                            EnqueueMiddleware::class => static fn (ContainerValue $container): EnqueueMiddleware => new EnqueueMiddleware(
                                $container->service(CommandRegistry::class),
                                ['audit' => $queue->publisher()],
                            ),
                        ],
                    ],
                ],
            );
            $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
            $bus = $container->get(CommandBusInterface::class);
            $commands = $container->service(CommandRegistry::class);
            $receiver = $queue->receiver();
            $worker = new Worker($receiver, $wire, new QueueCommandHandler($bus, $commands, 'audit'), new NoRetryPolicy());
            $trace = ['id' => 'audit-trace', 'span' => 42];
            $operation = $bus->dispatch(new IntegratedCommand(new Guest(), 'success'), ['trace' => $trace]);
            check($operation->attributes[EnqueueMiddleware::ATTR_EXECUTION_MODE], ExecutionMode::ASYNC, 'producer mode');
            check($operation->isCompleted, false, 'pending producer operation');
            check(EnqueueMiddleware::isAsync($operation), true, 'published operation');
            check($state->attempts, [], 'producer does not handle command');
            check($worker->processOne(), ProcessingResult::Acknowledged, 'successful delivery');
            check($operation->isCompleted, false, 'worker completion leaves the producer operation intact');
            check($state->completed, [false, false, false, true], 'only the successful retry completed');
            check($queue->failures()->page(new FailureQuery(10))->items, [], 'no rejection on retry success');
            check($state->attempts, ['success' => 2], 'retry executes twice');
            check($container->get(QueryBusInterface::class)->handle(new IntegratedQuery()), [['id' => 'success', 'attempt' => 2]], 'rollback and committed result');
            check($state->events, [CommandProcessEvent::class, CommandFailedEvent::class, CommandProcessEvent::class, CommandProcessedEvent::class], 'events for both attempts');
            check($state->originalIds, array_fill(0, 4, $operation->id->toString()), 'original operation id across retry');
            check($state->traceIds, array_fill(0, 4, $trace), 'transported trace');
            $failedOperation = $bus->dispatch(new IntegratedCommand(new Guest(), 'failure', true));
            check($worker->processOne(), ProcessingResult::Failed, 'failed delivery consumed');
            $failures = $queue->failures()->page(new FailureQuery(10))->items;
            check(count($failures), 1, 'one failed command retained');
            check($failures[0]->messageId, $failedOperation->id->toString(), 'failed operation ID');
            check($failures[0]->reason, FailureReason::Handler, 'handler failure');
            check($state->attempts, ['success' => 2, 'failure' => 2], 'retry exhausted');
            check($container->get(QueryBusInterface::class)->handle(new IntegratedQuery()), [['id' => 'success', 'attempt' => 2]], 'all failed attempts rolled back');
            foreach (['success', 'failure'] as $id) {
                $probe = $locks->tryAcquireLease('audit:' . $id, 1_000);
                check($probe !== null, true, 'lock released after ' . $id);
                $probe->release();
            }
            check($worker->processOne(), ProcessingResult::Idle, 'empty queue');
            $receiver->close();
            check($visits, $mode === 'source' ? 1 : 0, 'source visit count');
            if ($mode === 'source') {
                $container->get(ApplicationBuildOrchestrator::class)->build();
                check($visits, 1, 'builder shares source');
            }
        }
    } finally {
        BuildFixture::remove($root);
    }

});
