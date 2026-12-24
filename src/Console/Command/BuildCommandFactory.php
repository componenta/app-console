<?php

declare(strict_types=1);

namespace Componenta\App\Console\Command;

use Componenta\App\Build\ApplicationBuildRunner;
use Componenta\App\Build\PreparedBuild;
use Componenta\App\Config\ConfigDefinitionInterface;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Stdlib\PathResolverInterface;
use RuntimeException;

final class BuildCommandFactory
{
    public function __invoke(ContainerValue $container): BuildCommand
    {
        return self::create($container->service(PathResolverInterface::class), $container->config->environment);
    }

    public static function create(PathResolverInterface $paths, ?Environment $environment = null): BuildCommand
    {
        return new BuildCommand(
            static fn (): PreparedBuild => ApplicationBuildRunner::build(
                $paths,
                static function () use ($paths): ConfigDefinitionInterface {
                    $definition = require $paths->resolve('config/config.php');
                    if (!$definition instanceof ConfigDefinitionInterface) {
                        throw new RuntimeException(sprintf(
                            'Config definition loader must return %s, got %s.',
                            ConfigDefinitionInterface::class,
                            get_debug_type($definition),
                        ));
                    }

                    return $definition;
                },
                $environment,
            ),
        );
    }
}
