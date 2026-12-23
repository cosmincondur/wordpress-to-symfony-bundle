<?php

declare(strict_types=1);

use CosminCondur\WordPressToSymfonyBundle\Migrations\Version20261221070000;
use CosminCondur\WordPressToSymfonyBundle\Migrations\Version20261223090000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;

function testConnection(): Connection
{
    $url = getenv('WORDPRESS_TEST_DATABASE_URL') ?: throw new RuntimeException('Set WORDPRESS_TEST_DATABASE_URL to a dedicated PostgreSQL test database.');
    $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);

    return DriverManager::getConnection($params);
}

function migrate(Connection $db, bool $up, string $version = Version20261223090000::class): void
{
    $factory = DependencyFactory::fromConnection(
        new ConfigurationArray(['migrations' => [Version20261221070000::class, Version20261223090000::class]]),
        new ExistingConnection($db)
    );
    $factory->getMetadataStorage()->ensureInitialized();
    $target = new Version($up ? $version : '0');
    $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($target);
    $factory->getMigrator()->migrate($plan, new MigratorConfiguration());
}

function prepareDatabase(Connection $db): Closure
{
    $schema = 'wp_test_'.bin2hex(random_bytes(8));
    $db->executeStatement("CREATE SCHEMA $schema");
    $cleanup = static function () use ($db, $schema): void {
        static $done = false;
        if ($done) {
            return;
        }
        while ($db->isTransactionActive()) {
            $db->rollBack();
        }
        $db->executeStatement("DROP SCHEMA $schema CASCADE");
        $done = true;
    };
    register_shutdown_function($cleanup);
    $db->executeStatement("SET search_path TO $schema");
    migrate($db, true);
    return $cleanup;
}
