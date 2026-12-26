<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\RadarMedidor;
use App\Entity\User;
use App\Message\EnviarEmailRadarVencido;
use App\Repository\RadarMedidorRepository;
use App\Repository\UserRepository;
use App\Service\EmailSender;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Envia UM e-mail resumo ao usuario com os radares que venceram no periodo
 * (somente das UFs a que ele tem acesso; a filtragem e feita no comando).
 *
 * Cada radar traz dois links:
 *   - Ver no site: pagina do radar no ToolboxWaze (/radares/{id})
 *   - Editor Waze: link cadastrado (radar_waze_link, senao radar_medidor.link_waze);
 *     sem link, abre o WME nas coordenadas do radar (nunca Google Maps).
 * O botao "Acessar o painel" aponta para a raiz do site (sem /admin).
 */
#[AsMessageHandler]
final class EnviarEmailRadarVencidoHandler
{
    public function __construct(
        private readonly EmailSender            $emailSender,
        private readonly RadarMedidorRepository $radarRepo,
        private readonly UserRepository         $userRepo,
        private readonly Connection             $db,
        private readonly LoggerInterface        $emailQueueLogger,
    ) {}

    public function __invoke(EnviarEmailRadarVencido $message): void
    {
        $context = [
            'user_id' => $message->userId,
            'radares' => count($message->radarIds),
        ];

        try {
            $user = $this->userRepo->find($message->userId);
            if (!$user instanceof User || !$user->isApproved()) {
                $this->emailQueueLogger->warning('EnviarEmailRadarVencido: usuario nao encontrado ou nao aprovado', $context);
                return;
            }

            /** @var list<RadarMedidor> $radares */
            $radares = $this->radarRepo->findBy(['id' => $message->radarIds]);
            if ($radares === []) {
                $this->emailQueueLogger->warning('EnviarEmailRadarVencido: nenhum radar encontrado', $context);
                return;
            }

            usort($radares, static fn (RadarMedidor $a, RadarMedidor $b): int =>
                [$a->getSiglaUf(), $a->getMunicipio(), $a->getLogradouro()]
                <=> [$b->getSiglaUf(), $b->getMunicipio(), $b->getLogradouro()]
            );

            $total = count($radares);

            $this->emailSender->send(
                $user->getEmail(),
                $user->getName() !== '' ? $user->getName() : $user->getEmail(),
                sprintf('[ToolboxWaze] %d radar(es) com validade vencida na semana', $total),
                $this->buildTemplate($radares, $user, $message->periodoInicio, $message->periodoFim)
            );

            $this->emailQueueLogger->info('Email radares_vencidos enviado', array_merge($context, [
                'destinatario' => $user->getEmail(),
            ]));
        } catch (\Throwable $e) {
            $this->emailQueueLogger->error('EnviarEmailRadarVencido: falha', array_merge($context, [
                'exception' => $e->getMessage(),
                'trace'     => $e->getTraceAsString(),
            ]));
            throw $e;
        }
    }

    /**
     * Links cadastrados no editor Waze (radar_waze_link), indexados por id do radar.
     *
     * @param list<RadarMedidor> $radares
     * @return array<int, string>
     */
    private function wazeLinksCadastrados(array $radares): array
    {
        $ids = array_map(static fn (RadarMedidor $r): int => (int) $r->getId(), $radares);

        $rows = $this->db->fetchAllAssociative(
            'SELECT radar_medidor_id, waze_link FROM radar_waze_link WHERE radar_medidor_id IN (?)',
            [$ids],
            [ArrayParameterType::INTEGER]
        );

        $links = [];
        foreach ($rows as $row) {
            $link = trim((string) $row['waze_link']);
            if ($link !== '') {
                $links[(int) $row['radar_medidor_id']] = $link;
            }
        }

        return $links;
    }

    /** Link do editor Waze: cadastrado > link_waze do radar > WME nas coordenadas. */
    private function linkEditor(RadarMedidor $radar, array $cadastrados): ?string
    {
        $candidatos = [
            $cadastrados[(int) $radar->getId()] ?? null,
            $radar->getLinkWaze(),
        ];

        foreach ($candidatos as $link) {
            $link = trim((string) $link);
            if ($link !== '' && preg_match('#^https?://#i', $link) === 1) {
                return $link;
            }
        }

        $lat = trim((string) $radar->getLatitude());
        $lon = trim((string) $radar->getLongitude());
        if (is_numeric($lat) && is_numeric($lon)) {
            return sprintf('https://www.waze.com/pt-BR/editor?env=row&lat=%s&lon=%s&zoom=17', $lat, $lon);
        }

        return null;
    }

    /** @param list<RadarMedidor> $radares */
    private function buildTemplate(array $radares, User $user, string $inicio, string $fim): string
    {
        $e = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES);

        $nome    = $e($user->getName() !== '' ? $user->getName() : $user->getEmail());
        $baseUrl = rtrim($this->emailSender->baseUrl(), '/');
        $de      = (new \DateTimeImmutable($inicio))->format('d/m/Y');
        $ate     = (new \DateTimeImmutable($fim))->modify('-1 day')->format('d/m/Y');
        $total   = count($radares);

        $cadastrados = $this->wazeLinksCadastrados($radares);
        $td          = 'padding:6px;border:1px solid #ddd';

        $linhas = '';
        foreach ($radares as $radar) {
            $site   = sprintf('%s/radares/%d', $baseUrl, (int) $radar->getId());
            $editor = $this->linkEditor($radar, $cadastrados);

            $links = sprintf('<a href="%s">Ver no site</a>', $e($site));
            if ($editor !== null) {
                $links .= sprintf(' &middot; <a href="%s">Editor Waze</a>', $e($editor));
            }

            $linhas .= sprintf(
                '<tr><td style="%1$s">%2$s</td><td style="%1$s">%3$s</td><td style="%1$s">%4$s</td><td style="%1$s">%5$s</td><td style="%1$s">%6$s</td></tr>',
                $td,
                $e($radar->getSiglaUf()),
                $e($radar->getMunicipio()),
                $e($radar->getLogradouro()),
                $e($radar->getDataValidade() ?? '-'),
                $links
            );
        }

        return <<<HTML
        <p>Olá, <strong>{$nome}</strong>!</p>
        <p><strong>{$total}</strong> radar(es) das suas UFs tiveram a validade vencida entre
           <strong>{$de}</strong> e <strong>{$ate}</strong>:</p>
        <table style="border-collapse:collapse;font-size:14px">
          <thead>
            <tr>
              <th style="{$td};text-align:left">UF</th>
              <th style="{$td};text-align:left">Município</th>
              <th style="{$td};text-align:left">Logradouro</th>
              <th style="{$td};text-align:left">Validade</th>
              <th style="{$td};text-align:left">Links</th>
            </tr>
          </thead>
          <tbody>{$linhas}</tbody>
        </table>
        <p>Por favor, atualize ou remova estes registros no sistema:</p>
        <p><a href="{$baseUrl}" target="_blank">Acessar o painel</a></p>
        <p>Esta é uma notificação automática do ToolboxWaze.</p>
        HTML;
    }
}
