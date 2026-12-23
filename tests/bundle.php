<?php

declare(strict_types=1);

use CosminCondur\WordPressToSymfonyBundle\Entity\SyncedArticle;
use CosminCondur\WordPressToSymfonyBundle\Entity\SyncState;
use CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository;
use CosminCondur\WordPressToSymfonyBundle\Storage\ImportPolicy;
use CosminCondur\WordPressToSymfonyBundle\Storage\StorageInterface;
use CosminCondur\WordPressToSymfonyBundle\WordPressToSymfonyBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Kernel;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/posts.php';
require __DIR__.'/database.php';

final class MemoryStorage implements StorageInterface
{
    public array $snapshot = [];

    public function replace(iterable $articles, bool $dryRun, ImportPolicy $policy = new ImportPolicy()): array
    {
        $items = iterator_to_array($articles);
        if (!$dryRun) {
            $policy->check(count($items), count(array_diff_key($this->snapshot, $items)), count($this->snapshot));
            $this->snapshot = $items;
        }

        return ['active' => count($items), 'hidden' => 0];
    }
}

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if ($this->environment !== 'custom') {
            yield new DoctrineBundle();
            yield new DoctrineMigrationsBundle();
        }
        yield new WordPressToSymfonyBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', []);
        $services = $container->services();
        $services->set('fixture.client', MockHttpClient::class)->public();
        if ($this->environment === 'postgresql') {
            $services->alias('http_client', 'fixture.client');
        }
        $config = [
            'endpoint' => 'https://cms.example.org/wp-json/wp/v2/tutorials',
            'http_client' => $this->environment === 'postgresql' ? 'http_client' : 'fixture.client',
            'collections' => ['pages' => ['endpoint' => 'https://cms.example.org/wp-json/wp/v2/pages']],
            'lock_path' => '%kernel.cache_dir%/sync.lock',
        ];
        if ($this->environment === 'custom') {
            $services->set(MemoryStorage::class, MemoryStorage::class)->public();
            $config['storage'] = MemoryStorage::class;
        } else {
            $doctrine = ['dbal' => ['charset' => 'UTF8', 'url' => '%env(WORDPRESS_TEST_DATABASE_URL)%']];
            if ($this->environment === 'orm') {
                $doctrine['orm'] = ['auto_mapping' => true, 'validate_xml_mapping' => true];
            }
            $container->extension('doctrine', $doctrine);
            $container->extension('doctrine_migrations', [
                'migrations_paths' => ['CosminCondur\\WordPressToSymfonyBundle\\Migrations' => dirname(__DIR__).'/migrations'],
            ]);
            $services->alias('fixture.repository', ArticleRepository::class)->public();
        }
        $container->extension('wordpress_to_symfony', $config);
    }
}

