<?php

declare(strict_types=1);

namespace Componenta\App\Boot;

use Componenta\App\Build\PreparedBuild;
use Componenta\App\ConfigKey as AppConfigKey;
use Componenta\App\Console\Build\ConsoleCommandBuilder;
use Componenta\App\Console\ConsoleCommandRegistryInterface;
use Componenta\Config\ContainerValue;

final class ConsoleBootloaderFactory
{
    public function __invoke(ContainerValue $container): ConsoleBootloader
    {
        $prepared = $container->findService(AppConfigKey::PREPARED_BUILD, PreparedBuild::class);

        return new ConsoleBootloader(
            $container->service(ConsoleCommandRegistryInterface::class),
            $prepared?->read(ConsoleCommandBuilder::ARTIFACT),
            requireCommandMap: $prepared?->isRequired(ConsoleCommandBuilder::ARTIFACT) ?? false,
        );
    }
}
