<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Consentimento de telemetria por dispositivo WME (LGPD).
 * Padrao 0 (nao consentido): dispositivos existentes so passam a enviar telemetria
 * depois de o usuario aceitar no userscript.
 */
final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'wme_dispositivo: telemetria_consentida e telemetria_consentimento_em';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('wme_dispositivo')) {
            return;
        }

        $table = $schema->getTable('wme_dispositivo');

        if (!$table->hasColumn('telemetria_consentida')) {
            $this->addSql('ALTER TABLE wme_dispositivo ADD telemetria_consentida TINYINT(1) DEFAULT 0 NOT NULL');
        }

        if (!$table->hasColumn('telemetria_consentimento_em')) {
            $this->addSql('ALTER TABLE wme_dispositivo ADD telemetria_consentimento_em DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('wme_dispositivo')) {
            return;
        }

        $table = $schema->getTable('wme_dispositivo');

        if ($table->hasColumn('telemetria_consentimento_em')) {
            $this->addSql('ALTER TABLE wme_dispositivo DROP COLUMN telemetria_consentimento_em');
        }

        if ($table->hasColumn('telemetria_consentida')) {
            $this->addSql('ALTER TABLE wme_dispositivo DROP COLUMN telemetria_consentida');
        }
    }
}
