<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tabela scheduler_job_run: historico de execucoes dos comandos app:* (visivel no admin).
 */
final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cria scheduler_job_run (historico de execucoes de comandos)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE IF NOT EXISTS scheduler_job_run (
                id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                command VARCHAR(150) NOT NULL,
                input VARCHAR(500) NOT NULL,
                origem VARCHAR(20) NOT NULL,
                status VARCHAR(20) NOT NULL,
                exit_code SMALLINT DEFAULT NULL,
                started_at DATETIME NOT NULL,
                finished_at DATETIME DEFAULT NULL,
                duration_ms INT UNSIGNED DEFAULT NULL,
                memory_peak_mb DOUBLE PRECISION DEFAULT NULL,
                error LONGTEXT DEFAULT NULL,
                INDEX idx_job_run_started (started_at),
                INDEX idx_job_run_command (command, started_at),
                INDEX idx_job_run_status (status),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS scheduler_job_run');
    }
}
