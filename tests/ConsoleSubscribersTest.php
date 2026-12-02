<?php

declare(strict_types=1);

use Componenta\App\Console\LoggingSubscriber;
use Componenta\App\Console\SignalSubscriber;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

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
    $command->setCode(static function (): never { throw new RuntimeException('sample failure', 42); });
    $app->addCommand($command);

    $exit = $app->run(new ArrayInput(['command' => 'fixture:report', 'name' => 'Ada']), new BufferedOutput());

    expect($exit)->toBe(42)
        ->and(array_column($logger->records, 1))->toBe(['Command started', 'Command failed', 'Command finished'])
        ->and($logger->records[0][2]['arguments']['name'])->toBe('Ada')
        ->and($logger->records[1][2]['exception'])->toBe(RuntimeException::class)
        ->and($logger->records[1][2]['message'])->toBe('sample failure')
        ->and($logger->records[2][2])->toBe(['command' => 'fixture:report', 'exit_code' => 42]);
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