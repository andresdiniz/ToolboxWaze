<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Painel de monitoramento da telemetria do userscript WME (monitoring_event, page = wme-userscript).
 * So aparecem eventos de dispositivos que consentiram (ver WmeMonitoringController).
 */
#[Route('/admin/wme-telemetria', name: 'admin_wme_telemetria_')]
class AdminWmeTelemetriaController extends AbstractController
{
    private const POR_PAGINA = 50;
    private const PERIODOS = ['24h' => 24, '7d' => 7, '30d' => 30];
    private const FUSO = 'America/Sao_Paulo';
    private const ORIGEM = 'wme-userscript';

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
        $tipo = (string) $request->query->get('tipo', '');
        if (preg_match('/^[a-z0-9_]{1,50}$/', $tipo) !== 1) {
            $tipo = '';
        }
        $q = trim((string) $request->query->get('q', ''));
        $usuario = max(0, (int) $request->query->get('usuario', 0));
        $page = max(1, (int) $request->query->get('page', 1));

        // Datas no banco ficam no fuso padrao do PHP; a tela exibe em America/Sao_Paulo.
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
        $base = [self::ORIGEM, $desde];

        $dados = [
            'tabelaOk' => true,
            'resumo' => ['total' => 0, 'usuarios' => 0, 'versoes' => 0, 'erros' => 0],
            'consentimento' => null,
            'grafico' => [],
            'tempos' => [],
            'errosApi' => [],
            'tipos' => [],
            'registros' => [],
            'total' => 0,
            'pages' => 0,
        ];

