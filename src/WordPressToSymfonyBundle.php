<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle;

use CosminCondur\WordPressToSymfonyBundle\Command\WordPressSyncCommand;
use CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository;
use CosminCondur\WordPressToSymfonyBundle\Storage\SQLiteStorage;
use CosminCondur\WordPressToSymfonyBundle\Storage\StorageInterface;
use CosminCondur\WordPressToSymfonyBundle\WordPress\ArticleMapper;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressClient;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressSync;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class WordPressToSymfonyBundle extends AbstractBundle
{
    protected string $extensionAlias = 'wordpress_to_symfony';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->scalarNode('endpoint')->isRequired()->cannotBeEmpty()->end()
            ->scalarNode('username')->defaultValue('')->end()
            ->scalarNode('password')->defaultValue('')->end()
            ->scalarNode('http_client')->defaultValue('http_client')->cannotBeEmpty()->end()
            ->scalarNode('storage')->defaultNull()->end()
            ->scalarNode('sqlite_path')->defaultValue('%kernel.project_dir%/var/wordpress.sqlite')->cannotBeEmpty()->end()
            ->scalarNode('lock_path')->defaultValue('%kernel.project_dir%/var/wordpress.lock')->cannotBeEmpty()->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $services = $configurator->services();
        $services->set(WordPressClient::class)->args([
            service($config['http_client']), $config['endpoint'], $config['username'], $config['password'],
        ]);
        $services->set(ArticleMapper::class);
        $storage = $config['storage'];
        if ($storage === null) {
            $storage = SQLiteStorage::class;
            $connection = 'wordpress_to_symfony.sqlite';
            $services->set($connection, \PDO::class)
                ->factory([SQLiteStorage::class, 'connect'])
                ->args([$config['sqlite_path']]);
            $services->set(SQLiteStorage::class)->args([service($connection)]);
            $services->set(ArticleRepository::class)->args([service($connection)]);
        }
        $services->alias(StorageInterface::class, $storage);
        $services->set(WordPressSync::class)->args([
            service(WordPressClient::class), service(ArticleMapper::class), service(StorageInterface::class),
        ]);
        $services->set(WordPressSyncCommand::class)
            ->args([service(WordPressSync::class), $config['lock_path']])
            ->tag('console.command');
    }
}
