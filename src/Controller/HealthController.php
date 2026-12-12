<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sonde de santé pour le healthcheck de Coolify (12/12/2026).
 *
 * Réglage Coolify → Delnyx → Healthcheck : GET http://localhost:8001/health, code 200.
 * Volontairement minimale : pas de Twig, pas de session, une seule requête SQL.
 * La page d'accueil chargeait le portfolio pour répondre ; ici, 200 veut dire
 * « PHP tourne et la base répond », 503 dit lequel des deux manque.
 */
final class HealthController
{
    #[Route('/health', name: 'app_health', methods: ['GET', 'HEAD'])]
    public function __invoke(Connection $connection): Response
    {
        try {
            $connection->executeQuery('SELECT 1')->fetchOne();
        } catch (\Throwable) {
            return new Response("base de données injoignable\n", Response::HTTP_SERVICE_UNAVAILABLE, self::entetes());
        }

        return new Response("ok\n", Response::HTTP_OK, self::entetes());
    }

    /** @return array<string, string> */
    private static function entetes(): array
    {
        return [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ];
    }
}