        try {
            $r = $this->db->fetchAssociative(
                "SELECT COUNT(*) AS total,
                        COUNT(DISTINCT user_id) AS usuarios,
                        COUNT(DISTINCT JSON_VALUE(data, '$.script_version')) AS versoes,
                        SUM(type = 'wme:api_error') AS erros
                 FROM monitoring_event WHERE page = ? AND created_at >= ?",
                $base
            ) ?: [];
            $dados['resumo'] = [
                'total' => (int) ($r['total'] ?? 0),
                'usuarios' => (int) ($r['usuarios'] ?? 0),
                'versoes' => (int) ($r['versoes'] ?? 0),
                'erros' => (int) ($r['erros'] ?? 0),
            ];

            $fmtSql = $horas ? '%Y-%m-%d %H:00' : '%Y-%m-%d';
            $fmtPhp = $horas ? 'Y-m-d H:00' : 'Y-m-d';
            $off = (int) $deslocamento;
            $linhas = [];
            foreach ($this->db->fetchAllAssociative(
                "SELECT DATE_FORMAT(created_at + INTERVAL {$off} SECOND, '{$fmtSql}') AS b, COUNT(*) AS total,
                        SUM(type = 'wme:api_error') AS erros
                 FROM monitoring_event WHERE page = ? AND created_at >= ? GROUP BY b",
                $base
            ) as $l) {
                $linhas[$l['b']] = $l;
            }
            $g = ['labels' => [], 'total' => [], 'erros' => []];
            for ($i = 0; $i < $n; $i++) {
                $d = $horas ? $inicio->modify("+{$i} hours") : $inicio->modify("+{$i} days");
                $l = $linhas[$d->format($fmtPhp)] ?? null;
                $g['labels'][] = $horas ? $d->format('H\h') : $d->format('d/m');
                $g['total'][] = (int) ($l['total'] ?? 0);
                $g['erros'][] = (int) ($l['erros'] ?? 0);
            }

            $g['tiposTop'] = $this->pares(
                'SELECT SUBSTRING(type, 5) AS k, COUNT(*) AS v FROM monitoring_event
                 WHERE page = ? AND created_at >= ? GROUP BY k ORDER BY v DESC LIMIT 10',
                $base
            );
            $g['versoes'] = $this->pares(
                "SELECT COALESCE(JSON_VALUE(data, '$.script_version'), '(sem versao)') AS k, COUNT(*) AS v
                 FROM monitoring_event WHERE page = ? AND created_at >= ? GROUP BY k ORDER BY v DESC LIMIT 10",
                $base
            );
            $g['ufs'] = $this->pares(
                "SELECT COALESCE(JSON_VALUE(data, '$.params.uf'), '(sem UF)') AS k, COUNT(*) AS v
                 FROM monitoring_event WHERE page = ? AND created_at >= ? GROUP BY k ORDER BY v DESC LIMIT 10",
                $base
            );
            $g['cidades'] = $this->pares(
                "SELECT COALESCE(JSON_VALUE(data, '$.params.cidade'), '(sem cidade)') AS k, COUNT(*) AS v
                 FROM monitoring_event WHERE page = ? AND created_at >= ? GROUP BY k ORDER BY v DESC LIMIT 10",
                $base
            );
            $dados['grafico'] = $g;

            $dados['tempos'] = $this->db->fetchAllAssociative(
                "SELECT COALESCE(JSON_VALUE(data, '$.params.name'), '(sem nome)') AS nome, COUNT(*) AS total,
                        ROUND(AVG(CAST(JSON_VALUE(data, '$.params.duration_ms') AS UNSIGNED))) AS avg_ms,
                        MAX(CAST(JSON_VALUE(data, '$.params.duration_ms') AS UNSIGNED)) AS max_ms
                 FROM monitoring_event WHERE page = ? AND created_at >= ? AND type = 'wme:timing'
                 GROUP BY nome ORDER BY avg_ms DESC LIMIT 15",
                $base
            );

            $dados['errosApi'] = $this->db->fetchAllAssociative(
                "SELECT COALESCE(JSON_VALUE(data, '$.params.endpoint'), '?') AS endpoint,
                        COALESCE(JSON_VALUE(data, '$.params.http_status'), '?') AS status,
                        COALESCE(JSON_VALUE(data, '$.params.error_code'), '') AS codigo,
                        COUNT(*) AS total
                 FROM monitoring_event WHERE page = ? AND created_at >= ? AND type = 'wme:api_error'
                 GROUP BY endpoint, status, codigo ORDER BY total DESC LIMIT 15",
                $base
            );

            $dados['tipos'] = array_column($this->db->fetchAllAssociative(
                'SELECT DISTINCT SUBSTRING(type, 5) AS t FROM monitoring_event
                 WHERE page = ? AND created_at >= ? ORDER BY t',
                $base
            ), 't');

            $where = 'page = ? AND created_at >= ?';
            $params = $base;
            if ($tipo !== '') {
                $where .= ' AND type = ?';
                $params[] = 'wme:' . $tipo;
            }
            if ($q !== '') {
                $where .= ' AND data LIKE ?';
                $params[] = '%' . $q . '%';
            }
            if ($usuario > 0) {
                $where .= ' AND user_id = ?';
                $params[] = $usuario;
            }

            $total = (int) $this->db->fetchOne("SELECT COUNT(*) FROM monitoring_event WHERE {$where}", $params);
            $offset = ($page - 1) * self::POR_PAGINA;
            $dados['registros'] = $this->db->fetchAllAssociative(
                "SELECT id, type, user_id, ip, data, created_at FROM monitoring_event WHERE {$where}
                 ORDER BY id DESC LIMIT " . self::POR_PAGINA . " OFFSET {$offset}",
                $params
            );
            $dados['total'] = $total;
            $dados['pages'] = (int) ceil($total / self::POR_PAGINA);
        } catch (\Throwable $e) {
            $dados['tabelaOk'] = false;
            $this->addFlash('danger', 'Nao foi possivel ler monitoring_event: ' . $e->getMessage());
        }

        // Consentimento por dispositivo (exige a migration Version20270101120000).
        try {
            $c = $this->db->fetchAssociative(
                'SELECT COUNT(*) AS ativos, COALESCE(SUM(telemetria_consentida = 1), 0) AS consentidos
                 FROM wme_dispositivo WHERE estado = ?',
                ['ativo']
            ) ?: [];
            $dados['consentimento'] = [
                'ativos' => (int) ($c['ativos'] ?? 0),
                'consentidos' => (int) ($c['consentidos'] ?? 0),
            ];
        } catch (\Throwable) {
            $dados['consentimento'] = null;
        }

        return $this->render('admin/wme_telemetria/index.html.twig', $dados + [
            'periodo' => $periodo,
            'page' => $page,
            'fTipo' => $tipo,
            'fQ' => $q,
            'fUsuario' => $usuario > 0 ? (string) $usuario : '',
        ]);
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