foreach (['postgresql', 'orm', 'custom'] as $mode) {
    $kernel = new TestKernel($mode, true);
    $app = new Application($kernel);
    $command = $app->find('wordpress:sync');
    $services = $kernel->getContainer();
    if ($mode !== 'custom') {
        $cleanup = prepareDatabase($services->get('doctrine.dbal.default_connection'));
    }
    $client = $services->get('fixture.client');
    $client->setResponseFactory(static function (string $method, string $url): MockResponse {
        if ($method !== 'GET' || !str_starts_with($url, 'https://cms.example.org/wp-json/wp/v2/tutorials?')) {
            throw new RuntimeException('Unexpected endpoint.');
        }

        return new MockResponse(json_encode([post(10)], JSON_THROW_ON_ERROR), [
            'response_headers' => ['X-WP-Total: 1', 'X-WP-TotalPages: 1'],
        ]);
    });

    foreach ([true, false] as $dryRun) {
        $tester = new CommandTester($dryRun ? $command : $app->find('app:wordpress:sync'));
        $tester->execute($dryRun ? ['--dry-run' => true] : []);
        if ($tester->getStatusCode() !== 0) {
            throw new RuntimeException($tester->getDisplay());
        }
        $article = $mode !== 'custom'
            ? $services->get('fixture.repository')->findBySlug('tutorial-10')
            : ($services->get(MemoryStorage::class)->snapshot[10]['article'] ?? null);
        if ($article?->slug !== ($dryRun ? null : 'tutorial-10')) {
            throw new RuntimeException('Unexpected snapshot after import.');
        }
    }

    echo "OK  Symfony Kernel, CLI, dry-run, alias and $mode storage\n";
    if ($mode === 'orm') {
        $em = $services->get('doctrine.orm.entity_manager');
        if (!$em->getClassMetadata(SyncedArticle::class)->isReadOnly
            || !$em->getClassMetadata(SyncState::class)->isReadOnly) {
            throw new RuntimeException('Expected read-only ORM entities.');
        }
        $record = $em->getRepository(SyncedArticle::class)->findOneBy(['slug' => 'tutorial-10', 'visible' => true]);
        $state = $em->find(SyncState::class, 'wordpress');
        if (!$record || $record->getExternalId() !== 10 || $record->getSource() !== 'wordpress'
            || $record->getOriginal()['id'] !== 10 || $record->toArticle() != $article
            || !$record->isVisible() || !$record->getUpdatedAt() instanceof DateTimeImmutable
            || $state?->getRevision() !== 1 || !$state->getSyncedAt() instanceof DateTimeImmutable) {
            throw new RuntimeException('ORM and DBAL returned different data.');
        }
        echo "OK  Doctrine XML entities, automatic discovery and DBAL data\n";
        $app->setAutoExit(false);
        $validator = new ApplicationTester($app);
        if ($validator->run(['command' => 'doctrine:schema:validate', '--verbose' => true]) !== 0) {
            throw new RuntimeException($validator->getDisplay());
        }
        echo "OK  Doctrine XML schema matches PostgreSQL migration\n";
    }
    if ($mode !== 'custom') {
        $requests = 0;
        $client->setResponseFactory(static function (string $method, string $url) use (&$requests, $mode): MockResponse {
            if ($mode === 'postgresql' && ++$requests === 1) {
                return new MockResponse('', ['http_code' => 503]);
            }
            if (!str_starts_with($url, 'https://cms.example.org/wp-json/wp/v2/pages?')) {
                throw new RuntimeException('Unexpected collection.');
            }

            return new MockResponse(json_encode([post(10, 'Page')], JSON_THROW_ON_ERROR), [
                'response_headers' => ['X-WP-Total: 1', 'X-WP-TotalPages: 1'],
            ]);
        });
        $repo = $services->get('fixture.repository');
        $tester = new CommandTester($command);
        $tester->execute(['--source' => 'pages']);
        if ($repo->findBySlug('tutorial-10', 'pages')?->title !== 'Page'
            || $repo->findBySlug('tutorial-10')?->title !== 'Primii pași' || !$repo->lastSync('pages')) {
            throw new RuntimeException('Sources must be independent.');
        }
        $client->setResponseFactory(new MockResponse('[]', [
            'response_headers' => ['X-WP-Total: 0', 'X-WP-TotalPages: 0'],
        ]));
        $tester->execute(['--source' => 'pages', '--allow-empty' => true]);
        if ($repo->search('', 1, 'pages')['total'] !== 0 || !$repo->findBySlug('tutorial-10')) {
            throw new RuntimeException('Unexpected removal in a different collection.');
        }
        echo "OK  Independent collections via CLI\n";
        $purge = new CommandTester($app->find('wordpress:purge-hidden'));
        foreach ([false, true] as $execute) {
            $purge->execute(['source' => 'pages', '--execute' => $execute]);
            $left = $services->get('doctrine.dbal.default_connection')->fetchOne(
                "SELECT COUNT(*) FROM wordpress_sync_articles WHERE source = 'pages'"
            );
            if ((int) $left !== ($execute ? 0 : 1) || !$repo->findBySlug('tutorial-10')) {
                throw new RuntimeException('Unexpected result after purging hidden posts.');
            }
        }
        echo "OK  Purge requires --execute and respects source\n";
        $cleanup();
    }
    $kernel->shutdown();
}
