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
 * Avisa sobre radares cuja validade venceu na ultima semana (padrao: 7 dias,
 * de [hoje-7, hoje) ), em UM e-mail resumo por usuario, contendo apenas os
 * radares das UFs a que o usuario tem acesso (UserRepository::findApprovedComAcessoUf):
 *   - ROLE_ADMIN e ROLE_GLOBAL_CHAMP: todas as UFs
 *   - PERM_RADARES com allowedUfs nulo: todas as UFs
 *   - PERM_RADARES com allowedUfs contendo a UF: apenas essas UFs
 *
 * Rodando 1x por semana (segunda 08:00), as janelas nao se sobrepoem:
 * cada radar e avisado uma unica vez.
 *
 * USO MANUAL:
 *   php bin/console app:notificar-radares-vencidos --dry-run
 *   php bin/console app:notificar-radares-vencidos
 *   php bin/console app:notificar-radares-vencidos --dias=14
 *
 * TESTE (envia so para 1 usuario e/ou so 1 UF):
 *   php bin/console app:notificar-radares-vencidos --dias=60 --email=voce@exemplo.com
 *   php bin/console app:notificar-radares-vencidos --dias=60 --email=voce@exemplo.com --uf=MG
 */
#[AsCommand(
    name: 'app:notificar-radares-vencidos',
    description: 'Envia resumo por usuario dos radares que venceram nos ultimos N dias (padrao 7), por UF de acesso',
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
            ->addOption('dias',    null, InputOption::VALUE_REQUIRED, 'Janela: radares vencidos nos ultimos N dias', 7)
            ->addOption('dry-run', null, InputOption::VALUE_NONE,     'Lista sem disparar e-mails')
            ->addOption('email',   null, InputOption::VALUE_REQUIRED, 'TESTE: envia somente para este e-mail (deve ser um usuario aprovado com acesso)')
            ->addOption('uf',      null, InputOption::VALUE_REQUIRED, 'TESTE: considera somente os radares desta UF')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dias   = max(1, (int) $input->getOption('dias'));
        $dryRun = (bool) $input->getOption('dry-run');

        $emailFiltro = mb_strtolower(trim((string) $input->getOption('email')));
        $ufFiltro    = strtoupper(trim((string) $input->getOption('uf')));

        $fim    = new \DateTimeImmutable('today');
        $inicio = $fim->modify("-{$dias} days");

        $radares = $this->radarRepo->findVencidosNoPeriodo($inicio, $fim);

        if ($radares === []) {
            $io->success(sprintf(
                'Nenhum radar venceu entre %s e %s.',
                $inicio->format('d/m/Y'),
                $fim->modify('-1 day')->format('d/m/Y')
            ));
            return Command::SUCCESS;
        }

        // Agrupa os radares por UF
        $porUf = [];
        $semUf = 0;
        foreach ($radares as $radar) {
            $uf = strtoupper(trim((string) $radar->getSiglaUf()));
            if ($uf === '') {
                ++$semUf;
                continue;
            }
            if ($ufFiltro !== '' && $uf !== $ufFiltro) {
                continue;
            }
            $porUf[$uf][] = $radar;
        }

        if ($semUf > 0) {
            $io->warning("{$semUf} radar(es) vencido(s) sem UF foram ignorados.");
        }

        if ($porUf === []) {
            $io->warning($ufFiltro !== ''
                ? "Nenhum radar vencido na UF {$ufFiltro} no periodo."
                : 'Nenhum radar vencido com UF no periodo.');
            return Command::SUCCESS;
        }

        ksort($porUf);

        // Monta, por usuario, a lista de radares das UFs que ele acessa
        $porUsuario = [];
        foreach ($porUf as $uf => $radaresUf) {
            $usuarios = $this->userRepo->findApprovedComAcessoUf($uf);

            if ($usuarios === []) {
                $io->note(sprintf('UF %s: %d radar(es) vencido(s), mas nenhum usuario com acesso.', $uf, count($radaresUf)));
                continue;
            }

            foreach ($usuarios as $usuario) {
                if ($emailFiltro !== '' && mb_strtolower($usuario->getEmail()) !== $emailFiltro) {
                    continue;
                }

                $id = $usuario->getId();
                $porUsuario[$id]['user'] = $usuario;
                foreach ($radaresUf as $radar) {
                    $porUsuario[$id]['radares'][] = $radar->getId();
                    $porUsuario[$id]['ufs'][$uf] = true;
                }
            }
        }

        if ($porUsuario === []) {
            $io->warning($emailFiltro !== ''
                ? "O e-mail {$emailFiltro} nao e um usuario aprovado com acesso aos radares vencidos do periodo."
                : 'Nenhum destinatario encontrado. Nenhum e-mail enviado.');
            return Command::SUCCESS;
        }

        $io->section(sprintf(
            '%d radar(es) vencido(s) entre %s e %s • %d usuario(s) • dry-run: %s',
            array_sum(array_map('count', $porUf)),
            $inicio->format('d/m/Y'),
            $fim->modify('-1 day')->format('d/m/Y'),
            count($porUsuario),
            $dryRun ? 'SIM' : 'NAO'
        ));

        $rows = [];
        foreach ($porUsuario as $userId => $dados) {
            $usuario  = $dados['user'];
            $radarIds = array_values(array_unique($dados['radares']));

            if (!$dryRun) {
                try {
                    $this->bus->dispatch(new EnviarEmailRadarVencido(
                        (int) $userId,
                        $radarIds,
                        $inicio->format('Y-m-d'),
                        $fim->format('Y-m-d'),
                    ));
                    $status = 'despachado';
                } catch (\Throwable $e) {
                    $status = 'ERRO: ' . $e->getMessage();
                }
            } else {
                $status = 'dry-run';
            }

            $rows[] = [
                $usuario->getEmail(),
                implode(',', array_keys($dados['ufs'])),
                count($radarIds),
                $status,
            ];
        }

        $io->table(['Usuario', 'UFs', 'Radares', 'Status'], $rows);

        if ($dryRun) {
            $io->note(sprintf('Dry-run: %d e-mail(s) resumo seriam despachados. Rode sem --dry-run para disparar.', count($rows)));
        } else {
            $io->success(sprintf('%d e-mail(s) resumo despachado(s) via Messenger.', count($rows)));
            $io->note('Execute: php bin/console messenger:consume async -vv');
        }

        return Command::SUCCESS;
    }
}
