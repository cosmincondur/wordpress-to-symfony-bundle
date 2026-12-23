<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Scope article paths by source and parent, and list articles by publication date.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql('ALTER TABLE wordpress_sync_articles ADD parent_id BIGINT, ADD published_at TIMESTAMPTZ(0), ADD author TEXT');
        $this->addSql(<<<'SQL'
            UPDATE wordpress_sync_articles SET parent_id = COALESCE((original->>'parent')::bigint, 0),
                published_at = COALESCE((document->>'publishedAt')::timestamptz, updated_at),
                author = document->>'author'
            SQL);
        $this->addSql('ALTER TABLE wordpress_sync_articles ALTER parent_id SET NOT NULL, ALTER published_at SET NOT NULL');
        $this->addSql('DROP INDEX wordpress_sync_active_slug');
        $this->addSql('CREATE UNIQUE INDEX wordpress_sync_active_slug ON wordpress_sync_articles (source, slug, parent_id) WHERE visible');
        $this->addSql('DROP INDEX wordpress_sync_latest');
        $this->addSql('CREATE INDEX wordpress_sync_latest ON wordpress_sync_articles (source, published_at, external_id) WHERE visible');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne(
            'SELECT 1 FROM wordpress_sync_articles WHERE visible GROUP BY slug HAVING count(*) > 1 LIMIT 1'
        ), 'Resolve duplicate visible slugs before restoring global uniqueness.');
        $this->addSql('DROP INDEX wordpress_sync_active_slug');
        $this->addSql('CREATE UNIQUE INDEX wordpress_sync_active_slug ON wordpress_sync_articles (slug) WHERE visible');
        $this->addSql('DROP INDEX wordpress_sync_latest');
        $this->addSql('CREATE INDEX wordpress_sync_latest ON wordpress_sync_articles (updated_at, external_id, source) WHERE visible');
        $this->addSql('ALTER TABLE wordpress_sync_articles DROP parent_id, DROP published_at, DROP author');
    }
}
