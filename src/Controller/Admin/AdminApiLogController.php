<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/api-requests', name: 'admin_api_log_')]
class AdminApiLogController extends AbstractController
{
    private const POR_PAGINA = 50;
    private const PERIODOS = ['24h' => 24, '7d' => 7, '30d' => 30];
    private const CLASSES = ['erros' => [400, 599], '2xx' => [200, 299], '3xx' => [300, 399], '4xx' => [400, 499], '5xx' => [500, 599]];
    private const FUSO = 'America/Sao_Paulo';
    private const JANELA_CONTEXTO = '1 hour';

    public function __construct(private readonly Connection $db)
    {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $periodo = (string) $request->query->get('periodo', '24h');
        if (!isset(self::PERIODOS[$periodo])) {
            $periodo = '24h';
        }
        $q = trim((string) $request->query->get('q', ''));
        $classe = (string) $request->query->get('classe', '');
        $usuario = trim((string) $request->query->get('usuario', ''));
        $auth = (string) $request->query->get('auth', '');
        $codigo = trim((string) $request->query->get('codigo', ''));
        $page = max(1, (int) $request->query->get('page', 1));

        // Datas no banco ficam no fuso padrao do PHP (ex.: UTC); a tela exibe em America/Sao_Paulo.
        $sp = new \DateTimeZone(self::FUSO);
        $padrao = new \DateTimeZone(date_default_timezone_get());
        $agora = new \DateTimeImmutable('now', $sp);
        $deslocamento = $sp->getOffset($agora) - $padrao->getOffset($agora);

        $n = self::PERIODOS[$periodo];
        $horas = $periodo === '24h';
        $inicio = $horas
            ? $agora->setTime((int) $agora->format('H'), 0)->modify('-' . ($n - 1) . ' hours')
            : $agora->setTime(0, 0)->modify('-' . ($n - 1) . ' days');
        $desde = $inicio->setTimezone($padrao)->format('Y-m-d H:i:s');

        $novas = $this->colunasNovas();

        $dados = [
            'tabelaOk' => true,
            'colunasNovas' => $novas,
            'resumo' => ['total' => 0, 'ok' => 0, 'c4xx' => 0, 'c5xx' => 0, 'avg' => 0, 'max' => 0, 'usuarios' => 0],
            'grafico' => [],
            'registros' => [],
            'total' => 0,
            'pages' => 0,
            'topRotas' => [],
            'topErros' => [],
            'lentas' => [],
        ];

        try {
            $r = $this->db->fetchAssociative(
                'SELECT COUNT(*) AS total,
                        SUM(status_code < 400) AS ok,
                        SUM(status_code BETWEEN 400 AND 499) AS c4xx,
                        SUM(status_code >= 500) AS c5xx,
                        AVG(duration_ms) AS avg_ms,
                        MAX(duration_ms) AS max_ms,
                        COUNT(DISTINCT user_id) AS usuarios
                 FROM api_request_log WHERE created_at >= ?',
                [$desde]
            ) ?: [];
            $dados['resumo'] = [
                'total' => (int) ($r['total'] ?? 0),
                'ok' => (int) ($r['ok'] ?? 0),
                'c4xx' => (int) ($r['c4xx'] ?? 0),
                'c5xx' => (int) ($r['c5xx'] ?? 0),
                'avg' => (int) round((float) ($r['avg_ms'] ?? 0)),
                'max' => (int) ($r['max_ms'] ?? 0),
                'usuarios' => (int) ($r['usuarios'] ?? 0),
            ];

            $fmtSql = $horas ? '%Y-%m-%d %H:00' : '%Y-%m-%d';
            $fmtPhp = $horas ? 'Y-m-d H:00' : 'Y-m-d';
            $off = (int) $deslocamento;
            $linhas = [];
            foreach ($this->db->fetchAllAssociative(
                "SELECT DATE_FORMAT(created_at + INTERVAL {$off} SECOND, '{$fmtSql}') AS b, COUNT(*) AS total,
                        SUM(status_code >= 400) AS erros, AVG(duration_ms) AS avg_ms
                 FROM api_request_log WHERE created_at >= ? GROUP BY b",
                [$desde]
            ) as $l) {
                $linhas[$l['b']] = $l;
            }
            $g = ['labels' => [], 'total' => [], 'erros' => [], 'avg' => []];
            for ($i = 0; $i < $n; $i++) {
                $d = $horas ? $inicio->modify("+{$i} hours") : $inicio->modify("+{$i} days");
                $l = $linhas[$d->format($fmtPhp)] ?? null;
                $g['labels'][] = $horas ? $d->format('H\h') : $d->format('d/m');
                $g['total'][] = (int) ($l['total'] ?? 0);
                $g['erros'][] = (int) ($l['erros'] ?? 0);
                $g['avg'][] = (int) round((float) ($l['avg_ms'] ?? 0));
            }

            $classes = ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0];
            foreach ($this->db->fetchAllAssociative(
                'SELECT FLOOR(status_code / 100) AS c, COUNT(*) AS t FROM api_request_log WHERE created_at >= ? GROUP BY c',
                [$desde]
            ) as $l) {
                $k = (int) $l['c'] . 'xx';
                if (isset($classes[$k])) {
                    $classes[$k] = (int) $l['t'];
                }
            }
            $g['classes'] = $classes;

            $g['auth'] = $this->pares(
                'SELECT auth AS k, COUNT(*) AS v FROM api_request_log WHERE created_at >= ? GROUP BY auth ORDER BY v DESC',
                [$desde]
            );
            $g['usuarios'] = $this->pares(
                "SELECT COALESCE(user_label, '(sem usuario)') AS k, COUNT(*) AS v FROM api_request_log
                 WHERE created_at >= ? GROUP BY k ORDER BY v DESC LIMIT 10",
                [$desde]
            );
            $g['rotas'] = $this->pares(
                'SELECT COALESCE(route, path) AS k, COUNT(*) AS v FROM api_request_log
                 WHERE created_at >= ? GROUP BY k ORDER BY v DESC LIMIT 10',
                [$desde]
            );
            $g['lentas'] = $this->pares(
                'SELECT COALESCE(route, path) AS k, ROUND(AVG(duration_ms)) AS v FROM api_request_log
                 WHERE created_at >= ? GROUP BY k HAVING COUNT(*) >= 3 ORDER BY v DESC LIMIT 10',
                [$desde]
            );
            $dados['grafico'] = $g;

            $dados['topRotas'] = $this->db->fetchAllAssociative(
                'SELECT COALESCE(route, path) AS rota, COUNT(*) AS total, SUM(status_code >= 400) AS erros,
                        ROUND(AVG(duration_ms)) AS avg_ms, MAX(duration_ms) AS max_ms
                 FROM api_request_log WHERE created_at >= ? GROUP BY rota ORDER BY total DESC LIMIT 15',
                [$desde]
            );

            if ($novas) {
                $dados['topErros'] = $this->db->fetchAllAssociative(
                    'SELECT error_code AS codigo, COUNT(*) AS total FROM api_request_log
                     WHERE created_at >= ? AND status_code >= 400 AND error_code IS NOT NULL
                     GROUP BY error_code ORDER BY total DESC LIMIT 12',
                    [$desde]
                );
            }

            $where = 'created_at >= ?';
            $params = [$desde];
            if ($q !== '') {
                $where .= ' AND path LIKE ?';
                $params[] = '%' . $q . '%';
            }
            if (isset(self::CLASSES[$classe])) {
                $where .= ' AND status_code BETWEEN ? AND ?';
                array_push($params, ...self::CLASSES[$classe]);
            }
            if ($usuario !== '') {
                if ($novas) {
                    $where .= ' AND (user_label LIKE ? OR apelido LIKE ?)';
                    $params[] = '%' . $usuario . '%';
                    $params[] = '%' . $usuario . '%';
                } else {
                    $where .= ' AND user_label LIKE ?';
                    $params[] = '%' . $usuario . '%';
                }
            }
            if ($codigo !== '' && $novas) {
                $where .= ' AND error_code = ?';
                $params[] = $codigo;
            }
            if (in_array($auth, ['token', 'wme', 'sessao', 'anonimo'], true)) {
                $where .= ' AND auth = ?';
                $params[] = $auth;
            }

            $total = (int) $this->db->fetchOne("SELECT COUNT(*) FROM api_request_log WHERE {$where}", $params);
            $offset = ($page - 1) * self::POR_PAGINA;
            $dados['registros'] = $this->db->fetchAllAssociative(
                "SELECT * FROM api_request_log WHERE {$where} ORDER BY id DESC LIMIT " . self::POR_PAGINA . " OFFSET {$offset}",
                $params
            );
            $dados['total'] = $total;
            $dados['pages'] = (int) ceil($total / self::POR_PAGINA);
        } catch (\Throwable $e) {
            $dados['tabelaOk'] = false;
            $this->addFlash('danger', 'Nao foi possivel ler api_request_log (a migration foi executada?): ' . $e->getMessage());
        }

