<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the PostgreSQL article mirror and its synchronization state.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql(<<<'SQL'
            CREATE TABLE wordpress_sync_articles (
                source TEXT NOT NULL,
                external_id BIGINT NOT NULL,
                slug TEXT NOT NULL,
                title TEXT NOT NULL,
                updated_at TIMESTAMPTZ(0) NOT NULL,
                document JSONB NOT NULL,
                original JSONB NOT NULL,
                visible BOOLEAN NOT NULL,
                PRIMARY KEY (source, external_id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX wordpress_sync_active_slug ON wordpress_sync_articles (slug) WHERE visible');
        $this->addSql('CREATE INDEX wordpress_sync_latest ON wordpress_sync_articles (updated_at, external_id, source) WHERE visible');
        $this->addSql(<<<'SQL'
            CREATE TABLE wordpress_sync_state (
                source TEXT PRIMARY KEY,
                revision BIGINT NOT NULL DEFAULT 0,
                synced_at TIMESTAMPTZ(0)
            )
            SQL);
        $this->addSql("INSERT INTO wordpress_sync_state (source) VALUES ('wordpress')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE wordpress_sync_state');
        $this->addSql('DROP TABLE wordpress_sync_articles');
    }
}
