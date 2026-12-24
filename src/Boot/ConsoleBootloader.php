<?php

declare(strict_types=1);

namespace Componenta\App\Boot;

use Componenta\App\Boot\Target\ConsoleBootTargetInterface;
use Componenta\App\Console\Build\ConsoleCommandBuilder;
use Componenta\App\Console\ConfigKey as ConsoleConfigKey;
use Componenta\App\Console\ConsoleCommandRegistryInterface;
use Componenta\App\Scope;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Reflection\Reflection;
use Componenta\Scope\Scopes;
use RuntimeException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

/**
 * Bootloader for console command registration.
 *
 * Explicit and discovered commands follow the same registration path in every
 * environment. Production discovery may be backed by a verified class snapshot.
 */
final class ConsoleBootloader implements BootloaderInterface
{
    use ScopedBootloaderSupport;

    /** @var array<non-empty-string, bool>|null */
    private readonly ?array $commandMap;

    /** @param array<array-key, mixed>|null $commandMap */
    public function __construct(
        private readonly ConsoleCommandRegistryInterface $commands,
        ?array $commandMap = null,
        bool $requireCommandMap = false,
    ) {
        $this->commandMap = self::snapshotMap($commandMap);
        if ($requireCommandMap && $this->commandMap === null) {
            throw new RuntimeException(sprintf('Required build artifact "%s" contains an invalid console command map.', ConsoleCommandBuilder::ARTIFACT));
        }
    }

    public Scopes $scopes {
        get => Scopes::of(Scope::CLI);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function boot(BootContext $context): void
    {
        $app = $context->target(ConsoleBootTargetInterface::class);

        foreach ($this->configuredCommandIds($context) as $entryId) {
            $command = $context->container->service($entryId, Command::class);

            $this->commands->register($app, $command);
        }

        $discovered = $this->discoveredClasses($context);

        if ($discovered === null) {
            return;
        }

        foreach ($discovered as $class) {
            if ($this->commands->hasClass($class->fullyQualifiedName)) {
                continue;
            }

            if (($this->commandMap[$class->fullyQualifiedName] ?? true) === false) {
                continue;
            }
            $reflection = $class->reflector;
            $asCommand = Reflection::getFirstMetadata($reflection, AsCommand::class);

            if ($asCommand === null) {
                continue;
            }

            $command = $context->container->service($class->fullyQualifiedName, Command::class);

            $aliases = explode('|', $asCommand->name);
            $name = array_shift($aliases);
            if ($name === '') {
                $command->setHidden(true);
                $name = array_shift($aliases);
            }
            if ($name === null || $name === '') {
                throw new RuntimeException(sprintf('Missing console command name for %s.', $class->fullyQualifiedName));
            }
            $command->setName($name);
            $uniqueAliases = [];
            foreach ([...$command->getAliases(), ...$aliases] as $alias) {
                if (!is_string($alias)) {
                    throw new RuntimeException(sprintf('Aliases for command "%s" must be strings.', $name));
                }
                $uniqueAliases[$alias] = $alias;
            }
            $command->setAliases(array_values($uniqueAliases));

            if ($asCommand->description !== null) {
                $command->setDescription($asCommand->description);
            }

            if ($asCommand->help !== null) {
                $command->setHelp($asCommand->help);
            }

            if ($asCommand->usages !== []) {
                $commandName = $command->getName()
                    ?? throw new RuntimeException(sprintf('Missing console command name for %s.', $class->fullyQualifiedName));
                foreach ($asCommand->usages as $usage) {
                    $normalized = str_starts_with($usage, $commandName) ? $usage : $commandName . ' ' . $usage;
                    if (!in_array($normalized, $command->getUsages(), true)) {
                        $command->addUsage($usage);
                    }
                }
            }

            $this->commands->register($app, $command);
        }
    }

    /**
     * @return list<non-empty-string>
     */
    private function configuredCommandIds(BootContext $context): array
    {
        $commands = $context->container->config->array(ConsoleConfigKey::COMMANDS, []);
        $seen = [];
        $result = [];

        foreach ($commands as $entryId) {
            if (!is_string($entryId) || $entryId === '') {
                throw new RuntimeException('Console command entry id must be a non-empty string.');
            }

            if (isset($seen[$entryId])) {
                continue;
            }

            $seen[$entryId] = true;
            $result[] = $entryId;
        }

        return $result;
    }

    /**
     * ConfigFactory registers the source iterator or verified production
     * snapshot as a shared dependency. With no discovery definition there is
     * nothing to attribute-scan and registration is skipped.
     */
    private function discoveredClasses(BootContext $context): ?ClassIteratorInterface
    {
        $c = $context->container;

        return $c->findService(ClassIteratorInterface::class);
    }

    /**
     * Copy values without retaining caller-owned references. Reject the entire map
     * if any entry is invalid.
     *
     * @param array<array-key, mixed>|null $map
     * @return array<non-empty-string, bool>|null
     */
    private static function snapshotMap(?array $map): ?array
    {
        if ($map === null) {
            return null;
        }
        $snapshot = [];
        foreach ($map as $class => $isCommand) {
            if (!is_string($class) || $class === '' || !is_bool($isCommand)) {
                return null;
            }
            $snapshot[$class] = $isCommand;
        }
        return $snapshot;
    }
}
