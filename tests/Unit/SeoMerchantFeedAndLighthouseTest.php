<?php

declare(strict_types=1);

namespace Tests\Unit;

use DOMDocument;
use DomainSystem\Core\Contracts\OsRuntimeInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\seo\Controllers\SeoPublicFeedController;
use DomainSystem\Plugins\seo\Repositories\PdoPageSpeedAuditRepository;
use DomainSystem\Plugins\seo\Services\GoogleMerchantFeedGenerator;
use DomainSystem\Plugins\seo\Services\PageSpeedAuditService;
use DomainSystem\Plugins\seo\Services\RobotsTxtGenerator;
use DomainSystem\Plugins\seo\Services\XmlSitemapGenerator;
use PDO;
use PHPUnit\Framework\TestCase;

final class SeoMerchantFeedAndLighthouseTest extends TestCase
{
    public function testGoogleMerchantFeedGeneratesValidXmlWithBrlAndFiltersInvalidItems(): void
    {
        $generator = new GoogleMerchantFeedGenerator();
        $xml = $generator->generateGoogleShoppingXml([
            [
                'id'           => 'AE-9001',
                'title'        => 'Lâmpada LED Inteligente & Wi-Fi',
                'description'  => '<b>Controle por voz</b> com Alexa e Google Home.',
                'link'         => 'https://rachidd.xyz/produto/lampada-led-wifi',
                'image_link'   => 'https://rachidd.xyz/img/lampada.webp',
                'availability' => 'in_stock',
                'price'        => 89.9,
                'currency'     => 'BRL',
                'brand'        => 'RachidD Store',
                'product_type' => 'Casa & Iluminação',
            ],
            // Duplicado — ignorado
            [
                'id'         => 'AE-9001',
                'title'      => 'Duplicado',
                'link'       => 'https://rachidd.xyz/produto/duplicado',
                'image_link' => 'https://rachidd.xyz/img/dup.webp',
                'price'      => 50.0,
            ],
            // Preço zero — ignorado
            [
                'id'         => 'AE-ZERO',
                'title'      => 'Sem Preço',
                'link'       => 'https://rachidd.xyz/produto/zero',
                'image_link' => 'https://rachidd.xyz/img/zero.webp',
                'price'      => 0,
            ],
            // Imagem HTTP não segura — ignorado
            [
                'id'         => 'AE-HTTP',
                'title'      => 'Imagem Insegura',
                'link'       => 'https://rachidd.xyz/produto/http',
                'image_link' => 'http://rachidd.xyz/img/http.jpg',
                'price'      => 45.0,
            ],
        ], [
            'title'       => 'RachidD Store',
            'link'        => 'https://rachidd.xyz',
            'description' => 'Loja oficial',
        ]);

        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'Feed Google Shopping XML inválido.');

        $items = $dom->getElementsByTagName('item');
        $this->assertSame(1, $items->length);

