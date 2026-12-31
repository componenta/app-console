<?php

declare(strict_types=1);

use Componenta\App\Build\BuildStore;
use Componenta\App\Config\ConfigFactory;
use Componenta\App\Console\Build\BuildConsole;
use Componenta\App\Console\Command\CleanCommand;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Stdlib\PathResolver;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

it('reports an invalid build definition with its actual type', function (): void {
    $root = buildConsoleFixture();
    try {
        file_put_contents($root . '/config/config.php', '<?php return 42;');
        $output = new BufferedOutput();

        $status = BuildConsole::run(new PathResolver($root), new ArrayInput(['command' => 'app:build']), $output);

        expect($status)->not->toBe(0)
            ->and(preg_replace('/\s+/', ' ', $output->fetch()))->toContain('Config definition loader must return', 'got int.')
            ->and((new BuildStore($root . '/var/cache/build'))->load())->toBeNull();
    } finally {
        removeBuildConsoleFixture($root);
    }
});

it('resolves the clean command from the provider and unpublishes a build while retaining its pinned data', function (): void {
    $root = buildConsoleFixture();
    try {
        $paths = new PathResolver($root);
        $output = new BufferedOutput();
        $status = BuildConsole::run($paths, new ArrayInput(['command' => 'app:build']), $output);
        $store = new BuildStore($root . '/var/cache/build');
        $pinned = $store->load();
        $composition = ConfigFactory::create(
            $paths,
            new \Componenta\App\Config\ConfigDefinition(providers: [
                new \Componenta\App\ConfigProvider(),
                new \Componenta\App\Console\ConfigProvider(),
            ]),
            new Environment([]),
        );
        $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
        $tester = new CommandTester($container->get(CleanCommand::class));

        expect($status)->toBe(0)
            ->and($tester->execute([]))->toBe(0)
            ->and($tester->getDisplay())->toContain('Application build unpublished.')
            ->and($store->load())->toBeNull()
            ->and($pinned->read('fixture.data'))->toBe(['value' => 'first']);
    } finally {
        removeBuildConsoleFixture($root);
    }
});
