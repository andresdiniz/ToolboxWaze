<?php

declare(strict_types=1);

namespace App\Scheduler\Command;

use App\Message\EnviarEmailRadarVencido;
use App\Repository\RadarMedidorRepository;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Verifica radares com data de validade vencida há mais de N dias e dispara
 * e-mail de aviso via Messenger, SOMENTE para os usuários aprovados com acesso
 * à UF de cada radar (mesma regra de UserRepository::findApprovedComAcessoUf):
 *   - ROLE_ADMIN e ROLE_GLOBAL_CHAMP: todas as UFs
 *   - PERM_RADARES com allowedUfs nulo: todas as UFs
 *   - PERM_RADARES com allowedUfs contendo a UF: apenas essas UFs
 *
 * Ideal para rodar como cron diário:
 *   0 8 * * * php /caminho/bin/console app:notificar-radares-vencidos
 *
 * USO MANUAL:
 *   # Simulação (dry-run) — lista radares sem disparar e-mails
 *   php bin/console app:notificar-radares-vencidos --dry-run
 *
 *   # Execução real
 *   php bin/console app:notificar-radares-vencidos
 *
 *   # Alterar o limite de dias (padrão: 30)
 *   php bin/console app:notificar-radares-vencidos --dias=45
 */
#[AsCommand(
    name: 'app:notificar-radares-vencidos',
    description: 'Notifica usuários com acesso à UF sobre radares com validade vencida há mais de N dias',
)]
final class NotificarRadaresVencidosCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface    $bus,
        private readonly RadarMedidorRepository $radarRepo,
        private readonly UserRepository         $userRepo,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dias',    null, InputOption::VALUE_REQUIRED, 'Dias mínimos após vencimento', 30)
            ->addOption('dry-run', null, InputOption::VALUE_NONE,     'Lista sem disparar e-mails')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dias   = (int) $input->getOption('dias');
        $dryRun = (bool) $input->getOption('dry-run');

        $corte  = new \DateTimeImmutable("-{$dias} days");

        $radares = $this->radarRepo->findVencidosAntesDe($corte);

        if (empty($radares)) {
            $io->success("Nenhum radar vencido há mais de {$dias} dias encontrado.");
            return Command::SUCCESS;
        }

        // Agrupa os radares por UF
        $porUf   = [];
        $semUf   = 0;
        foreach ($radares as $radar) {
            $uf = strtoupper(trim((string) $radar->getSiglaUf()));
            if ($uf === '') {
                ++$semUf;
                continue;
            }
            $porUf[$uf][] = $radar;
        }

        if ($semUf > 0) {
            $io->warning("{$semUf} radar(es) vencido(s) sem UF foram ignorados.");
        }

        ksort($porUf);

        $io->section(sprintf(
            '%d radar(es) vencido(s) em %d UF(s) • dry-run: %s',
            count($radares) - $semUf,
            count($porUf),
            $dryRun ? 'SIM' : 'NÃO'
        ));

        $rows  = [];
        $total = 0;

        foreach ($porUf as $uf => $radaresUf) {
            $usuarios = $this->userRepo->findApprovedComAcessoUf($uf);

            if (empty($usuarios)) {
                $io->note(sprintf('UF %s: %d radar(es) vencido(s), mas nenhum usuário com acesso.', $uf, count($radaresUf)));
                continue;
            }

            foreach ($radaresUf as $radar) {
                $codigo  = method_exists($radar, 'getCodigo') ? $radar->getCodigo() : '#' . $radar->getId();
                $dataFim = (method_exists($radar, 'getDataFim') && $radar->getDataFim())
                    ? $radar->getDataFim()->format('d/m/Y')
                    : '-';

                foreach ($usuarios as $usuario) {
                    if (!$dryRun) {
                        try {
                            $this->bus->dispatch(new EnviarEmailRadarVencido($radar->getId(), $usuario->getId()));
                            $status = '✅ despachado';
                        } catch (\Throwable $e) {
                            $status = '❌ ' . $e->getMessage();
                        }
                    } else {
                        $status = '🔍 dry-run';
                    }

                    $rows[] = [$uf, $codigo, $dataFim, $usuario->getEmail(), $status];
                    ++$total;
                }
            }
        }

        if ($rows === []) {
            $io->warning('Nenhum destinatário encontrado. Nenhum e-mail enviado.');
            return Command::SUCCESS;
        }

        $io->table(['UF', 'Radar', 'Data fim', 'Usuário', 'Status'], $rows);

        if ($dryRun) {
            $io->note("Dry-run: {$total} e-mail(s) seriam despachados. Rode sem --dry-run para disparar.");
        } else {
            $io->success("{$total} mensagem(ns) despachada(s) via Messenger.");
            $io->note('Execute: php bin/console messenger:consume async -vv');
        }

        return Command::SUCCESS;
    }
}
