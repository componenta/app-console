<?php

declare(strict_types=1);

use Componenta\App\Console\ProfilingSubscriber;
use Componenta\Clock\MonotonicClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

it('measures each command separately and prints milliseconds only at the selected verbosity', function (): void {
    $clock = new class implements MonotonicClockInterface {
        public int $now = 8_000_000;

        public function nowNanoseconds(): int
        {
            return $this->now;
        }
    };
    $subscriber = new ProfilingSubscriber(clock: $clock);
    $command = new Command('fixture:profile');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $start = new ConsoleCommandEvent($command, $input, $output);
    $finish = new ConsoleTerminateEvent($command, $input, $output, 0);

    $subscriber->onCommand($start);
    $clock->now += 7_000_000;
    $subscriber->onTerminate($finish);
    expect($output->fetch())->toBe('');

    $output->setVerbosity(OutputInterface::VERBOSITY_VERBOSE);
    $subscriber->onCommand($start);
    $clock->now += 12_340_000;
    $subscriber->onTerminate($finish);
    expect($output->fetch())->toContain('Time: 12.34 ms | Memory: ', ' MB (peak: ');

    $subscriber->onCommand($start);
    $subscriber->onTerminate($finish);
    expect($output->fetch())->toContain('Time: 0.00 ms | Memory: ');
});

it('clears profiling for each termination event even when the output is quiet', function (): void {
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new ProfilingSubscriber());
    $command = new Command('fixture:profile');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $start = new ConsoleCommandEvent($command, $input, $output);
    $finish = new ConsoleTerminateEvent($command, $input, $output, 0);

    $dispatcher->dispatch($start, ConsoleEvents::COMMAND);
    $dispatcher->dispatch($finish, ConsoleEvents::TERMINATE);
    expect($output->fetch())->toBe('');

    $output->setVerbosity(OutputInterface::VERBOSITY_VERBOSE);
    $dispatcher->dispatch($finish, ConsoleEvents::TERMINATE);
    expect($output->fetch())->toBe('');

    $dispatcher->dispatch($start, ConsoleEvents::COMMAND);
    $dispatcher->dispatch($finish, ConsoleEvents::TERMINATE);
    expect($output->fetch())->toContain('Time:');

    $dispatcher->dispatch($finish, ConsoleEvents::TERMINATE);
    expect($output->fetch())->toBe('');
});

it('prints the allocated memory delta and the measured peak in megabytes', function (): void {
    $clock = $this->createStub(MonotonicClockInterface::class);
    $clock->method('nowNanoseconds')->willReturnOnConsecutiveCalls(1_000_000, 3_000_000);
    $subscriber = new ProfilingSubscriber(OutputInterface::VERBOSITY_NORMAL, $clock);
    $command = new Command('fixture:memory');
    $input = new ArrayInput([]);
    $output = new BufferedOutput();
    $start = new ConsoleCommandEvent($command, $input, $output);
    $finish = new ConsoleTerminateEvent($command, $input, $output, 0);

    memory_reset_peak_usage();
    $before = memory_get_usage(true);
    $subscriber->onCommand($start);
    $allocated = str_repeat('x', 24 * 1024 * 1024);
    $used = memory_get_usage(true) - $before;
    $peak = memory_get_peak_usage(true);
    $subscriber->onTerminate($finish);
    unset($allocated);

    expect($used)->toBeGreaterThan(0)
        ->and($output->fetch())->toBe(sprintf(
            '%sTime: 2.00 ms | Memory: %.2f MB (peak: %.2f MB)%s',
            PHP_EOL,
            $used / 1048576,
            $peak / 1048576,
            PHP_EOL,
        ));
});
