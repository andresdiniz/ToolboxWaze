<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cria notificacao_evento e notificacao_envio_email (se nao existirem)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS notificacao_evento (
            id INT AUTO_INCREMENT NOT NULL,
            criado_por_id INT DEFAULT NULL,
            type VARCHAR(64) NOT NULL,
            title VARCHAR(180) NOT NULL,
            body LONGTEXT NOT NULL,
            link VARCHAR(500) DEFAULT NULL,
            entidade_tipo VARCHAR(40) DEFAULT NULL,
            entidade_id INT DEFAULT NULL,
            criado_em DATETIME NOT NULL,
            INDEX idx_notif_evento_tipo (type),
            INDEX idx_notif_evento_entidade (entidade_tipo, entidade_id),
            INDEX IDX_NOTIF_EVENTO_CRIADOR (criado_por_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE IF NOT EXISTS notificacao_envio_email (
            id INT AUTO_INCREMENT NOT NULL,
            evento_id INT NOT NULL,
            user_id INT NOT NULL,
            email VARCHAR(180) NOT NULL,
            status VARCHAR(20) NOT NULL,
            attempts INT NOT NULL,
            ultimo_erro VARCHAR(500) DEFAULT NULL,
            criado_em DATETIME NOT NULL,
            enviado_em DATETIME DEFAULT NULL,
            proxima_tentativa_em DATETIME DEFAULT NULL,
            INDEX IDX_NOTIF_ENVIO_EVENTO (evento_id),
            INDEX IDX_NOTIF_ENVIO_USER (user_id),
            INDEX idx_notif_envio_estado (status, proxima_tentativa_em),
            UNIQUE INDEX UNIQ_NOTIF_ENVIO_EVENTO_USER (evento_id, user_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS notificacao_envio_email');
        $this->addSql('DROP TABLE IF EXISTS notificacao_evento');
    }
}
