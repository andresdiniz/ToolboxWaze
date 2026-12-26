<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\RadarMedidor;
use App\Entity\User;
use App\Message\EnviarEmailRadarVencido;
use App\Repository\RadarMedidorRepository;
use App\Repository\UserRepository;
use App\Service\EmailSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Envia UM e-mail resumo ao usuario com os radares que venceram no periodo
 * (somente das UFs a que ele tem acesso; a filtragem e feita no comando).
 */
#[AsMessageHandler]
final class EnviarEmailRadarVencidoHandler
{
    public function __construct(
        private readonly EmailSender            $emailSender,
        private readonly RadarMedidorRepository $radarRepo,
        private readonly UserRepository         $userRepo,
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

    /** @param list<RadarMedidor> $radares */
    private function buildTemplate(array $radares, User $user, string $inicio, string $fim): string
    {
        $e = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES);

        $nome    = $e($user->getName() !== '' ? $user->getName() : $user->getEmail());
        $baseUrl = $this->emailSender->baseUrl();
        $de      = (new \DateTimeImmutable($inicio))->format('d/m/Y');
        $ate     = (new \DateTimeImmutable($fim))->modify('-1 day')->format('d/m/Y');
        $total   = count($radares);

        $linhas = '';
        foreach ($radares as $radar) {
            $linhas .= sprintf(
                '<tr><td style="padding:6px;border:1px solid #ddd">%s</td>'
                . '<td style="padding:6px;border:1px solid #ddd">%s</td>'
                . '<td style="padding:6px;border:1px solid #ddd">%s</td>'
                . '<td style="padding:6px;border:1px solid #ddd">%s</td></tr>',
                $e($radar->getSiglaUf()),
                $e($radar->getMunicipio()),
                $e($radar->getLogradouro()),
                $e($radar->getDataValidade() ?? '-')
            );
        }

        return <<<HTML
        <p>Olá, <strong>{$nome}</strong>!</p>
        <p><strong>{$total}</strong> radar(es) das suas UFs tiveram a validade vencida entre
           <strong>{$de}</strong> e <strong>{$ate}</strong>:</p>
        <table style="border-collapse:collapse;font-size:14px">
          <thead>
            <tr>
              <th style="padding:6px;border:1px solid #ddd;text-align:left">UF</th>
              <th style="padding:6px;border:1px solid #ddd;text-align:left">Município</th>
              <th style="padding:6px;border:1px solid #ddd;text-align:left">Logradouro</th>
              <th style="padding:6px;border:1px solid #ddd;text-align:left">Validade</th>
            </tr>
          </thead>
          <tbody>{$linhas}</tbody>
        </table>
        <p>Por favor, atualize ou remova estes registros no sistema:</p>
        <p><a href="{$baseUrl}/admin">Acessar o painel</a></p>
        <p>Esta é uma notificação automática do ToolboxWaze.</p>
        HTML;
    }
}