        return $this->render('admin/api_log/index.html.twig', $dados + [
            'periodo' => $periodo,
            'page' => $page,
            'fQ' => $q,
            'fClasse' => $classe,
            'fUsuario' => $usuario,
            'fAuth' => $auth,
            'fCodigo' => $codigo,
        ]);
    }

    #[Route('/{id}', name: 'detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $registro = $this->db->fetchAssociative('SELECT * FROM api_request_log WHERE id = ?', [$id]);
        if (!$registro) {
            throw $this->createNotFoundException('Registro nao encontrado.');
        }

        $condicoes = [];
        $params = [];
        if (!empty($registro['user_id'])) {
            $condicoes[] = 'user_id = ?';
            $params[] = (int) $registro['user_id'];
        }
        if (!empty($registro['device_id'])) {
            $condicoes[] = 'device_id = ?';
            $params[] = (int) $registro['device_id'];
        }
        $criterio = null;
        if ($condicoes !== []) {
            $criterio = !empty($registro['user_id']) ? 'usuario' : 'dispositivo WME';
        } elseif (!empty($registro['ip'])) {
            $condicoes[] = 'ip = ?';
            $params[] = (string) $registro['ip'];
            $criterio = 'IP';
        }

        $contexto = [];
        if ($condicoes !== []) {
            $momento = new \DateTimeImmutable((string) $registro['created_at']);
            $de = $momento->modify('-' . self::JANELA_CONTEXTO)->format('Y-m-d H:i:s');
            $ate = $momento->modify('+' . self::JANELA_CONTEXTO)->format('Y-m-d H:i:s');

            $contexto = $this->db->fetchAllAssociative(
                'SELECT * FROM api_request_log WHERE (' . implode(' OR ', $condicoes) . ')
                 AND created_at BETWEEN ? AND ? ORDER BY id ASC LIMIT 100',
                [...$params, $de, $ate]
            );
        }

        $periodo = (string) $request->query->get('periodo', '24h');

        return $this->render('admin/api_log/detail.html.twig', [
            'r' => $registro,
            'contexto' => $contexto,
            'criterio' => $criterio,
            'periodo' => isset(self::PERIODOS[$periodo]) ? $periodo : '24h',
        ]);
    }

    private function colunasNovas(): bool
    {
        try {
            return (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_request_log' AND COLUMN_NAME = 'error_code'"
            ) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{labels: list<string>, values: list<int>} */
    private function pares(string $sql, array $params): array
    {
        $labels = [];
        $values = [];
        foreach ($this->db->fetchAllAssociative($sql, $params) as $l) {
            $labels[] = (string) $l['k'];
            $values[] = (int) $l['v'];
        }

        return ['labels' => $labels, 'values' => $values];
    }
}
