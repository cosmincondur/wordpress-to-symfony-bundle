<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\WordPress;

use CosminCondur\WordPressToSymfonyBundle\Storage\StorageInterface;

final readonly class WordPressSync
{
    public function __construct(
        private WordPressClient $client,
        private ArticleMapper $mapper,
        private StorageInterface $storage,
    ) {}

    /** @return array{active:int, hidden:int} */
    public function run(bool $dryRun = false): array
    {
        return $this->storage->replace($this->articles(), $dryRun);
    }

    private function articles(): \Generator
    {
        foreach ($this->client->posts() as $id => ['post' => $post, 'attachments' => $files]) {
            yield $id => ['article' => $this->mapper->map($post, $files), 'original' => $post];
        }
    }
}
