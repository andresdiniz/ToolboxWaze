<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'api_request_log: codigo/mensagem do erro, apelido e dispositivo WME; mascara tokens de confirmacao ja gravados.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE api_request_log
                ADD COLUMN IF NOT EXISTS error_code VARCHAR(60) DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS error_message VARCHAR(255) DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS apelido VARCHAR(60) DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS device_id INT DEFAULT NULL'
        );
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_api_log_error_code ON api_request_log (error_code, created_at)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_api_log_device ON api_request_log (device_id, created_at)');

        // O token do link de confirmacao nao deve ficar legivel no log.
        $this->addSql(
            "UPDATE api_request_log SET path = REGEXP_REPLACE(path, '/[a-fA-F0-9]{32,}', '/***')
             WHERE path LIKE '/api/wme/confirmar/%'"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_api_log_error_code ON api_request_log');
        $this->addSql('DROP INDEX IF EXISTS idx_api_log_device ON api_request_log');
        $this->addSql(
            'ALTER TABLE api_request_log
                DROP COLUMN IF EXISTS error_code,
                DROP COLUMN IF EXISTS error_message,
                DROP COLUMN IF EXISTS apelido,
                DROP COLUMN IF EXISTS device_id'
        );
    }
}
