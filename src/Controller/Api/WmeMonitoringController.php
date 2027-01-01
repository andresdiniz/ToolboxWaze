<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\WmeDispositivo;
use App\Security\WmeDeviceAuthenticator;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recebe a telemetria propria do userscript WME (toolboxwaze-solicitacoes.user.js).
 * Autenticacao: firewall api_wme (WmeDeviceAuthenticator, header X-API-TOKEN).
 * Corpo: {"scriptVersion": "x.y.z", "events": [{"name": "...", "params": {...}, "occurredAt": "ISO-8601"}]}
 * Grava em monitoring_event (type = wme:<name>), visivel no Frontend Monitor.
 *
 * Protecoes: so grava com consentimento do dispositivo (LGPD), limite de taxa por dispositivo,
 * limite de tamanho do corpo, nome de evento validado, params achatados e filtrados
 * (sem e-mail/URL/coordenada/token) e IP anonimizado.
 * Os eventos do request sao gravados com UM unico INSERT multiplo (1 ida ao banco).
 */
final class WmeMonitoringController extends AbstractController
{
    private const MAX_EVENTS = 50;
    private const MAX_BODY_BYTES = 65536;
    private const MAX_PARAMS = 20;
    private const MAX_VALUE_LENGTH = 180;
    private const EVENT_NAME_PATTERN = '/^[a-z0-9_]{1,50}$/';
    private const PARAM_KEY_PATTERN = '/^[a-z0-9_]{1,40}$/';
    private const VERSION_PATTERN = '/^[0-9A-Za-z._-]{1,32}$/';
    private const SENSITIVE_KEY = '/email|token|nickname|password|permalink|latitude|longitude|\blat\b|\blon\b/i';
    private const SENSITIVE_VALUE = '~@|https?://|[?&](?:lat|lon|zoomLevel)=|-?\d{1,3}\.\d{4,}\s*,\s*-?\d{1,3}\.\d{4,}|\b[a-f0-9]{32,}\b~i';
    private const COLUMNS = ['type', 'page', 'data', 'session_id', 'user_id', 'ip', 'user_agent', 'created_at'];

    public function __construct(
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $wmeTelemetryLimiter,
    ) {
    }

    #[Route('/api/wme/monitoring/events', name: 'api_wme_monitoring_events', methods: ['POST'])]
    public function events(Request $request): JsonResponse
    {
        // Sem consentimento registrado no dispositivo (ou token legado): nada e gravado.
        // Responde 200 para o userscript nao tentar reenviar.
        $device = $request->attributes->get(WmeDeviceAuthenticator::ATTR_DISPOSITIVO);
        if (!$device instanceof WmeDispositivo || !$device->isTelemetriaConsentida()) {
            return new JsonResponse(['ok' => true, 'inserted' => 0, 'consent_required' => true]);
        }

        $user = $this->getUser();
        $userId = ($user !== null && method_exists($user, 'getId')) ? $user->getId() : null;

        $limiterKey = (string) ($request->headers->get('X-API-TOKEN') ?: ($request->getClientIp() ?? 'anon'));
        $limit = $this->wmeTelemetryLimiter->create($limiterKey)->consume();
        if (!$limit->isAccepted()) {
            $retry = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return new JsonResponse(['ok' => false, 'error' => 'rate_limited'], 429, ['Retry-After' => (string) $retry]);
        }

        $declared = (int) $request->headers->get('Content-Length', '0');
        $body = $request->getContent();
        if ($declared > self::MAX_BODY_BYTES || strlen($body) > self::MAX_BODY_BYTES) {
            return new JsonResponse(['ok' => false, 'error' => 'Corpo muito grande.'], 413);
        }

        $payload = json_decode($body, true, 8);
        if (!is_array($payload) || !isset($payload['events']) || !is_array($payload['events'])) {
            return new JsonResponse(['ok' => false, 'error' => 'Corpo invalido: esperado {events: [...]}.'], 400);
        }

        $ip = $this->anonymizeIp($request->getClientIp());
        $ua = mb_substr((string) $request->headers->get('User-Agent', ''), 0, 255);
        $versaoBruta = (string) ($payload['scriptVersion'] ?? '');
        $versao = preg_match(self::VERSION_PATTERN, $versaoBruta) === 1 ? $versaoBruta : '';
        $agora = new \DateTimeImmutable();

        $linhas = [];
        foreach (array_slice($payload['events'], 0, self::MAX_EVENTS) as $ev) {
            if (!is_array($ev) || !isset($ev['name']) || !is_string($ev['name'])) {
                continue;
            }
            if (preg_match(self::EVENT_NAME_PATTERN, $ev['name']) !== 1) {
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
                'wme:' . $ev['name'],
                'wme-userscript',
                json_encode([
                    'script_version' => $versao,
                    'params' => $this->sanitizeParams($ev['params'] ?? null),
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

    /**
     * Mantem apenas pares chave/valor escalares (sem aninhamento), com chaves e tamanhos limitados,
     * e descarta chaves ou valores que parecam dados pessoais.
     *
     * @return array<string, string|int|float|bool>
     */
    private function sanitizeParams(mixed $params): array
    {
        if (!is_array($params)) {
            return [];
        }

        $limpo = [];
        foreach ($params as $chave => $valor) {
            if (count($limpo) >= self::MAX_PARAMS) {
                break;
            }
            if (!is_string($chave) || preg_match(self::PARAM_KEY_PATTERN, $chave) !== 1) {
                continue;
            }
            if (preg_match(self::SENSITIVE_KEY, $chave) === 1) {
                continue;
            }
            if (is_bool($valor) || is_int($valor) || is_float($valor)) {
                $limpo[$chave] = $valor;
                continue;
            }
            if (!is_string($valor)) {
                continue;
            }

            $texto = mb_substr($valor, 0, self::MAX_VALUE_LENGTH);
            if (preg_match(self::SENSITIVE_VALUE, $texto) === 1) {
                continue;
            }
            $limpo[$chave] = $texto;
        }

        return $limpo;
    }

    /**
     * IPv4: zera o ultimo octeto. IPv6: mantem apenas os primeiros 48 bits.
     */
    private function anonymizeIp(?string $ip): string
    {
        if ($ip === null || $ip === '') {
            return '';
        }

        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }

        if (strlen($bin) === 4) {
            $bin[3] = "\0";
        } else {
            $bin = substr($bin, 0, 6) . str_repeat("\0", 10);
        }

        return (string) inet_ntop($bin);
    }
}
