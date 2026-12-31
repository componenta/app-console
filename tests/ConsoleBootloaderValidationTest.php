<?php

declare(strict_types=1);

use Componenta\App\Boot\BootContext;
use Componenta\App\Boot\ConsoleBootloader;
use Componenta\App\Console\ConfigKey;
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

#[AsCommand(name: 'metadata:command|metadata:attribute', usages: ['metadata:command --verbose'])]
final class BootloaderMetadataTestCommand extends Command
{
    protected function configure(): void
    {
        $this->setAliases(['metadata:custom', 'metadata:attribute']);
        $this->setDescription('Constructor description');
        $this->setHelp('Constructor help');
        $this->addUsage('--quiet');
    }
}

#[AsCommand(name: '')]
final class BootloaderNoNameTestCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('constructor:fallback');
    }
}

#[AsCommand(name: 'metadata:invalid-alias')]
final class BootloaderBadAliasTestCommand extends Command
{
    public function getAliases(): array
    {
        return [false];
    }
}

final class BootloaderNonCommandTestClass {}

function bootloaderValidationContext(ContainerInterface $services, array $commands, ConsoleBootloaderTestTarget $target): BootContext
{
    return new BootContext(
        new ContainerValue($services, new Config([ConfigKey::COMMANDS => $commands], new Environment([]))),
        Scope::CLI,
        $target,
    );
}

it('resolves distinct configured entries once and continues discovery past skipped classes', function (): void {
    $target = new ConsoleBootloaderTestTarget();
    $explicit = new ConsoleBootloaderConfiguredCommand();
    $additional = new class('fixture:additional') extends Command {};
    $discovered = new BootloaderMetadataTestCommand();
    $iterator = new ClassIterator([
        'excluded' => new ClassInfo(BootloaderBadAliasTestCommand::class),
        'no attribute' => new ClassInfo(BootloaderNonCommandTestClass::class),
        'registered' => new ClassInfo(ConsoleBootloaderConfiguredCommand::class),
        'discovered' => new ClassInfo(BootloaderMetadataTestCommand::class),
    ]);
    $entries = [
        'first' => $explicit,
        'second' => $additional,
        ClassIteratorInterface::class => $iterator,
        BootloaderMetadataTestCommand::class => $discovered,
    ];
    $resolved = [];
    $services = $this->createStub(ContainerInterface::class);
    $services->method('has')->willReturnCallback(static fn (string $id): bool => isset($entries[$id]));
    $services->method('get')->willReturnCallback(static function (string $id) use ($entries, &$resolved): object {
        $resolved[] = $id;

        return $entries[$id];
    });
    $loader = new ConsoleBootloader(new ConsoleCommandRegistry(), [BootloaderBadAliasTestCommand::class => false]);

    $loader->boot(bootloaderValidationContext($services, ['first', 'first', 'second'], $target));

    expect($target->commands)->toBe([$explicit, $additional, $discovered])
        ->and(array_values(array_filter($resolved, static fn (string $id): bool => $id === 'first')))->toBe(['first'])
        ->and($discovered->getAliases())->toBe(['metadata:custom', 'metadata:attribute'])
        ->and($discovered->getDescription())->toBe('Constructor description')
        ->and($discovered->getHelp())->toBe('Constructor help')
        ->and($discovered->getUsages())->toBe(['metadata:command --verbose', 'metadata:command --quiet']);
});

it('rejects invalid configured entry identifiers before resolving the container', function (mixed $entry): void {
    $services = $this->createMock(ContainerInterface::class);
    $services->expects($this->never())->method('get');
    $target = new ConsoleBootloaderTestTarget();
    $loader = new ConsoleBootloader(new ConsoleCommandRegistry());

    expect(fn () => $loader->boot(bootloaderValidationContext($services, [$entry], $target)))
        ->toThrow(RuntimeException::class, 'Console command entry id must be a non-empty string.')
        ->and($target->commands)->toBe([]);
})->with([[0], ['']]);

it('reports invalid command metadata without registering the command', function (Command $command, string $message): void {
    $class = $command::class;
    $services = new ConsoleBootloaderTestContainer([
        ClassIteratorInterface::class => new ClassIterator([__FILE__ => new ClassInfo($class)]),
        $class => $command,
    ]);
    $target = new ConsoleBootloaderTestTarget();
    $loader = new ConsoleBootloader(new ConsoleCommandRegistry());

    expect(fn () => $loader->boot(bootloaderValidationContext($services, [], $target)))
        ->toThrow(RuntimeException::class, $message)
        ->and($target->commands)->toBe([]);
})->with([
    'missing name' => [fn () => new BootloaderNoNameTestCommand(), 'Missing console command name for BootloaderNoNameTestCommand.'],
    'invalid alias' => [fn () => new BootloaderBadAliasTestCommand(), 'Aliases for command "metadata:invalid-alias" must be strings.'],
]);
