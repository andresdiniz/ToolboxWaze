<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Entity\WmeDispositivo;
use App\Security\WmeDeviceAuthenticator;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Grava uma linha em api_request_log para cada request a /api/*.
 * Roda no kernel.terminate (depois da resposta) e nunca quebra a request.
 * Nao grava corpo da requisicao, query string nem o valor de tokens: trechos
 * hexadecimais longos do caminho (ex.: link de confirmacao) sao mascarados.
 * Em respostas 4xx/5xx guarda o codigo e a mensagem do erro para apoio ao suporte.
 * Requests sem usuario (anonimos / 404 / 401) sao limitados por IP para evitar
 * que visitantes encham a tabela.
 * GET no link de confirmacao de um dispositivo que ja esta ativo (ex.: scanner
 * do Gmail abrindo o link depois do uso) nao e registrado: nao e erro de suporte.
 */
final class ApiRequestLogSubscriber implements EventSubscriberInterface
{
    private const LIMITE_ANONIMO_POR_MINUTO = 30;
    private const MAX_JSON_BYTES = 65536;

    private const MENSAGENS_FIXAS = [
        'link_invalido' => 'Link invalido ou ja usado',
        'link_expirado' => 'Link expirado',
        'conta_indisponivel' => 'Conta indisponivel',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly TokenStorageInterface $tokens,
        private readonly LoggerInterface $logger,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => ['onTerminate', -64]];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if (!str_starts_with($path, '/api/')) {
            return;
        }

        try {
            $inicio = (float) $request->server->get('REQUEST_TIME_FLOAT', microtime(true));
            $user = $this->tokens->getToken()?->getUser();

            if ($user === null && !$this->permitirAnonimo($request->getClientIp())) {
                return;
            }

            $auth = match (true) {
                str_starts_with($path, '/api/wme/') => 'wme',
                $request->headers->has('X-API-TOKEN') => 'token',
                $user !== null => 'sessao',
                default => 'anonimo',
            };

            $response = $event->getResponse();
            $status = $response->getStatusCode();

            if ($this->ehLinkJaUsado($request, $path, $status)) {
                return;
            }

            $row = [
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'method' => substr($request->getMethod(), 0, 10),
                'path' => mb_substr($this->mascararCaminho($path), 0, 255),
                'route' => ($r = $request->attributes->get('_route')) ? mb_substr((string) $r, 0, 100) : null,
                'status_code' => $status,
                'duration_ms' => (int) round((microtime(true) - $inicio) * 1000),
                'auth' => $auth,
                'user_id' => ($user !== null && method_exists($user, 'getId') && $user->getId() !== null) ? (int) $user->getId() : null,
                'user_label' => $user !== null ? mb_substr($user->getUserIdentifier(), 0, 180) : null,
                'ip' => $request->getClientIp(),
                'user_agent' => ($ua = $request->headers->get('User-Agent')) ? mb_substr($ua, 0, 255) : null,
            ];

            try {
                $this->db->insert('api_request_log', $row + $this->detalhes($request, $response, $user, $path, $status));
            } catch (\Throwable) {
                // Migration das colunas de suporte ainda nao aplicada: grava no formato anterior.
                $this->db->insert('api_request_log', $row);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Falha ao gravar api_request_log: ' . $e->getMessage());
        }
    }

    /**
     * GET com 400 no link de confirmacao de um dispositivo que ja esta ativo:
     * o link e de uso unico e costuma ser reaberto por scanners de e-mail.
     * Links invalidos de dispositivos pendentes continuam sendo registrados.
     */
    private function ehLinkJaUsado(Request $request, string $path, int $status): bool
    {
        if ($status !== 400 || !$request->isMethod('GET')) {
            return false;
        }

        if (preg_match('#^/api/wme/confirmar/(\d+)/#', $path, $m) !== 1) {
            return false;
        }

        try {
            $estado = $this->db->fetchOne('SELECT estado FROM wme_dispositivo WHERE id = ?', [(int) $m[1]]);
        } catch (\Throwable) {
            return false;
        }

        return $estado === WmeDispositivo::ESTADO_ATIVO;
    }

    private function mascararCaminho(string $path): string
    {
        return (string) preg_replace('#/[a-fA-F0-9]{32,}#', '/***', $path);
    }

    /** @return array{error_code: ?string, error_message: ?string, apelido: ?string, device_id: ?int} */
    private function detalhes(Request $request, Response $response, mixed $user, string $path, int $status): array
    {
        [$codigo, $mensagem] = $status >= 400
            ? $this->erro($response, $path, $status)
            : [null, null];

        $device = $request->attributes->get(WmeDeviceAuthenticator::ATTR_DISPOSITIVO);
        $deviceId = null;
        $apelido = null;

        if ($device instanceof WmeDispositivo) {
            $deviceId = $device->getId();
            $apelido = $device->getApelidoDeclarado();
        }

        if ($deviceId === null && preg_match('#^/api/wme/confirmar/(\d+)/#', $path, $m) === 1) {
            $deviceId = (int) $m[1];
        }

        if (!is_string($apelido) && $user instanceof User) {
            $apelido = $user->getWazeNickname();
        }

        return [
            'error_code' => $codigo,
            'error_message' => $mensagem,
            'apelido' => is_string($apelido) && $apelido !== '' ? $this->limpar($apelido, 60) : null,
            'device_id' => $deviceId,
        ];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function erro(Response $response, string $path, int $status): array
    {
        $codigo = null;
        $mensagem = null;

        if (str_contains((string) $response->headers->get('Content-Type', ''), 'json')) {
            $raw = $response->getContent();

            if (is_string($raw) && $raw !== '' && strlen($raw) <= self::MAX_JSON_BYTES) {
                $dados = json_decode($raw, true);

                if (is_array($dados)) {
                    $c = $dados['codigo'] ?? $dados['code'] ?? null;
                    $m = $dados['message'] ?? $dados['detail'] ?? null;
                    $codigo = is_string($c) ? $c : null;
                    $mensagem = is_string($m) ? $m : null;
                }
            }
        }

        if ($codigo === null && str_starts_with($path, '/api/wme/confirmar/')) {
            $codigo = match ($status) {
                400 => 'link_invalido',
                410 => 'link_expirado',
                403 => 'conta_indisponivel',
                default => null,
            };
        }

        $codigo ??= match (true) {
            $status === 401 => 'nao_autenticado',
            $status === 403 => 'acesso_negado',
            $status === 404 => 'nao_encontrado',
            $status === 405 => 'metodo_nao_permitido',
            $status === 429 => 'limite_excedido',
            $status >= 500 => 'erro_interno',
            default => 'http_' . $status,
        };

        $codigo = substr((string) preg_replace('/[^a-zA-Z0-9_.:-]/', '', $codigo), 0, 60);
        $mensagem ??= self::MENSAGENS_FIXAS[$codigo] ?? null;

        return [
            $codigo !== '' ? $codigo : 'http_' . $status,
            $mensagem !== null ? $this->limpar($mensagem, 255) : null,
        ];
    }

    private function limpar(string $texto, int $max): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $texto), 0, $max);
    }

    private function permitirAnonimo(?string $ip): bool
    {
        try {
            $item = $this->cache->getItem('apilog_anon_' . md5((string) $ip));
            $n = $item->isHit() ? (int) $item->get() : 0;
            if ($n >= self::LIMITE_ANONIMO_POR_MINUTO) {
                return false;
            }
            $item->set($n + 1);
            $item->expiresAfter(60);
            $this->cache->save($item);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
