<?php

namespace App\Service;

use App\Entity\SuspiciousRequest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

class BotDetectorService
{
    private const MALICIOUS_UA_PATTERNS = [
        '/masscan/i', '/zgrab/i', '/nikto/i', '/sqlmap/i', '/nmap/i',
        '/python-requests/i', '/go-http-client/i', '/libwww-perl/i',
        '/wget\//i', '/curl\/[0-2]\./i', '/scrapy/i', '/nuclei/i',
        '/dirbuster/i', '/gobuster/i', '/wfuzz/i', '/hydra/i',
        '/metasploit/i', '/nessus/i', '/acunetix/i', '/burpsuite/i',
    ];

    private const SUSPICIOUS_PATHS = [
        '/.env', '/wp-admin', '/wp-login.php', '/xmlrpc.php',
        '/phpmyadmin', '/.git/config', '/admin/config.php',
        '/shell.php', '/c99.php', '/r57.php', '/config.bak',
        '/etc/passwd', '/proc/self/environ',
    ];

    /** TTL do cache de rate-limit por IP (segundos). */
    private const RATE_CACHE_TTL = 5;

    /** Acessos a rotas-isca (honeypot) na janela para bloquear o IP. */
    private const HONEYPOT_BLOCK_THRESHOLD = 3;
    private const HONEYPOT_WINDOW = '-1 hour';

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'cache.app')]
        private readonly CacheInterface $cache,
    ) {}

    public function analyze(Request $request): array
    {
        $ip      = $request->getClientIp() ?? 'unknown';
        $ua      = $request->headers->get('User-Agent', '');
        $path    = $request->getPathInfo();
        $reasons = [];

        // Reincidente em rotas-isca: bloqueia sem gravar de novo (ja ha registros).
        if ($ip !== 'unknown' && $this->isHoneypotRepeater($ip)) {
            return ['action' => 'block', 'reasons' => ['honeypot_repeat']];
        }

        foreach (self::MALICIOUS_UA_PATTERNS as $pattern) {
            if (preg_match($pattern, $ua)) {
                $reasons[] = 'malicious_ua';
                break;
            }
        }

        if (empty(trim($ua))) {
            $reasons[] = 'empty_user_agent';
        }

        foreach (self::SUSPICIOUS_PATHS as $suspiciousPath) {
            if (stripos($path, $suspiciousPath) !== false) {
                $reasons[] = 'suspicious_path:' . $suspiciousPath;
                break;
            }
        }

        if ($this->isRateLimitExceeded($ip)) {
            $reasons[] = 'rate_limit_exceeded';
        }

        if (!empty($reasons)) {
            $isMaliciousUa = in_array('malicious_ua', $reasons);
            $action        = ($isMaliciousUa || count($reasons) >= 2) ? 'block' : 'flag';
            $this->persistSuspicion($ip, $ua, $path, $reasons, $action);

            return ['action' => $action, 'reasons' => $reasons];
        }

        return ['action' => 'allow'];
    }

    /**
     * Conta registros suspeitos do IP no ultimo minuto, nao todo o trafego.
     * Mantem uma unica leitura de cache, com TTL explicito de 5 segundos.
     */
    private function isRateLimitExceeded(string $ip): bool
    {
        // A versao ignora zeros sem TTL deixados pela implementacao anterior.
        $cacheKey = 'bot_rate_v2_' . md5($ip);

        $count = $this->cache->get($cacheKey, function (ItemInterface $item) use ($ip): int {
            $item->expiresAfter(self::RATE_CACHE_TTL);
            $since = new \DateTimeImmutable('-1 minute');

            return $this->em
                ->getRepository(SuspiciousRequest::class)
                ->countRecentByIp($ip, $since);
        }, 0.0);

        return $count > 30;
    }

    private function isHoneypotRepeater(string $ip): bool
    {
        $cacheKey = 'honeypot_repeat_v1_' . md5($ip);

        try {
            $count = $this->cache->get($cacheKey, function (ItemInterface $item) use ($ip): int {
                $item->expiresAfter(self::RATE_CACHE_TTL);

                return $this->em
                    ->getRepository(SuspiciousRequest::class)
                    ->countHoneypotByIp($ip, new \DateTimeImmutable(self::HONEYPOT_WINDOW));
            }, 0.0);
        } catch (\Throwable) {
            return false;
        }

        return $count >= self::HONEYPOT_BLOCK_THRESHOLD;
    }

    private function persistSuspicion(
        string $ip,
        string $ua,
        string $path,
        array  $reasons,
        string $action
    ): void {
        $record = new SuspiciousRequest();
        $record->setIp($ip)
               ->setUserAgent(mb_substr($ua, 0, 500))
               ->setPath(mb_substr($path, 0, 500))
               ->setReasons(implode(', ', $reasons))
               ->setAction($action)
               ->setCreatedAt(new \DateTimeImmutable());

        $this->em->persist($record);
        $this->em->flush();
    }
}