        $this->assertStringContainsString('xmlns:g="http://base.google.com/ns/1.0"', $xml);
        $this->assertStringContainsString('<g:id>AE-9001</g:id>', $xml);
        $this->assertStringContainsString('<g:title>Lâmpada LED Inteligente &amp; Wi-Fi</g:title>', $xml);
        $this->assertStringContainsString('<g:price>89.90 BRL</g:price>', $xml);
        $this->assertStringContainsString('<g:availability>in_stock</g:availability>', $xml);
        $this->assertStringNotContainsString('AE-ZERO', $xml);
        $this->assertStringNotContainsString('AE-HTTP', $xml);
    }

    public function testPublicFeedControllerServesGoogleShoppingXml(): void
    {
        $fakeRuntime = new class implements OsRuntimeInterface {
            public function getLink(string $linkName) { return null; }
            public function contributeTo(string $slotName, mixed $payload): void {}
            public function onHook(string $hookName, callable $callback, int $priority = 0): void {}
            public function dispatchHook(string $hookName, mixed ...$payload): void {}
            public function applyFilter(string $filterName, mixed $value, mixed ...$args): mixed
            {
                if ($filterName === 'seo.merchant_feed.collect' && is_array($value)) {
                    $base = (string)($args[0] ?? 'https://rachidd.xyz');
                    $value[] = [
                        'id'         => 'PROD-1',
                        'title'      => 'Câmera Wi-Fi 360',
                        'link'       => $base . '/produto/camera-wifi-360',
                        'image_link' => 'https://rachidd.xyz/img/cam.webp',
                        'price'      => 149.90,
                    ];
                }
                return $value;
            }
            public function bind(string $abstract, callable|string $concrete): void {}
            public function singleton(string $abstract, callable|string $concrete): void {}
            public function make(string $class) { return null; }
            public function has(string $abstract): bool { return false; }
            public function hasLink(string $linkName): bool { return false; }
            public function registerCapability(string $slug, string $context = ''): void {}
        };

        $controller = new SeoPublicFeedController(
            new XmlSitemapGenerator(),
            new RobotsTxtGenerator(),
            $fakeRuntime,
            new GoogleMerchantFeedGenerator()
        );

        $req = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/feed/google-shopping.xml', 'HTTP_HOST' => 'rachidd.xyz', 'HTTPS' => 'on']);
        $resp = $controller->googleShoppingFeed($req);

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertStringContainsString('application/xml', (string)$resp->getHeader('Content-Type'));
        $this->assertStringContainsString('<g:price>149.90 BRL</g:price>', $resp->getContent());
    }

    public function testLighthouseApiUrlQueriesAllFourCategoriesAndParsesScores(): void
    {
        $service = new PageSpeedAuditService();
        $apiUrl = $service->buildGoogleApiUrl('https://rachidd.xyz', 'mobile');

        $this->assertStringContainsString('category=performance', $apiUrl);
        $this->assertStringContainsString('category=seo', $apiUrl);
        $this->assertStringContainsString('category=accessibility', $apiUrl);
        $this->assertStringContainsString('category=best-practices', $apiUrl);

        $mockPayload = [
            'lighthouseResult' => [
                'categories' => [
                    'performance'    => ['score' => 0.97],
                    'seo'            => ['score' => 1.0],
                    'accessibility'  => ['score' => 0.94],
                    'best-practices' => ['score' => 0.96],
                ],
                'audits' => [
                    'largest-contentful-paint' => ['displayValue' => '1.3 s'],
                    'cumulative-layout-shift'  => ['displayValue' => '0.002'],
                    'interaction-to-next-paint'=> ['displayValue' => '32 ms'],
                    'first-contentful-paint'   => ['displayValue' => '0.7 s'],
                    'server-response-time'     => ['displayValue' => '95 ms'],
                ],
            ],
        ];

        $parsed = $service->parseGoogleLighthouseReport('https://rachidd.xyz', 'mobile', $mockPayload, '2026-12-01 21:00:00');

        $this->assertSame(97, $parsed['score']);
        $this->assertSame(100, $parsed['seo_score']);
        $this->assertSame(94, $parsed['accessibility_score']);
        $this->assertSame(96, $parsed['best_practices_score']);
    }

    public function testRepositoryMigratesLegacyTableAndPersistsFourPillars(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Simula tabela legada (sem seo_score, accessibility_score, best_practices_score)
        $pdo->exec("
            CREATE TABLE domain_seo_audits (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                url TEXT NOT NULL,
                strategy TEXT NOT NULL,
                score INTEGER NOT NULL,
                source TEXT NOT NULL DEFAULT 'google_pagespeed_api',
                lcp TEXT NULL, cls TEXT NULL, inp TEXT NULL, fcp TEXT NULL, ttfb TEXT NULL,
                metrics_json TEXT NULL, opportunities_json TEXT NULL, ai_diagnostics_json TEXT NULL,
                raw_report_url TEXT NULL, created_at DATETIME NOT NULL
            )
        ");

        $repo = new PdoPageSpeedAuditRepository($pdo);
        $repo->save([
            'url'                  => 'https://rachidd.xyz',
            'strategy'             => 'mobile',
            'score'                => 97,
            'seo_score'            => 100,
            'accessibility_score'  => 95,
            'best_practices_score' => 96,
            'lcp'                  => '1.2 s',
            'cls'                  => '0.00',
            'inp'                  => '30 ms',
            'audited_at'           => '2026-12-01 21:05:00',
        ]);

        $summary = $repo->getSummaryForAi();
        $mobile = $summary['latest_audits']['mobile'];
        $this->assertSame(97, $mobile['score']);
        $this->assertSame(100, $mobile['seo_score']);
        $this->assertSame(95, $mobile['accessibility_score']);
        $this->assertSame(96, $mobile['best_practices_score']);
    }
}
