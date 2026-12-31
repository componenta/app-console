<?php

declare(strict_types=1);

use Componenta\App\Console\LoggingSubscriber;
use Componenta\App\Console\LockingSubscriber;
use Componenta\App\Console\ProfilingSubscriber;
use Componenta\App\Console\SignalSubscriber;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

it('preserves the published Symfony event priorities for console subscribers', function (string $subscriber, array $events): void {
    expect($subscriber::getSubscribedEvents())->toBe($events);
})->with([
    'lock before command observers and release after them' => [LockingSubscriber::class, [
        ConsoleEvents::COMMAND => ['onCommand', 500],
        ConsoleEvents::TERMINATE => ['onTerminate', -500],
    ]],
    'profile the entire command lifecycle' => [ProfilingSubscriber::class, [
        ConsoleEvents::COMMAND => ['onCommand', 1000],
        ConsoleEvents::TERMINATE => ['onTerminate', -1000],
    ]],
    'log errors and command lifecycle events' => [LoggingSubscriber::class, [
        ConsoleEvents::COMMAND => ['onCommand', 100],
        ConsoleEvents::TERMINATE => ['onTerminate', -100],
        ConsoleEvents::ERROR => ['onError', 100],
    ]],
    'request shutdown on the signal event' => [SignalSubscriber::class, [
        ConsoleEvents::SIGNAL => ['onSignal', 100],
    ]],
]);

it('logs command data failure and exit from actual console execution', function (): void {
    $logger = new class extends AbstractLogger {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = [$level, $message, $context];
        }
    };
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new LoggingSubscriber($logger));
    $app = new Application();
    $app->setAutoExit(false);
    $app->setDispatcher($dispatcher);
    $command = new Command('fixture:report');
    $command->addArgument('name', InputArgument::REQUIRED);
    $command->addOption('trace-test', mode: InputOption::VALUE_NONE);
    $error = new RuntimeException('sample failure', 42);
    $command->setCode(static function () use ($error): never { throw $error; });
    $app->addCommand($command);

    $exit = $app->run(new ArrayInput(['command' => 'fixture:report', 'name' => 'Ada', '--trace-test' => true]), new BufferedOutput());

    expect($exit)->toBe(42)
        ->and(array_column($logger->records, 0))->toBe(['info', 'error', 'info'])
        ->and(array_column($logger->records, 1))->toBe(['Command started', 'Command failed', 'Command finished'])
        ->and($logger->records[0][2]['command'])->toBe('fixture:report')
        ->and($logger->records[0][2]['arguments']['name'])->toBe('Ada')
        ->and($logger->records[0][2]['options']['trace-test'])->toBeTrue()
        ->and($logger->records[1][2])->toBe([
            'command' => 'fixture:report',
            'exception' => RuntimeException::class,
            'message' => 'sample failure',
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ])
        ->and($logger->records[2][2])->toBe(['command' => 'fixture:report', 'exit_code' => 42]);
});

it('logs start and routing failures even before Symfony resolves a command', function (): void {
    $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
    $logger->expects($this->once())->method('info')->with('Command started', [
        'command' => null,
        'arguments' => [],
        'options' => [],
    ]);
    $error = new RuntimeException('No command matches');
    $logger->expects($this->once())->method('error')->with('Command failed', [
        'command' => null,
        'exception' => RuntimeException::class,
        'message' => 'No command matches',
        'file' => $error->getFile(),
        'line' => $error->getLine(),
    ]);
    $subscriber = new LoggingSubscriber($logger);
    $input = new ArrayInput([]);
    $output = new BufferedOutput();

    $subscriber->onCommand(new ConsoleCommandEvent(null, $input, $output));
    $subscriber->onError(new ConsoleErrorEvent($input, $output, $error));
});

it('requests graceful shutdown once and lets the second matching signal exit', function (): void {
    // Inject signal numbers so the Symfony event contract runs without pcntl too.
    $stopSignal = 15;
    $subscriber = new SignalSubscriber([$stopSignal]);
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber($subscriber);
    $command = new Command('fixture:loop');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $other = new ConsoleSignalEvent($command, $input, $output, 2, 130);
    $dispatcher->dispatch($other, ConsoleEvents::SIGNAL);
    expect($subscriber->shouldStop())->toBeFalse()
        ->and($other->getExitCode())->toBe(130);

    $stop = new ConsoleSignalEvent($command, $input, $output, $stopSignal, 143);
    $dispatcher->dispatch($stop, ConsoleEvents::SIGNAL);
    expect($subscriber->shouldStop())->toBeTrue()
        ->and($stop->getExitCode())->toBeFalse()
        ->and($output->fetch())->toContain('Graceful shutdown');

    $force = new ConsoleSignalEvent($command, $input, $output, $stopSignal, 143);
    $dispatcher->dispatch($force, ConsoleEvents::SIGNAL);
    expect($force->getExitCode())->toBe(143)
        ->and($output->fetch())->toContain('Force quit');
});

it('allows a second signal of a different configured type to finish shutdown', function (): void {
    $subscriber = new SignalSubscriber([2, 15]);
    $command = new Command('fixture:loop');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $unrelated = new ConsoleSignalEvent($command, $input, $output, 1, 129);
    $terminate = new ConsoleSignalEvent($command, $input, $output, 15, 143);
    $interrupt = new ConsoleSignalEvent($command, $input, $output, 2, 130);

    $subscriber->onSignal($unrelated);
    $subscriber->onSignal($terminate);
    $subscriber->onSignal($interrupt);

    expect($unrelated->getExitCode())->toBe(129)
        ->and($terminate->getExitCode())->toBeFalse()
        ->and($interrupt->getExitCode())->toBe(130);
});
