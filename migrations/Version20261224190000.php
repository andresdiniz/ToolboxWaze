<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cria api_request_log (registro de cada request a /api/*)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE IF NOT EXISTS api_request_log (
                id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                created_at DATETIME NOT NULL,
                method VARCHAR(10) NOT NULL,
                path VARCHAR(255) NOT NULL,
                route VARCHAR(100) DEFAULT NULL,
                status_code SMALLINT UNSIGNED NOT NULL,
                duration_ms INT UNSIGNED NOT NULL,
                auth VARCHAR(20) NOT NULL,
                user_id BIGINT UNSIGNED DEFAULT NULL,
                user_label VARCHAR(180) DEFAULT NULL,
                ip VARCHAR(45) DEFAULT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                INDEX idx_api_log_created (created_at),
                INDEX idx_api_log_route (route, created_at),
                INDEX idx_api_log_status (status_code, created_at),
                INDEX idx_api_log_user (user_id, created_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS api_request_log');
    }
}
