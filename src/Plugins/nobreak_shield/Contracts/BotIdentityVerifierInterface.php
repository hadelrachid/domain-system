<?php

declare(strict_types=1);

namespace DomainSystem\Plugins\nobreak_shield\Contracts;

/**
 * Verificador de identidade real de buscadores (Googlebot, Bingbot, etc.)
 * via faixas oficiais de IP (CIDR) + validação rDNS/fDNS cacheada em disco.
 */
interface BotIdentityVerifierInterface
{
    public const STATUS_VERIFIED_GOOD_BOT = 'verified_good_bot';
    public const STATUS_SPOOFED_BOT       = 'spoofed_bot';
    public const STATUS_NONE              = 'none';

    /**
     * Avalia se o IP realmente pertence ao buscador declarado no User-Agent.
     *
     * @return self::STATUS_VERIFIED_GOOD_BOT|self::STATUS_SPOOFED_BOT|self::STATUS_NONE
     */
    public function verify(string $ip, string $userAgent): string;
}
