<?php

declare(strict_types=1);

use Componenta\App\Boot\BootContext;
use Componenta\App\Boot\ConsoleBootloader;
use Componenta\App\Boot\Target\ConsoleBootTargetInterface;
use Componenta\App\Console\ConfigKey as ConsoleConfigKey;
use Componenta\App\Console\ConsoleCommandRegistry;
use Componenta\App\Scope;
use Componenta\ClassFinder\ClassIterator;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Tokenizer\ClassInfo;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

final class ConsoleBootloaderTestContainer implements ContainerInterface
{
    /**
     * @param array<string, mixed> $entries
     */
    public function __construct(private array $entries)
    {
    }

    public function get(string $id): mixed
    {
        if (!$this->has($id)) {
            throw new RuntimeException(sprintf('Missing entry: %s', $id));
        }

        return $this->entries[$id];
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->entries);
    }
}

final class ConsoleBootloaderTestTarget implements ConsoleBootTargetInterface
{
    /** @var list<Command> */
    public array $commands = [];

    public function add(Command $command): Command
    {
        $this->commands[] = $command;

        return $command;
    }

    public function addCommands(array $commands): void
    {
        foreach ($commands as $command) {
            $this->add($command);
        }
    }
}

#[AsCommand(name: 'test:configured')]
final class ConsoleBootloaderConfiguredCommand extends Command
{
}

#[AsCommand(name: 'test:discovered')]
final class ConsoleBootloaderDiscoveredCommand extends Command
{
}

it('registers configured and discovered commands with the same semantics in every environment', function (string $environment): void {
    $registry = new ConsoleCommandRegistry();
    $bootloader = new ConsoleBootloader($registry);
    $target = new ConsoleBootloaderTestTarget();
    $iterator = new ClassIterator([
        __FILE__ => new ClassInfo(ConsoleBootloaderConfiguredCommand::class),
        __FILE__ . ':discovered' => new ClassInfo(ConsoleBootloaderDiscoveredCommand::class),
    ]);
    $container = new ConsoleBootloaderTestContainer([
        ConsoleBootloaderConfiguredCommand::class => new ConsoleBootloaderConfiguredCommand(),
        ConsoleBootloaderDiscoveredCommand::class => new ConsoleBootloaderDiscoveredCommand(),
        ClassIteratorInterface::class => $iterator,
    ]);

    $bootloader->boot(new BootContext(
        new ContainerValue(
            $container,
            new Config([
                ConsoleConfigKey::COMMANDS => [
                    ConsoleBootloaderConfiguredCommand::class,
                ],
            ], new Environment(['APP_ENV' => $environment])),
        ),
        Scope::CLI,
        $target,
    ));

    expect(array_map(
        static fn (Command $command): ?string => $command->getName(),
        $target->commands,
    ))->toBe([
        'test:configured',
        'test:discovered',
    ]);
})->with(['development', 'production']);

#[AsCommand(name: 'demo', usages: ['--dry-run'])]
final class ConsoleBootloaderPrefixedCommand extends Command
{
    public function setName(string $name): static
    {
        return parent::setName('dev:' . $name);
    }
}

it('keeps a single usage when the command changes its own name', function (): void {
    $target = new ConsoleBootloaderTestTarget();
    $container = new ConsoleBootloaderTestContainer([
        ConsoleBootloaderPrefixedCommand::class => new ConsoleBootloaderPrefixedCommand(),
        ClassIteratorInterface::class => new ClassIterator([
            __FILE__ => new ClassInfo(ConsoleBootloaderPrefixedCommand::class),
        ]),
    ]);

    (new ConsoleBootloader(new ConsoleCommandRegistry()))->boot(new BootContext(
        new ContainerValue($container, new Config([], new Environment([]))),
        Scope::CLI,
        $target,
    ));

    expect($target->commands[0]->getUsages())->toBe(['dev:demo --dry-run']);
});

it('captures command membership independently of caller-owned references', function (bool $included, bool $replacement, array $expected): void {
    $map = [ConsoleBootloaderDiscoveredCommand::class => &$included];
    $bootloader = new ConsoleBootloader(new ConsoleCommandRegistry(), $map);
    $included = $replacement;
    $target = new ConsoleBootloaderTestTarget();
    $container = new ConsoleBootloaderTestContainer([
        ConsoleBootloaderDiscoveredCommand::class => new ConsoleBootloaderDiscoveredCommand(),
        ClassIteratorInterface::class => new ClassIterator([
            __FILE__ => new ClassInfo(ConsoleBootloaderDiscoveredCommand::class),
        ]),
    ]);

    $bootloader->boot(new BootContext(
        new ContainerValue($container, new Config([], new Environment([]))),
        Scope::CLI,
        $target,
    ));

    expect(array_map(
        static fn (Command $command): ?string => $command->getName(),
        $target->commands,
    ))->toBe($expected);
})->with([
    'included remains included' => [true, false, ['test:discovered']],
    'excluded remains excluded' => [false, true, []],
]);
