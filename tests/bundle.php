<?php

declare(strict_types=1);

use CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository;
use CosminCondur\WordPressToSymfonyBundle\Storage\StorageInterface;
use CosminCondur\WordPressToSymfonyBundle\WordPressToSymfonyBundle;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Kernel;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/posts.php';

final class MemoryStorage implements StorageInterface
{
    public array $snapshot = [];

    public function replace(iterable $articles, bool $dryRun): array
    {
        $items = iterator_to_array($articles);
        if (!$dryRun) {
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
        yield new WordPressToSymfonyBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['http_client' => []]);
        $services = $container->services();
        $services->set('fixture.client', MockHttpClient::class)->public();
        $config = [
            'endpoint' => 'https://cms.example.org/wp-json/wp/v2/tutorials',
            'http_client' => 'fixture.client',
            'sqlite_path' => ':memory:',
            'lock_path' => '%kernel.cache_dir%/sync.lock',
        ];
        if ($this->environment === 'custom') {
            $services->set(MemoryStorage::class, MemoryStorage::class)->public();
            $config['storage'] = MemoryStorage::class;
        } else {
            $services->alias('fixture.repository', ArticleRepository::class)->public();
        }
        $container->extension('wordpress_to_symfony', $config);
    }
}

foreach (['sqlite', 'custom'] as $mode) {
    $kernel = new TestKernel($mode, true);
    $app = new Application($kernel);
    $command = $app->find('wordpress:sync');
    $services = $kernel->getContainer();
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
        $article = $mode === 'sqlite'
            ? $services->get('fixture.repository')->findBySlug('tutorial-10')
            : ($services->get(MemoryStorage::class)->snapshot[10]['article'] ?? null);
        if ($article?->slug !== ($dryRun ? null : 'tutorial-10')) {
            throw new RuntimeException('Unexpected snapshot after import.');
        }
    }

    echo "OK  Symfony Kernel, CLI, dry-run, alias and $mode storage\n";
    $kernel->shutdown();
}
