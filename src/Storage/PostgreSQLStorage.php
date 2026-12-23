<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Storage;

use Doctrine\DBAL\Connection;

final readonly class PostgreSQLStorage implements StorageInterface
{
    private const BATCH_SIZE = 100;
    private const BATCH_BYTES = 2 * 1024 * 1024;

    public function __construct(private Connection $db) {}

    public function replace(iterable $articles, bool $dryRun, ImportPolicy $policy = new ImportPolicy()): array
    {
        $source = $policy->source;
        $revision = $this->db->fetchOne('SELECT revision FROM wordpress_sync_state WHERE source = ?', [$source]);

        // Finish the remote requests before taking a database lock. Spill large snapshots to disk.
        $snapshot = new \SplTempFileObject();
        $active = 0;
        foreach ($articles as $id => ['article' => $article, 'original' => $post]) {
            $line = json_encode(['external_id' => $id, 'document' => $article, 'original' => $post], JSON_THROW_ON_ERROR)."\n";
            if ($snapshot->fwrite($line) !== strlen($line)) {
                throw new \RuntimeException('Could not buffer the complete WordPress snapshot.');
            }
            ++$active;
        }

        $this->db->beginTransaction();
        try {
            // A second worker may have finished while this worker was downloading pages.
            if ($revision === false) {
                $this->db->executeStatement(
                    'INSERT INTO wordpress_sync_state (source) VALUES (?) ON CONFLICT DO NOTHING', [$source]
                );
                $revision = 0;
            }
            $claimed = $this->db->executeStatement(
                'UPDATE wordpress_sync_state SET revision = revision + 1, synced_at = CURRENT_TIMESTAMP
                 WHERE source = ? AND revision = ?', [$source, $revision]
            );
            if ($claimed !== 1) {
                throw new \RuntimeException('Another import replaced the snapshot. Retry synchronization.');
            }

            $this->stage($snapshot, $active);
            $conflict = $this->db->fetchAssociative(<<<'SQL'
                SELECT min(external_id) AS first_id, max(external_id) AS last_id
                FROM wordpress_sync_incoming
                GROUP BY document->>'slug', document->>'parentId'
                HAVING count(*) > 1 LIMIT 1
                SQL);
            if ($conflict) {
                throw new \RuntimeException("Articolele WordPress #{$conflict['first_id']} și #{$conflict['last_id']} au același slug și părinte.");
            }
            $previous = (int) $this->db->fetchOne(
                'SELECT count(*) FROM wordpress_sync_articles WHERE source = ? AND visible', [$source]
            );
            $hidden = $this->db->executeStatement(<<<'SQL'
                UPDATE wordpress_sync_articles a SET visible = FALSE
                WHERE a.source = ? AND a.visible AND NOT EXISTS (
                    SELECT 1 FROM wordpress_sync_incoming i WHERE i.external_id = a.external_id
                )
                SQL, [$source]);
            if (!$dryRun) {
                $policy->check($active, $hidden, $previous);
            }
            // Release old paths first so two posts can exchange slugs or parents.
            $this->db->executeStatement(<<<'SQL'
                UPDATE wordpress_sync_articles a SET visible = FALSE
                FROM wordpress_sync_incoming i
                WHERE a.source = ? AND a.visible AND a.external_id = i.external_id
                    AND (a.slug <> i.document->>'slug' OR a.parent_id <> (i.document->>'parentId')::bigint)
                SQL, [$source]);
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO wordpress_sync_articles AS a
                    (source, external_id, slug, parent_id, title, author, published_at, updated_at, document, original, visible)
                SELECT ?, external_id, document->>'slug', (document->>'parentId')::bigint,
                       document->>'title', document->>'author', (document->>'publishedAt')::timestamptz,
                       (document->>'updatedAt')::timestamptz, document, original, TRUE
                FROM wordpress_sync_incoming
                ON CONFLICT (source, external_id) DO UPDATE SET
                    slug = excluded.slug, parent_id = excluded.parent_id, title = excluded.title,
                    author = excluded.author, published_at = excluded.published_at, updated_at = excluded.updated_at,
                    document = excluded.document, original = excluded.original, visible = TRUE
                WHERE NOT a.visible OR a.document <> excluded.document OR a.original <> excluded.original
                SQL, [$source]);
            $this->db->executeStatement('DROP TABLE pg_temp.wordpress_sync_incoming');
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }

        if ($dryRun) {
            $this->db->rollBack();
        } else {
            $this->db->commit();
        }

        return compact('active', 'hidden');
    }

    public function purgeHidden(string $source, bool $execute = false): int
    {
        $where = 'FROM wordpress_sync_articles WHERE source = ? AND NOT visible';
        if (!$execute) {
            return (int) $this->db->fetchOne("SELECT count(*) $where", [$source]);
        }

        return $this->db->transactional(function () use ($source, $where): int {
            // Invalidate snapshots that started downloading before this purge.
            $this->db->executeStatement(
                'UPDATE wordpress_sync_state SET revision = revision + 1 WHERE source = ?', [$source]
            );

            return $this->db->executeStatement("DELETE $where", [$source]);
        });
    }

    private function stage(\SplTempFileObject $snapshot, int $expected): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TEMP TABLE wordpress_sync_incoming (
                external_id BIGINT PRIMARY KEY, document JSONB NOT NULL, original JSONB NOT NULL
            ) ON COMMIT DROP
            SQL);
        $insert = $this->db->prepare(<<<'SQL'
            INSERT INTO wordpress_sync_incoming
            SELECT * FROM jsonb_to_recordset(CAST(? AS JSONB))
                AS incoming(external_id BIGINT, document JSONB, original JSONB)
            SQL);
        $snapshot->rewind();
        $inserted = 0;
        while (!$snapshot->eof()) {
            $rows = [];
            $bytes = 0;
            while (!$snapshot->eof() && count($rows) < self::BATCH_SIZE && $bytes < self::BATCH_BYTES) {
                $line = $snapshot->fgets();
                if ($line !== '') {
                    $rows[] = $line;
                    $bytes += strlen($line);
                }
            }
            if ($rows) {
                $insert->bindValue(1, '['.implode(',', $rows).']');
                $inserted += $insert->executeStatement();
            }
        }
        if ($inserted !== $expected) {
            throw new \RuntimeException('Incomplete WordPress snapshot.');
        }
    }
}
