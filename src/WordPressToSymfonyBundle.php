<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle;

use CosminCondur\WordPressToSymfonyBundle\Command\PurgeHiddenCommand;
use CosminCondur\WordPressToSymfonyBundle\Command\WordPressSyncCommand;
use CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository;
use CosminCondur\WordPressToSymfonyBundle\Storage\PostgreSQLStorage;
use CosminCondur\WordPressToSymfonyBundle\Storage\StorageInterface;
use CosminCondur\WordPressToSymfonyBundle\WordPress\ArticleMapper;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressClient;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressSync;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class WordPressToSymfonyBundle extends AbstractBundle
{
    protected string $extensionAlias = 'wordpress_to_symfony';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->scalarNode('endpoint')->defaultValue('%env(WORDPRESS_API_URL)%')->cannotBeEmpty()->end()
            ->arrayNode('collections')->normalizeKeys(false)->useAttributeAsKey('name')
                ->arrayPrototype()->children()
                    ->scalarNode('endpoint')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('username')->defaultValue('')->end()
                    ->scalarNode('password')->defaultValue('')->end()
                ->end()->end()
            ->end()
            ->scalarNode('username')->defaultValue('')->end()
            ->scalarNode('password')->defaultValue('')->end()
            ->scalarNode('http_client')->defaultValue('http_client')->cannotBeEmpty()->end()
            ->scalarNode('storage')->defaultNull()->end()
            ->scalarNode('connection')->defaultValue('doctrine.dbal.default_connection')->cannotBeEmpty()->end()
            ->scalarNode('lock_path')->defaultValue('%kernel.project_dir%/var/wordpress.lock')->cannotBeEmpty()->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $services = $configurator->services();
        $http = service($config['http_client']);
        if ($config['http_client'] === 'http_client') {
            $services->set('wordpress.retry_strategy', GenericRetryStrategy::class)->args([[502, 503, 504], 500]);
            $services->set('wordpress.http_client', RetryableHttpClient::class)
                ->args([$http, service('wordpress.retry_strategy'), 2]);
            $http = service('wordpress.http_client');
        }
        $services->set(WordPressClient::class)->args([
            $http, $config['endpoint'], $config['username'], $config['password'],
        ]);
        $collections = [];
        foreach ($config['collections'] as $name => $collection) {
            if ($name === 'wordpress' || !is_string($name) || !preg_match('/^[a-z][a-z0-9_-]*$/D', $name)) {
                throw new \InvalidArgumentException("Invalid or reserved collection name: $name.");
            }
            $id = WordPressClient::class.'.'.$name;
            $services->set($id, WordPressClient::class)->args([
                $http, $collection['endpoint'], $collection['username'], $collection['password'],
            ]);
            $collections[$name] = service($id);
        }
        $services->set(ArticleMapper::class);
        $storage = $config['storage'];
        if ($storage === null) {
            $storage = PostgreSQLStorage::class;
            $connection = service($config['connection']);
            $services->set(PostgreSQLStorage::class)->args([$connection]);
            $services->set(ArticleRepository::class)->args([$connection]);
            $services->set(PurgeHiddenCommand::class)
                ->args([service(PostgreSQLStorage::class)])
                ->tag('console.command');
        }
        $services->alias(StorageInterface::class, $storage);
        $services->set(WordPressSync::class)->args([
            service(WordPressClient::class), service(ArticleMapper::class), service(StorageInterface::class), $collections,
        ]);
        $services->set(WordPressSyncCommand::class)
            ->args([service(WordPressSync::class), $config['lock_path']])
            ->tag('console.command');
    }
}
