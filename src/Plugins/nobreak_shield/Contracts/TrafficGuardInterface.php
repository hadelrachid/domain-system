<?php

declare(strict_types=1);

namespace DomainSystem\Plugins\nobreak_shield\Contracts;

use DomainSystem\Core\Http\Response;

/**
 * Contrato do No-Break Shield (Ring 1 — Proteção contra bots abusivos, rajadas e excesso de concorrência).
 * Opera sem depender de MySQL (armazenamento ultraleve em disco) antes do dispatch de rotas.
 */
interface TrafficGuardInterface
{
    /**
     * Inspeciona uma requisição HTTP antes de abrir conexões pesadas (MySQL/Controllers).
     * Retorna uma Response (403/429/503) para barrar/enfileirar, ou null para liberar.
     */
    public function inspect(
        string $uri,
        string $method,
        string $ip,
        string $userAgent,
        bool $isAuthenticated = false
    ): ?Response;

    /**
     * Libera explicitamente o slot de concorrência adquirido durante inspect().
     */
    public function releaseSlot(): void;
}
