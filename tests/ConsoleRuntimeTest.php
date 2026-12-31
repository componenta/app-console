<?php

declare(strict_types=1);

use Componenta\App\AppInterface;
use Componenta\App\Boot\ConsoleBootTargetAdapter;
use Componenta\App\Boot\Target\ConsoleBootTargetInterface;
use Componenta\App\Console\App;
use Componenta\App\Console\Build\BuildConsole;
use Componenta\App\Console\ConsoleCommandRegistry;
use Componenta\App\Console\ConfigProvider;
use Componenta\App\Console\EventDispatcherFactory;
use Componenta\App\Console\EventDispatcherFactoryInterface;
use Componenta\App\Console\IOFactory;
use Componenta\App\Console\InputFactory;
use Componenta\App\Console\Listener\CommandListener;
use Componenta\App\Console\OutputFactory;
use Componenta\App\Scope;
use Componenta\Config\Config;
use Componenta\Config\ConfigKey;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Error\Handler\CliErrorHandlerInterface;
use Componenta\Stdlib\PathResolver;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

it('registers console observers on each run without duplicating them', function (): void {
    $app = new App(
        new IOFactory(new InputFactory(['console.php', 'fixture:run']), new OutputFactory(OutputInterface::VERBOSITY_QUIET, false)),
        new EventDispatcherFactory(),
        $this->createStub(CliErrorHandlerInterface::class),
    );
    $events = [];
    $app->addListener(CommandListener::fromCallable(static function (ConsoleCommandEvent $event) use (&$events): void {
        $events[] = 'listener:' . $event->getCommand()->getName();
    }, priority: 20));
    $subscriber = new class extends ArrayObject implements EventSubscriberInterface {
        public static function getSubscribedEvents(): array
        {
            return [ConsoleEvents::COMMAND => ['record', 10]];
        }

        public function record(ConsoleCommandEvent $event): void
        {
            $this->append($event->getCommand()->getName());
        }
    };
    $app->addSubscriber($subscriber);
    $command = new Command('fixture:run');
    $command->setCode(static function () use (&$events, $subscriber): int {
        $events[] = 'execute:' . $subscriber->count();

        return 17;
    });
    $app->addCommands([$command]);

    expect($app->run())->toBe(17)
        ->and($app->run())->toBe(17)
        ->and($events)->toBe(['listener:fixture:run', 'execute:1', 'listener:fixture:run', 'execute:2'])
        ->and($subscriber->getArrayCopy())->toBe(['fixture:run', 'fixture:run']);
});

it('exposes and updates the Symfony application name and version', function (): void {
    $app = new App(new IOFactory(), new EventDispatcherFactory(), $this->createStub(CliErrorHandlerInterface::class), 'Initial', '2.7');
    expect([$app->name, $app->version])->toBe(['Initial', '2.7']);

    $app->name = 'Renamed';
    $app->version = '3.0';

    expect($app->console->getName())->toBe('Renamed')
        ->and($app->console->getVersion())->toBe('3.0');
});

it('resolves the event dispatcher factory from console package configuration', function (): void {
    $settings = (new ConfigProvider())();
    $container = (new ContainerFactory())->create(
        new Config($settings, new Environment([])),
        new DependencyDefinitions($settings[ConfigKey::DEPENDENCIES]),
    );

    $factory = $container->service(EventDispatcherFactoryInterface::class);
    $first = $factory->createDispatcher();

    expect($first)->toBeInstanceOf(EventDispatcher::class)
        ->and($factory->createDispatcher())->not->toBe($first);
});

it('returns a disabled command without registering it in Symfony', function (): void {
    $app = new App(new IOFactory(), new EventDispatcherFactory(), $this->createStub(CliErrorHandlerInterface::class));
    $command = new class('fixture:disabled') extends Command {
        public function isEnabled(): bool
        {
            return false;
        }
    };

    expect($app->add($command))->toBe($command)
        ->and($app->console->has('fixture:disabled'))->toBeFalse();
});

it('only adapts the CLI scope and diagnoses an incompatible application', function (): void {
    $adapter = new ConsoleBootTargetAdapter();
    $app = $this->createStub(AppInterface::class);

    expect($adapter->supports(Scope::CLI))->toBeTrue()
        ->and($adapter->supports(Scope::HTTP))->toBeFalse()
        ->and(fn () => $adapter->create($app, Scope::CLI))
        ->toThrow(LogicException::class, sprintf('Scope "%s" expects app %s, %s given.', Scope::CLI->value, App::class, $app::class));
});

it('rejects unnamed commands without registering them', function (?string $name): void {
    $registry = new ConsoleCommandRegistry();
    $target = $this->createMock(ConsoleBootTargetInterface::class);
    $target->expects($this->never())->method('add');
    $command = new class($name) extends Command {
        public function __construct(private ?string $fixtureName)
        {
            parent::__construct();
        }

        public function getName(): ?string
        {
            return $this->fixtureName;
        }
    };

    expect(fn () => $registry->register($target, $command))->toThrow(LogicException::class, 'must have a non-empty name')
        ->and($registry->toArray())->toBe([])
        ->and($registry->hasName('fixture:unknown'))->toBeFalse()
        ->and($registry->hasClass($command::class))->toBeFalse();
})->with([[null], ['']]);

it('recognizes the original class after the console target returns a replacement command', function (): void {
    $original = new class('fixture:replace') extends Command {};
    $replacement = new Command('fixture:replace');
    $target = $this->createMock(ConsoleBootTargetInterface::class);
    $target->expects($this->once())->method('add')->with($original)->willReturn($replacement);
    $registry = new ConsoleCommandRegistry();

    expect($registry->register($target, $original))->toBe($replacement)
        ->and($registry->register($target, $original))->toBe($replacement)
        ->and($registry->hasClass($original::class))->toBeTrue()
        ->and($registry->hasClass($replacement::class))->toBeTrue()
        ->and($registry->toArray())->toBe([['name' => 'fixture:replace', 'class' => Command::class]]);
});

it('uses process arguments by default and preserves explicit terminal output settings', function (): void {
    $previous = $_SERVER['argv'];
    try {
        $_SERVER['argv'] = ['console.php', 'app:build', '--version'];
        $output = new BufferedOutput();
        $status = BuildConsole::run(new PathResolver(__DIR__), output: $output);
        $input = (new InputFactory())->createInput();
    } finally {
        $_SERVER['argv'] = $previous;
    }
    $terminal = (new OutputFactory(OutputInterface::VERBOSITY_VERBOSE, true))->createOutput();

    expect($status)->toBe(0)
        ->and($output->fetch())->toContain('Componenta')
        ->and($input->getFirstArgument())->toBe('app:build')
        ->and($terminal->getVerbosity())->toBe(OutputInterface::VERBOSITY_VERBOSE)
        ->and($terminal->isDecorated())->toBeTrue();
});
