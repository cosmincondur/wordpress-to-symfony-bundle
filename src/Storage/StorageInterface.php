<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Storage;

use CosminCondur\WordPressToSymfonyBundle\Content\Article;

interface StorageInterface
{
    /**
     * Consume the whole snapshot before committing. A failed or simulated
     * import must leave the previous snapshot unchanged.
     *
     * @param iterable<int, array{article: Article, original: array}> $articles Keyed by WordPress post ID.
     * @return array{active:int, hidden:int}
     */
    public function replace(iterable $articles, bool $dryRun): array;
}
