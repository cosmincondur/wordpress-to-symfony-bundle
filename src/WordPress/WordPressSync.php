<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\WordPress;

use CosminCondur\WordPressToSymfonyBundle\Storage\ImportPolicy;
use CosminCondur\WordPressToSymfonyBundle\Storage\StorageInterface;

final readonly class WordPressSync
{
    /** @param array<string, WordPressClient> $collections */
    public function __construct(
        private WordPressClient $client,
        private ArticleMapper $mapper,
        private StorageInterface $storage,
        private array $collections = [],
    ) {}

    /** @return array{active:int, hidden:int} */
    public function run(bool $dryRun = false, bool $allowEmpty = false, int $maxHiddenPercent = 50, string $source = 'wordpress'): array
    {
        $policy = new ImportPolicy($source, $allowEmpty, $maxHiddenPercent);
        $client = $source === 'wordpress' ? $this->client : ($this->collections[$source]
            ?? throw new \InvalidArgumentException("Colecție WordPress neconfigurată: $source."));

        try {
            return $this->storage->replace($this->articles($client), $dryRun, $policy);
        } catch (CollectionChanged) {
            // Discard the partial snapshot and retry once from page one.
            return $this->storage->replace($this->articles($client), $dryRun, $policy);
        }
    }

    private function articles(WordPressClient $client): \Generator
    {
        foreach ($client->posts() as $id => ['post' => $post, 'attachments' => $files]) {
            try {
                $article = $this->mapper->map($post, $files);
            } catch (\UnexpectedValueException|\TypeError $error) {
                $reason = $error instanceof \UnexpectedValueException ? $error->getMessage() : 'Tip de câmp invalid.';
                throw new \RuntimeException("Articolul WordPress #$id: $reason", 0, $error);
            }
            yield $id => ['article' => $article, 'original' => $post];
        }
    }
}
