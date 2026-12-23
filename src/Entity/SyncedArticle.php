<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Entity;

use CosminCondur\WordPressToSymfonyBundle\Content\Article;

/** Read model populated by the synchronization service. */
class SyncedArticle
{
    private string $source;
    private int $externalId;
    private string $slug;
    private int $parentId;
    private ?string $author;
    private \DateTimeImmutable $publishedAt;
    private string $title;
    private \DateTimeImmutable $updatedAt;
    private array $document;
    private array $original;
    private bool $visible;

    private function __construct() {}

    public function getSource(): string
    {
        return $this->source;
    }

    public function getExternalId(): int
    {
        return $this->externalId;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getParentId(): int
    {
        return $this->parentId;
    }

    public function getAuthor(): ?string
    {
        return $this->author;
    }

    public function getPublishedAt(): \DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function toArticle(): Article
    {
        return new Article(...($this->document + ['parentId' => $this->parentId]));
    }

    /** REST view payload after ACF reference filtering. */
    public function getOriginal(): array
    {
        return $this->original;
    }
}
