<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\marketplace\DTO\MarketplaceItem;
use DomainSystem\Plugins\marketplace\Services\PluginDependencyResolver;
use DomainSystem\Plugins\marketplace\Services\PluginMarketplaceCatalog;
use DomainSystem\Plugins\marketplace\Services\ThemeMarketplaceCatalog;
use PHPUnit\Framework\TestCase;

final class MarketplaceCatalogAndDepsTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = sys_get_temp_dir() . '/ds_marketplace_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempRoot . '/src/Plugins/commerce', 0777, true);
        mkdir($this->tempRoot . '/src/Plugins/seo', 0777, true);
        mkdir($this->tempRoot . '/src/Plugins/core_guard', 0777, true);
        mkdir($this->tempRoot . '/src/Plugins/flextheme/themes/rachidd_store', 0777, true);

        file_put_contents($this->tempRoot . '/src/Plugins/commerce/plugin.json', json_encode(['slug' => 'commerce', 'version' => '2.8.8']));
        file_put_contents($this->tempRoot . '/src/Plugins/seo/plugin.json', json_encode(['slug' => 'seo', 'version' => '2.8.6']));
        file_put_contents($this->tempRoot . '/src/Plugins/core_guard/plugin.json', json_encode(['slug' => 'core_guard', 'version' => '1.0.0', 'core' => true]));
        file_put_contents($this->tempRoot . '/src/Plugins/flextheme/themes/rachidd_store/theme.json', json_encode(['name' => 'rachidd_store', 'version' => '1.0.1']));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempRoot);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function testPluginCatalogComputesStatusesAndEnrichesOfficialMetadata(): void
    {
        $remoteJson = (string)json_encode([
            'plugins' => [
                'domain_drop' => [
                    'slug'         => 'domain_drop',
                    'version'      => '2.10.24',
                    'description'  => 'Dropshipping AliExpress',
                    'download_url' => 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/domain_drop.zip',
                    'sha256'       => str_repeat('a', 64),
                    'size_bytes'   => 102400,
                ],
                'commerce' => [
                    'slug'         => 'commerce',
                    'version'      => '2.8.8',
                    'description'  => 'E-commerce',
                    'download_url' => 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/commerce.zip',
                    'sha256'       => str_repeat('b', 64),
                    'size_bytes'   => 90000,
                ],
                'seo' => [
                    'slug'         => 'seo',
                    'version'      => '2.9.4',
                    'description'  => 'SEO Hub',
                    'download_url' => 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/seo.zip',
                    'sha256'       => str_repeat('c', 64),
                    'size_bytes'   => 80000,
                ],
                'core_guard' => [
                    'slug'         => 'core_guard',
                    'version'      => '2.0.0',
                    'description'  => 'Ring 0 Protected',
                    'download_url' => 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/core_guard.zip',
                    'sha256'       => str_repeat('d', 64),
                ],
            ],
        ]);

        $calls = 0;
        $catalog = new PluginMarketplaceCatalog(
            basePath: $this->tempRoot,
            httpFetcher: function () use (&$calls, $remoteJson): string {
                $calls++;
                return $remoteJson;
            }
        );

        $items = $catalog->listItems(false);
        $this->assertCount(4, $items);
        $this->assertSame(1, $calls);

        // Segunda chamada usa cache (0 chamadas HTTP extras)
        $catalog->listItems(false);
        $this->assertSame(1, $calls);

        $bySlug = [];
        foreach ($items as $it) {
            $bySlug[$it->slug] = $it;
        }

        $this->assertSame(MarketplaceItem::STATUS_AVAILABLE, $bySlug['domain_drop']->status);
        $this->assertSame(['commerce'], $bySlug['domain_drop']->dependencies);
        $this->assertSame('https://github.com/hadelrachid/domain_drop', $bySlug['domain_drop']->repository);
        $this->assertTrue($bySlug['domain_drop']->verified);

        $this->assertSame(MarketplaceItem::STATUS_INSTALLED, $bySlug['commerce']->status);
        $this->assertSame(MarketplaceItem::STATUS_UPDATE_AVAILABLE, $bySlug['seo']->status);
        $this->assertSame('2.8.6', $bySlug['seo']->installedVersion);
        $this->assertSame(MarketplaceItem::STATUS_CORE_PROTECTED, $bySlug['core_guard']->status);

        // Degradação graciosa offline: usa último cache válido mesmo com forceRefresh=true se fetch falhar
        $offlineCatalog = new PluginMarketplaceCatalog(
            basePath: $this->tempRoot,
            httpFetcher: static fn (): ?string => null
        );
        $offlineItems = $offlineCatalog->listItems(true);
        $this->assertCount(4, $offlineItems);
    }

    public function testThemeCatalogDetectsUpdateAvailableForRachiddStore(): void
    {
        $remoteJson = (string)json_encode([
            'themes' => [
                'rachidd_store' => [
                    'name'         => 'rachidd_store',
                    'title'        => 'RachidD Store',
                    'version'      => '1.0.2',
                    'author'       => 'Rachid',
                    'description'  => 'Tema oficial',
                    'repository'   => 'https://github.com/hadelrachid/rachidd_store',
                    'download_url' => 'https://github.com/hadelrachid/rachidd_store/releases/latest/download/rachidd_store.zip',
                    'sha256'       => str_repeat('e', 64),
                    'size_bytes'   => 2104080,
                ],
                'novo_tema' => [
                    'name'         => 'novo_tema',
                    'title'        => 'Novo Tema',
                    'version'      => '1.0.0',
                    'repository'   => 'https://github.com/hadelrachid/novo_tema',
                    'sha256'       => str_repeat('f', 64),
                ],
            ],
        ]);

        $catalog = new ThemeMarketplaceCatalog(
            basePath: $this->tempRoot,
            httpFetcher: static fn (): string => $remoteJson
        );

        $rachidd = $catalog->findBySlug('rachidd_store');
        $this->assertNotNull($rachidd);
        $this->assertSame('theme', $rachidd->type);
        $this->assertSame(MarketplaceItem::STATUS_UPDATE_AVAILABLE, $rachidd->status);
        $this->assertSame('1.0.1', $rachidd->installedVersion);
        $this->assertSame('1.0.2', $rachidd->version);

        $novo = $catalog->findBySlug('novo_tema');
        $this->assertNotNull($novo);
        $this->assertSame(MarketplaceItem::STATUS_AVAILABLE, $novo->status);
        $this->assertStringContainsString('/releases/latest/download/novo_tema.zip', $novo->downloadUrl);
    }

    public function testDependencyResolverComputesInstallOrderAndPreventsCycles(): void
    {
        $makeItem = static fn (string $slug, array $deps): MarketplaceItem => new MarketplaceItem(
            slug: $slug,
            type: 'plugin',
            title: $slug,
            description: '',
            version: '1.0.0',
            installedVersion: null,
            status: MarketplaceItem::STATUS_AVAILABLE,
            author: 'Rachid',
            category: 'ecommerce',
            ring: 3,
            verified: true,
            featured: true,
            repository: 'https://github.com/hadelrachid/' . $slug,
            downloadUrl: 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/' . $slug . '.zip',
            sha256: str_repeat('1', 64),
            sizeBytes: 1000,
            dependencies: $deps
        );

        $catalog = [
            'commerce'    => $makeItem('commerce', []),
            'domain_drop' => $makeItem('domain_drop', ['commerce']),
            'cycle_a'     => $makeItem('cycle_a', ['cycle_b']),
            'cycle_b'     => $makeItem('cycle_b', ['cycle_a']),
        ];

        $resolver = new PluginDependencyResolver();

        $this->assertSame(['commerce'], $resolver->findMissingDependencies($catalog['domain_drop'], []));
        $this->assertSame([], $resolver->findMissingDependencies($catalog['domain_drop'], ['commerce']));

        // Ordem topológica sem commerce instalado -> commerce primeiro, depois domain_drop
        $this->assertSame(
            ['commerce', 'domain_drop'],
            $resolver->resolveInstallOrder('domain_drop', $catalog, [])
        );

        // Com commerce já instalado -> apenas domain_drop
        $this->assertSame(
            ['domain_drop'],
            $resolver->resolveInstallOrder('domain_drop', $catalog, ['commerce'])
        );

        // Ciclo A <-> B não causa recursão infinita
        $cycleOrder = $resolver->resolveInstallOrder('cycle_a', $catalog, []);
        $this->assertSame(['cycle_b', 'cycle_a'], $cycleOrder);
    }
}
