<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Trait\AccessControlTrait;
use App\Entity\User;
use App\Service\RadarService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/radares', name: 'api_radar_')]
#[IsGranted('ROLE_USER')]
final class RadarApiController extends AbstractController
{
    use AccessControlTrait;

    private const MAX_PER_PAGE = 200;

    public function __construct(
        private readonly Connection $db,
        private readonly RadarService $radarService,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $this->requirePermission(User::PERMISSION_RADARES);

        $q       = $request->query;
        $page    = max(1, (int) $q->get('page', 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $q->get('per_page', 50)));
        $hoje    = (new \DateTimeImmutable())->format('Y-m-d');
        $em30    = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');

        $where  = ['r.merged_into_id IS NULL'];
        $params = [];

        $uf = strtoupper(trim((string) $q->get('uf', '')));
        if ($uf !== '') {
            $this->requireUfAccess($uf);
            $where[]  = 'r.sigla_uf = ?';
            $params[] = $uf;
        } else {
            $enforce = $this->enforceUfsOnQuery('r.sigla_uf');
            if ($enforce['clause'] !== '') {
                $where[] = $enforce['clause'];
                array_push($params, ...$enforce['params']);
            }
        }

        if (($v = trim((string) $q->get('municipio', ''))) !== '') {
            $where[] = 'r.municipio LIKE ?';
            $params[] = '%' . $v . '%';
        }
        if (($v = trim((string) $q->get('tipo', ''))) !== '') {
            $where[] = 'r.tipo_medidor = ?';
            $params[] = $v;
        }
        if (($v = trim((string) $q->get('situacao', ''))) !== '') {
            $where[] = 'r.situacao = ?';
            $params[] = strtoupper($v);
        }
        if (($v = trim((string) $q->get('serie', ''))) !== '') {
            $where[] = 'r.numero_serie LIKE ?';
            $params[] = '%' . $v . '%';
        }

        switch ((string) $q->get('validade', '')) {
            case 'valido':
                $where[] = 'r.data_validade_date >= ?';
                $params[] = $hoje;
                break;
            case 'vencido':
                $where[] = 'r.data_validade_date < ?';
                $params[] = $hoje;
                break;
            case '30dias':
                $where[] = 'r.data_validade_date BETWEEN ? AND ?';
                $params[] = $hoje;
                $params[] = $em30;
                break;
        }

        if (($bbox = trim((string) $q->get('bbox', ''))) !== '') {
            $p = array_map('floatval', explode(',', $bbox));
            if (count($p) !== 4) {
                return $this->json(['error' => 'bbox deve ser minLng,minLat,maxLng,maxLat'], 400);
            }
            $where[] = 'r.latitude BETWEEN ? AND ? AND r.longitude BETWEEN ? AND ?';
            array_push($params, $p[1], $p[3], $p[0], $p[2]);
        }

        if ($q->getBoolean('com_coordenadas')) {
            $where[] = 'r.latitude IS NOT NULL AND r.longitude IS NOT NULL';
        }
        if ($q->getBoolean('com_waze')) {
            $where[] = "r.link_waze IS NOT NULL AND r.link_waze <> ''";
        }

        $wc    = implode(' AND ', $where);
        $total = (int) $this->db->fetchOne("SELECT COUNT(*) FROM radar_medidor r WHERE $wc", $params);

        $rows = $this->db->fetchAllAssociative(
            "SELECT r.id, r.sigla_uf, r.municipio, NULLIF(TRIM(r.logradouro), '') AS logradouro,
                    r.tipo_medidor, r.marca_medidor, r.modelo_medidor, r.numero_serie,
                    r.situacao, r.data_ultima_verificacao, r.data_verificacao_efetiva,
                    r.data_validade_date, r.latitude, r.longitude, r.link_waze, r.updated_at
             FROM radar_medidor r
             WHERE $wc
             ORDER BY r.sigla_uf, r.municipio, r.id
             LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
            $params
        );

        return $this->json([
            'data' => array_map(fn (array $r) => $this->serialize($r, $hoje, $em30), $rows),
            'meta' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => (int) ceil($total / $perPage),
            ],
        ]);
    }

    #[Route('/estatisticas', name: 'stats', methods: ['GET'])]
    public function stats(): JsonResponse
    {
        $this->requirePermission(User::PERMISSION_RADARES);

        $allowed = $this->allowedUfsForView();
        if ($allowed === null) {
            return $this->json(['data' => $this->radarService->getStatsFull()]);
        }

        $hoje = (new \DateTimeImmutable())->format('Y-m-d');
        $em30 = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');
        $ph   = implode(',', array_fill(0, max(1, count($allowed)), '?'));

        $row = $this->db->fetchAssociative(
            "SELECT COUNT(*) AS total,
                    SUM(situacao = 'APROVADO')  AS aprovados,
                    SUM(situacao = 'REPROVADO') AS reprovados,
                    SUM(data_validade_date < ?) AS vencidos,
                    SUM(data_validade_date BETWEEN ? AND ?) AS vencendo
             FROM radar_medidor
             WHERE merged_into_id IS NULL AND sigla_uf IN ($ph)",
            array_merge([$hoje, $hoje, $em30], $allowed ?: [''])
        );

        return $this->json(['data' => $row]);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        $this->requirePermission(User::PERMISSION_RADARES);

        try {
            $radar = $this->radarService->findOrFail($id);
        } catch (\RuntimeException) {
            return $this->json(['error' => 'Radar não encontrado.'], 404);
        }

        $this->requireUfAccess($radar['sigla_uf'] ?? null);

        $hoje = (new \DateTimeImmutable())->format('Y-m-d');
        $em30 = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');

        $faixas = $this->db->fetchAllAssociative(
            'SELECT * FROM radar_faixa WHERE radar_medidor_id = ? ORDER BY numero_faixa',
            [$id]
        );

        $radar['data_validade_date'] = $radar['data_validade_iso'] ?? null;

        return $this->json([
            'data' => $this->serialize($radar, $hoje, $em30) + [
                'cep'          => $radar['cep'] ?? null,
                'nome_empresa' => $radar['nome_empresa'] ?? null,
                'capacidade'   => $radar['capacidade'] ?? null,
                'faixas'       => $faixas,
            ],
        ]);
    }

    private function serialize(array $r, string $hoje, string $em30): array
    {
        $validade = $r['data_validade_date'] ?? null;
        $validade = $validade ? substr((string) $validade, 0, 10) : null;

        $statusValidade = match (true) {
            $validade === null => 'desconhecido',
            $validade < $hoje  => 'vencido',
            $validade <= $em30 => 'vencendo',
            default            => 'valido',
        };

        return [
            'id'                       => (int) $r['id'],
            'uf'                       => $r['sigla_uf'] ?? null,
            'municipio'                => $r['municipio'] ?? null,
            'logradouro'               => $r['logradouro'] ?? null,
            'tipo'                     => $r['tipo_medidor'] ?? null,
            'marca'                    => $r['marca_medidor'] ?? null,
            'modelo'                   => $r['modelo_medidor'] ?? null,
            'numero_serie'             => $r['numero_serie'] ?? null,
            'situacao'                 => $r['situacao'] ?? null,
            'data_ultima_verificacao'  => $r['data_ultima_verificacao'] ?? null,
            'data_verificacao_efetiva' => $r['data_verificacao_efetiva'] ?? null,
            'data_validade'            => $validade,
            'status_validade'          => $statusValidade,
            'latitude'                 => isset($r['latitude']) ? (float) $r['latitude'] : null,
            'longitude'                => isset($r['longitude']) ? (float) $r['longitude'] : null,
            'link_waze'                => $r['link_waze'] ?? null,
            'atualizado_em'            => $r['updated_at'] ?? null,
        ];
    }
}
