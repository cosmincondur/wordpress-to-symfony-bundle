<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Entity;

class SyncState
{
    private string $source;
    private int $revision;
    private ?\DateTimeImmutable $syncedAt;

    private function __construct() {}

    public function getSource(): string
    {
        return $this->source;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getSyncedAt(): ?\DateTimeImmutable
    {
        return $this->syncedAt;
    }
}
