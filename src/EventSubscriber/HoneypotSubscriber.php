<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\SuspiciousRequest;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Honeypot: registra 404 em rotas-isca que so bots procuram (APIs de LLM,
 * arquivos de configuracao, paineis comuns). Nao serve nenhum conteudo.
 * Os caminhos ja tratados pelo BotDetectorService (/.env, /wp-login.php etc.)
 * ficam fora da lista para nao gerar registro duplicado.
 */
final class HoneypotSubscriber implements EventSubscriberInterface
{
    private const BAIT_PATHS = [
        '/v1/chat/completions', '/api/v1/chat/completions', '/chat/completions',
        '/openai/v1/chat/completions', '/v1/completions', '/v1/responses',
        '/v1/embeddings', '/v1/models', '/api/v1/models',
        '/api/generate', '/api/chat', '/api/tags', '/api/show',
        '/openapi.json', '/swagger.json', '/swagger-ui', '/swagger', '/v2/api-docs',
        '/graphql', '/mcp', '/sse',
        '/actuator', '/server-status', '/telescope',
        '/.aws', '/.ssh', '/.svn', '/.hg', '/.ds_store', '/.docker', '/.npmrc',
        '/id_rsa', '/backup.sql', '/dump.sql', '/database.sql', '/config.json',
        '/wp-content', '/wp-includes', '/wp-json',
        '/vendor/phpunit', '/cgi-bin', '/boaform', '/jenkins', '/solr',
        '/manager/html', '/owa', '/autodiscover',
    ];

    private const AI_PREFIXES = ['/v1/', '/api/v1/', '/openai/', '/chat/', '/api/generate', '/api/chat', '/api/tags', '/api/show'];

    private const DEDUPE_TTL = 60;

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'cache.app')]
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', 0]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest() || !$event->getThrowable() instanceof NotFoundHttpException) {
            return;
        }

        $request = $event->getRequest();
        $path    = $this->normalize($request->getPathInfo());

        if (!$this->isBait($path)) {
            return;
        }

        $this->record($request, $path);
        $event->setResponse($this->baitResponse($path));
    }

    private function normalize(string $raw): string
    {
        $path = strtolower(rtrim(rawurldecode($raw), '/'));
        $path = (string) preg_replace('/[^\x20-\x7E]/', '?', $path);

        return $path === '' ? '/' : $path;
    }

    private function isBait(string $path): bool
    {
        foreach (self::BAIT_PATHS as $bait) {
            if ($path === $bait || str_starts_with($path, $bait . '/')) {
                return true;
            }
        }

        return false;
    }

    private function baitResponse(string $path): Response
    {
        foreach (self::AI_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return new JsonResponse(
                    ['error' => ['message' => 'Not Found', 'type' => 'invalid_request_error', 'code' => 'not_found']],
                    Response::HTTP_NOT_FOUND
                );
            }
        }

        return new Response('Not Found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function record(Request $request, string $path): void
    {
        $ip  = substr($request->getClientIp() ?? 'unknown', 0, 45);
        $key = 'honeypot_seen_' . md5($ip . '|' . $path);

        $isNew = false;
        try {
            $this->cache->get($key, static function (ItemInterface $item) use (&$isNew): int {
                $item->expiresAfter(self::DEDUPE_TTL);
                $isNew = true;

                return 1;
            });
        } catch (\Throwable) {
            $isNew = true;
        }

        if (!$isNew) {
            return;
        }

        try {
            if (!$this->em->isOpen()) {
                return;
            }

            $record = (new SuspiciousRequest())
                ->setIp($ip)
                ->setUserAgent(mb_substr((string) $request->headers->get('User-Agent', ''), 0, 500))
                ->setPath(mb_substr($path, 0, 500))
                ->setReasons('honeypot:' . mb_substr($path, 0, 200))
                ->setAction('flag')
                ->setCreatedAt(new \DateTimeImmutable());

            $this->em->persist($record);
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->logger->warning('Honeypot: falha ao registrar requisicao', ['erro' => $e->getMessage()]);
        }
    }
}
