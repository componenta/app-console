<?php

declare(strict_types=1);

use Componenta\App\Console\LockingSubscriber;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

it('keeps the outer command locked until its own termination', function (array $lockedCommands): void {
    $lockFactory = new LockFactory(new InMemoryStore());
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new LockingSubscriber($lockFactory, $lockedCommands));
    $outer = new Command('fixture:outer');
    $inner = new Command('fixture:inner');
    $outerInput = new ArrayInput(['command' => $outer->getName()]);
    $innerInput = new ArrayInput(['command' => $inner->getName()]);
    $output = new BufferedOutput();
    $probe = $lockFactory->createLock('console_fixture:outer');

    $dispatcher->dispatch(new ConsoleCommandEvent($outer, $outerInput, $output), ConsoleEvents::COMMAND);
    expect($probe->acquire())->toBeFalse();

    $dispatcher->dispatch(new ConsoleCommandEvent($inner, $innerInput, $output), ConsoleEvents::COMMAND);
    $dispatcher->dispatch(new ConsoleTerminateEvent($inner, $innerInput, $output, 0), ConsoleEvents::TERMINATE);
    expect($probe->acquire())->toBeFalse();

    $dispatcher->dispatch(new ConsoleTerminateEvent($outer, $outerInput, $output, 0), ConsoleEvents::TERMINATE);
    expect($probe->acquire())->toBeTrue();
    $probe->release();
})->with([
    'inner command is locked too' => [[]],
    'inner command is excluded' => [['fixture:outer']],
]);

it('disables a command when its lock is already held', function (): void {
    $lockFactory = new LockFactory(new InMemoryStore());
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new LockingSubscriber($lockFactory));
    $command = new Command('fixture:sync');
    $input = new ArrayInput(['command' => $command->getName()]);
    $output = new BufferedOutput();
    $held = $lockFactory->createLock('console_fixture:sync');
    expect($held->acquire())->toBeTrue();

    $event = new ConsoleCommandEvent($command, $input, $output);
    $dispatcher->dispatch($event, ConsoleEvents::COMMAND);
    $dispatcher->dispatch(new ConsoleTerminateEvent($command, $input, $output, 113), ConsoleEvents::TERMINATE);

    expect($event->commandShouldRun())->toBeFalse()
        ->and($output->fetch())->toContain('Command "fixture:sync" is already running')
        ->and($held->isAcquired())->toBeTrue();
    $held->release();
});

it('does not request locks for unresolved or excluded commands', function (): void {
    $factory = $this->createMock(LockFactory::class);
    $factory->expects($this->never())->method('createLock');
    $subscriber = new LockingSubscriber($factory, ['01']);
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $unresolved = new ConsoleCommandEvent(null, $input, $output);
    $excluded = new ConsoleCommandEvent(new Command('1'), $input, $output);

    $subscriber->onCommand($unresolved);
    $subscriber->onCommand($excluded);

    expect($unresolved->commandShouldRun())->toBeTrue()
        ->and($excluded->commandShouldRun())->toBeTrue()
        ->and($output->fetch())->toBe('');
});

it('passes the configured lifetime to the lock factory and explicitly releases a retained lock', function (?int $ttl, float $expected): void {
    $factory = new class(new InMemoryStore()) extends LockFactory {
        public ?SharedLockInterface $lock = null;
        public ?float $lifetime = null;

        public function createLock(string $resource, ?float $ttl = 300.0, bool $autoRelease = true): SharedLockInterface
        {
            $this->lifetime = $ttl;

            return $this->lock = parent::createLock($resource, $ttl, false);
        }
    };
    $subscriber = $ttl === null ? new LockingSubscriber($factory) : new LockingSubscriber($factory, ttl: $ttl);
    $command = new Command('fixture:retained');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();

    $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
    expect($factory->lifetime)->toBe($expected)
        ->and($factory->lock->isAcquired())->toBeTrue();

    $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 0));
    expect($factory->lock->isAcquired())->toBeFalse();
})->with([[null, 3600.0], [45, 45.0]]);
