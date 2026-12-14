<?php

declare(strict_types=1);

namespace DomainSystem\Plugins\nobreak_shield\Services;

use DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface;

/**
 * Validação real de identidade de crawlers oficiais (Googlebot e Bingbot):
 *  1. Fast-path em 0ms via faixas IPv4 CIDR oficiais.
 *  2. Fallback via Reverse DNS + Forward-Confirmed DNS (FCrDNS) com cache em disco (24h).
 *  3. Qualquer IP não oficial declarando "Googlebot" ou "Bingbot" é marcado como STATUS_SPOOFED_BOT.
 */
class BotIdentityVerifier implements BotIdentityVerifierInterface
{
    /** @var array<int, string> */
    private const GOOGLE_UA_SIGNATURES = [
        'googlebot',
        'google-inspectiontool',
        'adsbot-google',
        'mediapartners-google',
        'storebot-google',
    ];

    /** @var array<int, string> */
    private const BING_UA_SIGNATURES = [
        'bingbot',
        'adidxbot',
    ];

    /** @var array<int, string> */
    private const GOOGLE_CIDRS = [
        '66.249.64.0/19',
        '64.233.160.0/19',
        '72.14.192.0/18',
        '209.85.128.0/17',
        '216.239.32.0/19',
        '192.178.4.0/22',
        '34.100.182.96/28',
    ];

    /** @var array<int, string> */
    private const BING_CIDRS = [
        '40.77.167.0/24',
        '157.55.39.0/24',
        '207.46.13.0/24',
        '52.167.144.0/24',
        '13.66.139.0/24',
    ];

    /** @var array<int, string> */
    private const GOOGLE_RDNS_SUFFIXES = [
        '.googlebot.com',
        '.google.com',
        '.googleusercontent.com',
    ];

    /** @var array<int, string> */
    private const BING_RDNS_SUFFIXES = [
        '.search.msn.com',
    ];

    private string $cacheDir;
    private int $cacheTtlSeconds;
    /** @var callable|null */
    private $reverseDnsResolver;
    /** @var callable|null */
    private $forwardDnsResolver;
    private bool $allowNetworkDns;

    public function __construct(
        ?string $cacheDir = null,
        int $cacheTtlSeconds = 86400,
        ?callable $reverseDnsResolver = null,
        ?callable $forwardDnsResolver = null,
        ?bool $allowNetworkDns = null
    ) {
        if ($cacheDir !== null && $cacheDir !== '') {
            $this->cacheDir = rtrim($cacheDir, '/\\');
        } elseif (defined('DOMAIN_SYSTEM_ROOT')) {
            $this->cacheDir = rtrim((string)DOMAIN_SYSTEM_ROOT, '/\\') . '/temp/rate_limit';
        } else {
            $this->cacheDir = sys_get_temp_dir() . '/ds_rate_limit';
        }
        $this->cacheTtlSeconds = max(300, $cacheTtlSeconds);
        $this->reverseDnsResolver = $reverseDnsResolver;
        $this->forwardDnsResolver = $forwardDnsResolver;
        // Em CLI (testes unitários), evita DNS externo real salvo quando resolvers são injetados ou explicitamente habilitado
        $this->allowNetworkDns = $allowNetworkDns ?? (PHP_SAPI !== 'cli' || $reverseDnsResolver !== null);
    }

