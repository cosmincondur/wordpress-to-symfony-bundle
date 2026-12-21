<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Storage;

use CosminCondur\WordPressToSymfonyBundle\Content\Article;
use Doctrine\DBAL\Connection;

final readonly class ArticleRepository
{
    public function __construct(private Connection $db) {}

    public function findBySlug(string $slug): ?Article
    {
        $json = $this->db->fetchOne('SELECT document FROM wordpress_sync_articles WHERE visible AND slug = ?', [$slug]);

        return $json === false ? null : new Article(...json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return array{items: list<array>, total: int, pages: int, page: int} */
    public function search(string $query, int $page): array
    {
        $where = 'FROM wordpress_sync_articles WHERE visible';
        $params = [];
        if ($query !== '') {
            $where .= " AND (strpos(lower(title), lower(?)) > 0 OR strpos(lower(slug), lower(?)) > 0
                OR strpos(lower(document->>'author'), lower(?)) > 0)";
            $params = [$query, $query, $query];
        }
        $total = (int) $this->db->fetchOne("SELECT COUNT(*) $where", $params);
        $pages = max(1, (int) ceil($total / 20));
        $page = max(1, min($pages, $page));

        $items = $this->db->fetchAllAssociative("
            SELECT slug, title, updated_at, document->>'author' AS author,
                   (document->>'authorId')::bigint AS author_id, document->'categories'->>0 AS category
            $where ORDER BY updated_at DESC, external_id DESC, source DESC LIMIT 20 OFFSET ?
        ", [...$params, ($page - 1) * 20]);

        return compact('items', 'total', 'page', 'pages');
    }

    public function lastSync(): ?string
    {
        return $this->db->fetchOne("SELECT synced_at FROM wordpress_sync_state WHERE source = 'wordpress'") ?: null;
    }
}
