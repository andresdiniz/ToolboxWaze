<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Grava uma linha em api_request_log para cada request a /api/*.
 * Roda no kernel.terminate (depois da resposta) e nunca quebra a request.
 * Nao grava corpo, query string nem o valor do token.
 * Requests sem usuario (anonimos / 404 / 401) sao limitados por IP para evitar
 * que visitantes encham a tabela.
 */
final class ApiRequestLogSubscriber implements EventSubscriberInterface
{
    private const LIMITE_ANONIMO_POR_MINUTO = 30;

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

            $this->db->insert('api_request_log', [
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'method' => substr($request->getMethod(), 0, 10),
                'path' => mb_substr($path, 0, 255),
                'route' => ($r = $request->attributes->get('_route')) ? mb_substr((string) $r, 0, 100) : null,
                'status_code' => $event->getResponse()->getStatusCode(),
                'duration_ms' => (int) round((microtime(true) - $inicio) * 1000),
                'auth' => $auth,
                'user_id' => ($user !== null && method_exists($user, 'getId') && $user->getId() !== null) ? (int) $user->getId() : null,
                'user_label' => $user !== null ? mb_substr($user->getUserIdentifier(), 0, 180) : null,
                'ip' => $request->getClientIp(),
                'user_agent' => ($ua = $request->headers->get('User-Agent')) ? mb_substr($ua, 0, 255) : null,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Falha ao gravar api_request_log: ' . $e->getMessage());
        }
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
