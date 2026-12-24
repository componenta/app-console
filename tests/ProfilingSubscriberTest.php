<?php

declare(strict_types=1);

use Componenta\App\Console\ProfilingSubscriber;
use Componenta\Clock\MonotonicClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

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
