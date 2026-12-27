<?php

declare(strict_types=1);

namespace App\Controller\Api;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recebe a telemetria propria do userscript WME (toolboxwaze-solicitacoes.user.js).
 * Autenticacao: firewall api_wme (WmeDeviceAuthenticator, header X-API-TOKEN).
 * Corpo: {"scriptVersion": "x.y.z", "events": [{"name": "...", "params": {...}, "occurredAt": "ISO-8601"}]}
 * Grava em monitoring_event (type = wme:<name>), visivel no Frontend Monitor.
 *
 * Os eventos do request sao gravados com UM unico INSERT multiplo (1 ida ao banco).
 */
final class WmeMonitoringController extends AbstractController
{
    private const MAX_EVENTS = 50;
    private const COLUMNS = ['type', 'page', 'data', 'session_id', 'user_id', 'ip', 'user_agent', 'created_at'];

    public function __construct(
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/wme/monitoring/events', name: 'api_wme_monitoring_events', methods: ['POST'])]
    public function events(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !isset($payload['events']) || !is_array($payload['events'])) {
            return new JsonResponse(['ok' => false, 'error' => 'Corpo invalido: esperado {events: [...]}.'], 400);
        }

        $user = $this->getUser();
        $userId = ($user !== null && method_exists($user, 'getId')) ? $user->getId() : null;
        $ip = $request->getClientIp();
        $ua = mb_substr((string) $request->headers->get('User-Agent', ''), 0, 512);
        $versao = mb_substr((string) ($payload['scriptVersion'] ?? ''), 0, 32);
        $agora = new \DateTimeImmutable();

        $linhas = [];
        foreach (array_slice($payload['events'], 0, self::MAX_EVENTS) as $ev) {
            if (!is_array($ev) || empty($ev['name'])) {
                continue;
            }

            $quando = $agora;
            if (!empty($ev['occurredAt']) && is_string($ev['occurredAt'])) {
                try {
                    $t = new \DateTimeImmutable($ev['occurredAt']);
                    if ($t <= $agora->modify('+5 minutes') && $t >= $agora->modify('-2 days')) {
                        $quando = $t->setTimezone($agora->getTimezone());
                    }
                } catch (\Throwable) {
                }
            }

            $linhas[] = [
                mb_substr('wme:' . (string) $ev['name'], 0, 64),
                'wme-userscript',
                json_encode([
                    'script_version' => $versao,
                    'params' => is_array($ev['params'] ?? null) ? $ev['params'] : [],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                '',
                $userId,
                $ip,
                $ua,
                $quando->format('Y-m-d H:i:s'),
            ];
        }

        if ($linhas === []) {
            return new JsonResponse(['ok' => true, 'inserted' => 0]);
        }

        $grupo = '(' . implode(',', array_fill(0, count(self::COLUMNS), '?')) . ')';
        $sql = sprintf(
            'INSERT INTO monitoring_event (%s) VALUES %s',
            implode(', ', self::COLUMNS),
            implode(',', array_fill(0, count($linhas), $grupo))
        );

        try {
            $inseridos = (int) $this->db->executeStatement($sql, array_merge(...$linhas));
        } catch (\Throwable $e) {
            $this->logger->warning('wme_monitoring db error: ' . $e->getMessage());
            $inseridos = 0;
        }

        return new JsonResponse(['ok' => true, 'inserted' => $inseridos]);
    }
}
