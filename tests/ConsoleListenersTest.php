<?php

declare(strict_types=1);

use Componenta\App\Console\Listener\AbstractEventListener;
use Componenta\App\Console\Listener\CommandListener;
use Componenta\App\Console\Listener\ErrorListener;
use Componenta\App\Console\Listener\SignalListener;
use Componenta\App\Console\Listener\TerminateListener;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

it('routes callable listeners to their console event with their configured priority', function (): void {
    $command = new Command('fixture:listener');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $dispatcher = new EventDispatcher();
    $observed = [];
    foreach ([
        [CommandListener::class, ConsoleEvents::COMMAND, new ConsoleCommandEvent($command, $input, $output)],
        [ErrorListener::class, ConsoleEvents::ERROR, new ConsoleErrorEvent($input, $output, new RuntimeException(), $command)],
        [SignalListener::class, ConsoleEvents::SIGNAL, new ConsoleSignalEvent($command, $input, $output, 15)],
        [TerminateListener::class, ConsoleEvents::TERMINATE, new ConsoleTerminateEvent($command, $input, $output, 0)],
    ] as [$type, $name, $event]) {
        $specific = $type::fromCallable(static function (object $event) use (&$observed): void {
            $observed[] = ['specific', $event];
        }, priority: 12);
        $generic = AbstractEventListener::fromCallable(static function (object $event) use (&$observed): void {
            $observed[] = ['generic', $event];
        }, $name, priority: 4);
        foreach ([$generic, $specific] as $listener) {
            $dispatcher->addListener($listener->getEventName(), $listener, $listener->getPriority());
        }

        $unrelated = $event instanceof ConsoleCommandEvent
            ? new ConsoleTerminateEvent($command, $input, $output, 0)
            : new ConsoleCommandEvent($command, $input, $output);
        $specific($unrelated);
        $dispatcher->dispatch($event, $name);

        expect($observed)->toBe([['specific', $event], ['generic', $event]]);
        $observed = [];
    }
});

it('uses normal dispatcher priority when no listener priority is supplied', function (
    string $type,
    string $eventName,
): void {
    $callback = static function (): void {};
    $generic = AbstractEventListener::fromCallable($callback, $eventName);
    $specific = $type::fromCallable($callback);

    expect($generic->getPriority())->toBe(0)
        ->and($specific->getPriority())->toBe(0);
})->with([
    'command' => [CommandListener::class, ConsoleEvents::COMMAND],
    'error' => [ErrorListener::class, ConsoleEvents::ERROR],
    'signal' => [SignalListener::class, ConsoleEvents::SIGNAL],
    'termination' => [TerminateListener::class, ConsoleEvents::TERMINATE],
]);

it('honors a command listener filter when dispatching two command events', function (): void {
    $listener = new class extends CommandListener {
        public array $commands = [];

        protected function supportsCommand(ConsoleCommandEvent $event): bool
        {
            return $event->getCommand()?->getName() === 'fixture:allowed';
        }

        protected function handleCommand(ConsoleCommandEvent $event): void
        {
            $this->commands[] = $event->getCommand()->getName();
        }
    };
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener($listener->getEventName(), $listener, $listener->getPriority());
    $input = new ArrayInput([]);
    $output = new BufferedOutput();

    $dispatcher->dispatch(new ConsoleCommandEvent(new Command('fixture:other'), $input, $output), ConsoleEvents::COMMAND);
    $dispatcher->dispatch(new ConsoleCommandEvent(new Command('fixture:allowed'), $input, $output), ConsoleEvents::COMMAND);

    expect($listener->commands)->toBe(['fixture:allowed']);
});

it('keeps a custom listener type-safe even if its shared routing filter accepts every event', function (): void {
    $listener = new class extends CommandListener {
        public int $calls = 0;

        public function supports(ConsoleCommandEvent|ConsoleErrorEvent|ConsoleTerminateEvent|ConsoleSignalEvent $event): bool
        {
            return true;
        }

        protected function handleCommand(ConsoleCommandEvent $event): void
        {
            ++$this->calls;
        }
    };
    $command = new Command('fixture:guard');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();

    $listener(new ConsoleTerminateEvent($command, $input, $output, 0));
    $listener(new ConsoleCommandEvent($command, $input, $output));

    expect($listener->calls)->toBe(1)
        ->and($listener->getPriority())->toBe(0);
});

it('keeps a permissive error listener from receiving a non-error event', function (): void {
    $listener = new class extends ErrorListener {
        public array $errors = [];

        public function supports(ConsoleCommandEvent|ConsoleErrorEvent|ConsoleTerminateEvent|ConsoleSignalEvent $event): bool
        {
            return true;
        }

        protected function handleError(ConsoleErrorEvent $event): void
        {
            $this->errors[] = $event->getError();
        }
    };
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $error = new RuntimeException('fixture failure');

    $listener(new ConsoleCommandEvent(new Command('fixture:other'), $input, $output));
    $listener(new ConsoleErrorEvent($input, $output, $error));

    expect($listener->errors)->toBe([$error]);
});
