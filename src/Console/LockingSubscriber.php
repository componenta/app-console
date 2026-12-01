<?php

declare(strict_types=1);

namespace Componenta\App\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use WeakMap;

/**
 * Locking subscriber to prevent parallel command execution
 *
 * Acquires a lock before command execution and releases it after.
 * If lock cannot be acquired (command already running), disables execution.
 * Symfony then returns ConsoleCommandEvent::RETURN_CODE_DISABLED.
 *
 * Requires symfony/lock package.
 *
 * @example
 * ```php
 * // Lock all commands
 * $app->addSubscriber(new LockingSubscriber($lockFactory));
 *
 * // Lock specific commands only
 * $app->addSubscriber(new LockingSubscriber(
 *     lockFactory: $lockFactory,
 *     commands: ['app:import', 'app:sync'],
 * ));
 *
 * // Custom TTL (for long-running commands)
 * $app->addSubscriber(new LockingSubscriber(
 *     lockFactory: $lockFactory,
 *     ttl: 7200, // 2 hours
 * ));
 * ```
 */
final class LockingSubscriber implements EventSubscriberInterface
{
    /** @var WeakMap<InputInterface, LockInterface> */
    private readonly WeakMap $locks;

    /** @var list<string> */
    private readonly array $commands;

    /**
     * Create locking subscriber
     *
     * @param LockFactory $lockFactory Symfony Lock factory
     * @param list<string> $commands Command names to lock (empty = all commands)
     * @param int $ttl Lock time-to-live in seconds
     */
    public function __construct(
        private readonly LockFactory $lockFactory,
        array $commands = [],
        private readonly int $ttl = 3600,
    ) {
        $this->commands = $commands;
        $this->locks = new WeakMap();
    }

    /**
     * Get subscribed events
     *
     * @return array<string, array{string, int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onCommand', 500],
            ConsoleEvents::TERMINATE => ['onTerminate', -500],
        ];
    }

    /**
     * Attempt to acquire lock before command execution
     *
     * If lock cannot be acquired, disables command with Symfony's standard
     * disabled-command return code.
     *
     * @param ConsoleCommandEvent $event Command event
     */
    public function onCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();

        if ($command === null || !$this->shouldLock($command)) {
            return;
        }

        $lockName = 'console_' . $command->getName();
        $lock = $this->lockFactory->createLock($lockName, $this->ttl);

        if (!$lock->acquire()) {
            $event->getOutput()->writeln(sprintf(
                '<error>Command "%s" is already running</error>',
                $command->getName(),
            ));
            $event->disableCommand();
            return;
        }

        $this->locks[$event->getInput()] = $lock;
    }

    /**
     * Release lock after command completion
     *
     * @param ConsoleTerminateEvent $event Terminate event
     */
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $input = $event->getInput();
        $lock = $this->locks[$input] ?? null;
        if ($lock !== null) {
            unset($this->locks[$input]);
            $lock->release();
        }
    }

    /**
     * Check if command should be locked
     *
     * @param Command $command Command instance
     * @return bool True if locking should be applied
     */
    private function shouldLock(Command $command): bool
    {
        return $this->commands === [] || in_array($command->getName(), $this->commands, true);
    }
}