    public function verify(string $ip, string $userAgent): string
    {
        $uaLower = strtolower(trim($userAgent));
        if ($uaLower === '') {
            return self::STATUS_NONE;
        }

        $family = $this->detectClaimedFamily($uaLower);
        if ($family === null) {
            return self::STATUS_NONE;
        }

        $cleanIp = trim($ip);
        if (filter_var($cleanIp, FILTER_VALIDATE_IP) === false) {
            return self::STATUS_SPOOFED_BOT;
        }

        // 1. Fast-path via faixas CIDR oficiais (0ms, sem DNS)
        $cidrs = $family === 'google' ? self::GOOGLE_CIDRS : self::BING_CIDRS;
        if ($this->ipMatchesAnyCidr($cleanIp, $cidrs)) {
            return self::STATUS_VERIFIED_GOOD_BOT;
        }

        // 2. Cache em disco (24h) para resultados de rDNS/fDNS
        $cacheKey = 'bot_id_' . md5($family . '|' . $cleanIp) . '.dat';
        $cached = $this->readCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // 3. Reverse DNS + Forward-Confirmed DNS (FCrDNS)
        $isAuthentic = false;
        if ($this->allowNetworkDns) {
            $suffixes = $family === 'google' ? self::GOOGLE_RDNS_SUFFIXES : self::BING_RDNS_SUFFIXES;
            $isAuthentic = $this->verifyByForwardConfirmedDns($cleanIp, $suffixes);
        }

        $result = $isAuthentic ? self::STATUS_VERIFIED_GOOD_BOT : self::STATUS_SPOOFED_BOT;
        $this->writeCache($cacheKey, $result);

        return $result;
    }

    private function detectClaimedFamily(string $uaLower): ?string
    {
        foreach (self::GOOGLE_UA_SIGNATURES as $sig) {
            if (str_contains($uaLower, $sig)) {
                return 'google';
            }
        }
        foreach (self::BING_UA_SIGNATURES as $sig) {
            if (str_contains($uaLower, $sig)) {
                return 'bing';
            }
        }
        return null;
    }

    /**
     * @param array<int, string> $suffixes
     */
    private function verifyByForwardConfirmedDns(string $ip, array $suffixes): bool
    {
        try {
            $host = $this->reverseDnsResolver !== null
                ? (string)($this->reverseDnsResolver)($ip)
                : (string)@gethostbyaddr($ip);

            $hostLower = rtrim(strtolower(trim($host)), '.');
            if ($hostLower === '' || $hostLower === strtolower($ip)) {
                return false;
            }

            $suffixMatched = false;
            foreach ($suffixes as $suffix) {
                if (str_ends_with($hostLower, $suffix)) {
                    $suffixMatched = true;
                    break;
                }
            }
            if (!$suffixMatched) {
                return false;
            }

            $resolvedIps = $this->forwardDnsResolver !== null
                ? (array)($this->forwardDnsResolver)($hostLower)
                : (@gethostbynamel($hostLower) ?: []);

            foreach ($resolvedIps as $resolvedIp) {
                if (is_string($resolvedIp) && strtolower(trim($resolvedIp)) === strtolower($ip)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }

        return false;
    }

    /**
     * @param array<int, string> $cidrs
     */
    private function ipMatchesAnyCidr(string $ip, array $cidrs): bool
    {
        $ipLong = ip2long($ip);
        if ($ipLong === false) {
            return false;
        }

        foreach ($cidrs as $cidr) {
            $parts = explode('/', $cidr, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $subnetLong = ip2long($parts[0]);
            $bits = (int)$parts[1];
            if ($subnetLong === false || $bits < 0 || $bits > 32) {
                continue;
            }
            $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));
            if (($ipLong & $mask) === ($subnetLong & $mask)) {
                return true;
            }
        }

        return false;
    }

    private function readCache(string $filename): ?string
    {
        $path = $this->cacheDir . '/' . $filename;
        if (!is_file($path)) {
            return null;
        }
        $mtime = (int)@filemtime($path);
        if ($mtime <= 0 || (time() - $mtime) > $this->cacheTtlSeconds) {
            return null;
        }
        $val = trim((string)@file_get_contents($path));
        if ($val === self::STATUS_VERIFIED_GOOD_BOT || $val === self::STATUS_SPOOFED_BOT) {
            return $val;
        }
        return null;
    }

    private function writeCache(string $filename, string $value): void
    {
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
            return;
        }
        $path = $this->cacheDir . '/' . $filename;
        @file_put_contents($path, $value, LOCK_EX);
    }
}
