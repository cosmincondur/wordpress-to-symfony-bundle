<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Content;

final readonly class Article
{
    /**
     * @param list<string> $categories
     * @param list<string> $tags
     * @param array<string, list<array{id:?int, slug:?string, name:?string}>> $taxonomies
     * @param list<array> $media Cover, uploaded files and expanded gallery items.
     * @param array<string, mixed> $customFields
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $html,
        public string $excerptHtml,
        public string $publishedAt,
        public string $updatedAt,
        public ?string $author,
        public ?string $coverUrl,
        public array $categories,
        public array $tags,
        public ?int $authorId = null,
        public ?string $authorSlug = null,
        public ?string $authorBio = null,
        public ?string $authorAvatar = null,
        public ?string $authorUrl = null,
        public array $taxonomies = [],
        public array $customFields = [],
        public array $meta = [],
        public array $media = [],
        public int $parentId = 0,
    ) {}
}
