<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Mensagem Messenger: e-mail resumo de radares com validade vencida no periodo,
 * enviado a UM usuario com a lista dos radares das UFs a que ele tem acesso.
 *
 * Exemplo:
 *   $bus->dispatch(new EnviarEmailRadarVencido($userId, [10, 11, 12], '2026-12-21', '2026-12-28'));
 */
final class EnviarEmailRadarVencido
{
    /**
     * @param list<int> $radarIds      IDs dos RadarMedidor vencidos no periodo
     * @param string    $periodoInicio Y-m-d (inclusivo)
     * @param string    $periodoFim    Y-m-d (exclusivo)
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $radarIds,
        public readonly string $periodoInicio,
        public readonly string $periodoFim,
    ) {}
}
