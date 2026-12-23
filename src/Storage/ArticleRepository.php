<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Storage;

use CosminCondur\WordPressToSymfonyBundle\Content\Article;
use Doctrine\DBAL\Connection;

final readonly class ArticleRepository
{
    public function __construct(private Connection $db) {}

    public function findBySlug(string $slug, string $source = 'wordpress', ?int $parentId = null): ?Article
    {
        $sql = 'SELECT document, parent_id FROM wordpress_sync_articles WHERE visible AND source = ? AND slug = ?';
        $params = [$source, $slug];
        if ($parentId !== null) {
            $sql .= ' AND parent_id = ?';
            $params[] = $parentId;
        }
        $rows = $this->db->fetchAllAssociative($sql.' LIMIT 2', $params);
        if (count($rows) > 1) {
            throw new \UnexpectedValueException('Slug ambiguu. Specifică parentId.');
        }
        if (!$rows) {
            return null;
        }
        $document = json_decode($rows[0]['document'], true, 512, JSON_THROW_ON_ERROR);

        return new Article(...($document + ['parentId' => (int) $rows[0]['parent_id']]));
    }

    /** @return array{items: list<array>, total: int, pages: int, page: int} */
    public function search(string $query, int $page, string $source = 'wordpress'): array
    {
        $where = 'FROM wordpress_sync_articles WHERE visible AND source = ?';
        $params = [$source];
        if ($query !== '') {
            $where .= " AND (strpos(lower(title), lower(?)) > 0 OR strpos(lower(slug), lower(?)) > 0
                OR strpos(lower(author), lower(?)) > 0)";
            $params = [$source, $query, $query, $query];
        }
        $total = (int) $this->db->fetchOne("SELECT COUNT(*) $where", $params);
        $pages = max(1, (int) ceil($total / 20));
        $page = max(1, min($pages, $page));

        $items = $this->db->fetchAllAssociative("
            SELECT external_id, slug, parent_id, title, published_at, updated_at, author,
                   (document->>'authorId')::bigint AS author_id, document->'categories'->>0 AS category
            $where ORDER BY published_at DESC, external_id DESC LIMIT 20 OFFSET ?
        ", [...$params, ($page - 1) * 20]);

        return compact('items', 'total', 'page', 'pages');
    }

    public function lastSync(string $source = 'wordpress'): ?string
    {
        return $this->db->fetchOne('SELECT synced_at FROM wordpress_sync_state WHERE source = ?', [$source]) ?: null;
    }
}
