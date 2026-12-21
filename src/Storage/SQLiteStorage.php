<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Storage;

final readonly class SQLiteStorage implements StorageInterface
{
    public function __construct(private \PDO $db) {}

    public static function connect(string $path): \PDO
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new \RuntimeException('Install pdo_sqlite or configure a custom wordpress_to_symfony.storage service.');
        }
        $db = new \PDO('sqlite:'.$path);
        $db->exec(file_get_contents(dirname(__DIR__, 2).'/resources/schema.sql'));

        return $db;
    }

    public function replace(iterable $articles, bool $dryRun): array
    {
        // Stage pages outside the write transaction, keeping the previous snapshot readable.
        $this->db->exec('CREATE TEMP TABLE incoming (
            external_id TEXT PRIMARY KEY, slug TEXT UNIQUE, title TEXT,
            updated_at TEXT, document TEXT, original TEXT
        )');
        try {
            $insert = $this->db->prepare('INSERT INTO incoming VALUES (?, ?, ?, ?, ?, ?)');
            $active = 0;
            foreach ($articles as $id => ['article' => $article, 'original' => $post]) {
                $insert->execute([
                    $id, $article->slug, $article->title, $article->updatedAt,
                    json_encode($article, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    json_encode($post, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
                ++$active;
            }
            $this->db->beginTransaction();
            $hidden = $this->db->exec("UPDATE articles SET visible = 0
                WHERE source = 'wordpress' AND visible = 1 AND external_id NOT IN (SELECT external_id FROM incoming)");
            // Free renamed slugs first, including when two posts swap slugs.
            $this->db->exec("UPDATE articles SET visible = 0
                WHERE source = 'wordpress' AND visible = 1 AND EXISTS (
                    SELECT 1 FROM incoming i WHERE i.external_id = articles.external_id AND i.slug <> articles.slug
                )");
            $this->db->exec("INSERT INTO articles (source, external_id, slug, title, updated_at, document, original, visible)
                SELECT 'wordpress', external_id, slug, title, updated_at, document, original, 1 FROM incoming WHERE true
                ON CONFLICT(source, external_id) DO UPDATE SET
                    slug = excluded.slug, title = excluded.title, updated_at = excluded.updated_at,
                    document = excluded.document, original = excluded.original, visible = 1
                WHERE articles.visible = 0 OR articles.document <> excluded.document OR articles.original <> excluded.original");
            $this->db->exec("INSERT OR REPLACE INTO sync_log VALUES ('wordpress', strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))");
            if ($dryRun) {
                $this->db->rollBack();
            } else {
                $this->db->commit();
            }

            return compact('active', 'hidden');
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        } finally {
            $this->db->exec('DROP TABLE temp.incoming');
        }
    }
}
