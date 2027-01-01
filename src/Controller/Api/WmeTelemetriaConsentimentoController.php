<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\WmeDispositivo;
use App\Security\WmeDeviceAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Registra a escolha do usuario sobre a telemetria de uso do userscript WME (LGPD).
 * Autenticacao: firewall api_wme (WmeDeviceAuthenticator, header X-API-TOKEN).
 * Corpo: {"consentido": true|false}
 */
final class WmeTelemetriaConsentimentoController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Route('/api/wme/telemetria/consentimento', name: 'api_wme_telemetria_consentimento', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true, 4);
        if (!is_array($payload) || !array_key_exists('consentido', $payload) || !is_bool($payload['consentido'])) {
            return new JsonResponse(['ok' => false, 'error' => 'Corpo invalido: esperado {"consentido": true|false}.'], 400);
        }

        $consentido = $payload['consentido'];
        $device = $request->attributes->get(WmeDeviceAuthenticator::ATTR_DISPOSITIVO);

        // Token legado (sem dispositivo): nao ha onde registrar; telemetria segue bloqueada.
        if (!$device instanceof WmeDispositivo) {
            return new JsonResponse(['ok' => true, 'registrado' => false, 'consentido' => false]);
        }

        if ($device->isTelemetriaConsentida() !== $consentido || $device->getTelemetriaConsentimentoEm() === null) {
            $device->definirConsentimentoTelemetria($consentido);
            $this->em->flush();
        }

        return new JsonResponse(['ok' => true, 'registrado' => true, 'consentido' => $device->isTelemetriaConsentida()]);
    }
}
