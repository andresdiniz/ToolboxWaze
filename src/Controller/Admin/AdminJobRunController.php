<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\JobRun;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/execucoes-agendador', name: 'admin_job_runs_')]
class AdminJobRunController extends AbstractController
{
    private const POR_PAGINA = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $command = trim((string) $request->query->get('command', ''));
        $status = trim((string) $request->query->get('status', ''));
        $origem = trim((string) $request->query->get('origem', ''));
        $page = max(1, (int) $request->query->get('page', 1));

        $dados = [
            'records' => [],
            'total' => 0,
            'pages' => 0,
            'ultimos' => [],
            'resumo24h' => ['success' => 0, 'failed' => 0, 'running' => 0],
            'comandos' => [],
            'tabelaOk' => true,
        ];

        try {
            $qb = $this->em->getRepository(JobRun::class)->createQueryBuilder('j')
                ->orderBy('j.startedAt', 'DESC')
                ->addOrderBy('j.id', 'DESC');

            if ($command !== '') {
                $qb->andWhere('j.command = :command')->setParameter('command', $command);
            }
            if ($status !== '') {
                $qb->andWhere('j.status = :status')->setParameter('status', $status);
            }
            if ($origem !== '') {
                $qb->andWhere('j.origem = :origem')->setParameter('origem', $origem);
            }

            $total = (int) (clone $qb)->select('COUNT(j.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();

            $dados['records'] = $qb
                ->setFirstResult(($page - 1) * self::POR_PAGINA)
                ->setMaxResults(self::POR_PAGINA)
                ->getQuery()
                ->getResult();
            $dados['total'] = $total;
            $dados['pages'] = (int) ceil($total / self::POR_PAGINA);

            $conn = $this->em->getConnection();

            $dados['ultimos'] = $conn->fetchAllAssociative(
                'SELECT j.command, j.input, j.status, j.started_at, j.duration_ms
                 FROM scheduler_job_run j
                 INNER JOIN (SELECT command, MAX(id) AS mid FROM scheduler_job_run GROUP BY command) m ON m.mid = j.id
                 ORDER BY j.command'
            );

            $desde = (new \DateTimeImmutable('-24 hours'))->format('Y-m-d H:i:s');
            foreach ($conn->fetchAllAssociative(
                'SELECT status, COUNT(*) AS total FROM scheduler_job_run WHERE started_at >= ? GROUP BY status',
                [$desde]
            ) as $linha) {
                $dados['resumo24h'][$linha['status']] = (int) $linha['total'];
            }

            $dados['comandos'] = $conn->fetchFirstColumn('SELECT DISTINCT command FROM scheduler_job_run ORDER BY command');
        } catch (\Throwable $e) {
            $dados['tabelaOk'] = false;
            $this->addFlash('danger', 'Nao foi possivel ler scheduler_job_run (a migration foi executada?): ' . $e->getMessage());
        }

        return $this->render('admin/job_runs/index.html.twig', $dados + [
            'page' => $page,
            'filterCommand' => $command,
            'filterStatus' => $status,
            'filterOrigem' => $origem,
        ]);
    }
}
