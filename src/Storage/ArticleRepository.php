<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Storage;

use CosminCondur\WordPressToSymfonyBundle\Content\Article;

final readonly class ArticleRepository
{
    public function __construct(private \PDO $db) {}

    public function findBySlug(string $slug): ?Article
    {
        $statement = $this->db->prepare('SELECT document FROM articles WHERE visible = 1 AND slug = ?');
        $statement->execute([$slug]);
        $json = $statement->fetchColumn();

        return $json === false ? null : new Article(...json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return array{items: list<array>, total: int, pages: int, page: int} */
    public function search(string $query, int $page): array
    {
        $where = "FROM articles WHERE visible = 1 AND (instr(lower(title), lower(?)) OR instr(lower(slug), lower(?))
            OR instr(lower(json_extract(document, '$.author')), lower(?)))";
        $count = $this->db->prepare("SELECT COUNT(*) $where");
        $count->execute([$query, $query, $query]);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / 20));
        $page = max(1, min($pages, $page));

        $statement = $this->db->prepare("
            SELECT slug, title, updated_at, json_extract(document, '$.author') AS author,
                   json_extract(document, '$.authorId') AS author_id, json_extract(document, '$.categories[0]') AS category
            $where ORDER BY updated_at DESC, id DESC LIMIT 20 OFFSET ?
        ");
        $statement->execute([$query, $query, $query, ($page - 1) * 20]);
        $items = $statement->fetchAll(\PDO::FETCH_ASSOC);

        return compact('items', 'total', 'page', 'pages');
    }

    public function lastSync(): ?string
    {
        return $this->db->query('SELECT MAX(synced_at) FROM sync_log')->fetchColumn() ?: null;
    }
}
