<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Indice para GET /api/wme/solicitacoes/alteracoes:
 *   WHERE solicitante_email = ? [AND atualizada_em > ?] ORDER BY atualizada_em
 *
 * Substitui o Q5 de Version20260726_PerformanceIndexes, que mirava a tabela
 * "solicitacao" (a real e "solicitacoes") e nunca foi criado.
 */
final class Version20261226230000 extends AbstractMigration
{
    private const INDEX = 'idx_solic_solicitante_atualizada';

    public function getDescription(): string
    {
        return 'Indice (solicitante_email, atualizada_em) em solicitacoes';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('solicitacoes')) {
            return;
        }

        if ($schema->getTable('solicitacoes')->hasIndex(self::INDEX)) {
            return;
        }

        $this->addSql(sprintf(
            'CREATE INDEX %s ON solicitacoes (solicitante_email, atualizada_em)',
            self::INDEX
        ));
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('solicitacoes') && $schema->getTable('solicitacoes')->hasIndex(self::INDEX)) {
            $this->addSql(sprintf('DROP INDEX %s ON solicitacoes', self::INDEX));
        }
    }
}
