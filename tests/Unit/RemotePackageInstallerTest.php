<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\marketplace\DTO\MarketplaceItem;
use DomainSystem\Plugins\marketplace\Services\RemotePackageInstaller;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class RemotePackageInstallerTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = sys_get_temp_dir() . '/ds_installer_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempRoot . '/src/Plugins', 0777, true);
        mkdir($this->tempRoot . '/src/Plugins/flextheme/themes', 0777, true);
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

    /**
     * @param array<string, string> $files
     * @return array{path: string, sha256: string}
     */
    private function createTestZip(array $files): array
    {
        $zipPath = $this->tempRoot . '/fixture_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return [
            'path'   => $zipPath,
            'sha256' => strtolower((string)hash_file('sha256', $zipPath)),
        ];
    }

    private function makeItem(array $overrides = []): MarketplaceItem
    {
        return new MarketplaceItem(
            slug: (string)($overrides['slug'] ?? 'sample_plugin'),
            type: (string)($overrides['type'] ?? 'plugin'),
            title: 'Sample',
            description: 'Test',
            version: (string)($overrides['version'] ?? '1.2.0'),
            installedVersion: null,
            status: (string)($overrides['status'] ?? MarketplaceItem::STATUS_AVAILABLE),
            author: 'Rachid',
            category: 'utilities',
            ring: 3,
            verified: true,
            featured: false,
            repository: 'https://github.com/hadelrachid/sample_plugin',
            downloadUrl: (string)($overrides['downloadUrl'] ?? 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/sample_plugin.zip'),
            sha256: (string)($overrides['sha256'] ?? str_repeat('a', 64)),
            sizeBytes: 1024
        );
    }

    public function testInstallsValidPluginAndVerifiesSha256(): void
    {
        $fixture = $this->createTestZip([
            'sample_plugin/plugin.json' => json_encode(['slug' => 'sample_plugin', 'version' => '1.2.0']),
            'sample_plugin/Plugin.php'  => "<?php\n// ok\n",
        ]);

        $installer = new RemotePackageInstaller(
            $this->tempRoot,
            static fn (string $url, string $dest): bool => copy($fixture['path'], $dest)
        );

        $item = $this->makeItem(['sha256' => $fixture['sha256']]);
        $result = $installer->install($item, $this->tempRoot . '/src/Plugins', 'plugin');

        $this->assertTrue($result->success, $result->message);
        $this->assertFalse($result->wasUpdate);
        $this->assertSame('1.2.0', $result->installedVersion);
        $this->assertFileExists($this->tempRoot . '/src/Plugins/sample_plugin/plugin.json');
        $this->assertFileExists($this->tempRoot . '/src/Plugins/sample_plugin/Plugin.php');
    }

    public function testInstallsValidThemePackage(): void
    {
        $fixture = $this->createTestZip([
            'aurora_theme/theme.json' => json_encode(['name' => 'aurora_theme', 'version' => '1.0.0']),
            'aurora_theme/index.php'  => "<?php echo 'Aurora';",
        ]);

        $installer = new RemotePackageInstaller(
            $this->tempRoot,
            static fn (string $url, string $dest): bool => copy($fixture['path'], $dest)
        );

        $item = $this->makeItem([
            'slug'        => 'aurora_theme',
            'type'        => 'theme',
            'version'     => '1.0.0',
            'downloadUrl' => 'https://github.com/hadelrachid/aurora_theme/releases/latest/download/aurora_theme.zip',
            'sha256'      => $fixture['sha256'],
        ]);

        $result = $installer->install($item, $this->tempRoot . '/src/Plugins/flextheme/themes', 'theme');
        $this->assertTrue($result->success, $result->message);
        $this->assertFileExists($this->tempRoot . '/src/Plugins/flextheme/themes/aurora_theme/theme.json');
        $this->assertFileExists($this->tempRoot . '/src/Plugins/flextheme/themes/aurora_theme/index.php');
    }

    public function testRejectsInvalidSha256Hash(): void
    {
        $fixture = $this->createTestZip([
            'sample_plugin/plugin.json' => json_encode(['slug' => 'sample_plugin', 'version' => '1.2.0']),
        ]);

        $installer = new RemotePackageInstaller(
            $this->tempRoot,
            static fn (string $url, string $dest): bool => copy($fixture['path'], $dest)
        );

        $item = $this->makeItem(['sha256' => str_repeat('0', 64)]);
        $result = $installer->install($item, $this->tempRoot . '/src/Plugins', 'plugin');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('SHA-256', $result->message);
        $this->assertDirectoryDoesNotExist($this->tempRoot . '/src/Plugins/sample_plugin');
    }

    public function testBlocksSsrfUnsafeUrlsAndMaliciousSlugsAndCoreOverwrite(): void
    {
        $installer = new RemotePackageInstaller($this->tempRoot);

        // 1. Allowlist SSRF
        $this->assertTrue($installer->isAllowedDownloadUrl('https://github.com/hadelrachid/seo/releases/latest/download/seo.zip'));
        $this->assertTrue($installer->isAllowedDownloadUrl('https://objects.githubusercontent.com/file.zip'));
        $this->assertFalse($installer->isAllowedDownloadUrl('http://github.com/insecure.zip'));
        $this->assertFalse($installer->isAllowedDownloadUrl('https://127.0.0.1/secret.zip'));
        $this->assertFalse($installer->isAllowedDownloadUrl('https://169.254.169.254/latest/meta-data/'));
        $this->assertFalse($installer->isAllowedDownloadUrl('file:///etc/passwd'));

        // 2. Slug com Path Traversal
        $badSlug = $this->makeItem(['slug' => '../evil']);
        $this->assertFalse($installer->install($badSlug, $this->tempRoot . '/src/Plugins')->success);

        // 3. Proteção Ring 0 (Core)
        mkdir($this->tempRoot . '/src/Plugins/protected_core', 0777, true);
        file_put_contents($this->tempRoot . '/src/Plugins/protected_core/plugin.json', json_encode(['slug' => 'protected_core', 'version' => '1.0.0', 'core' => true]));

        $coreItem = $this->makeItem(['slug' => 'protected_core']);
        $coreRes = $installer->install($coreItem, $this->tempRoot . '/src/Plugins');
        $this->assertFalse($coreRes->success);
        $this->assertStringContainsString('Ring 0', $coreRes->message);
    }

    public function testRejectsZipWithoutValidManifest(): void
    {
        $fixture = $this->createTestZip([
            'sample_plugin/README.md' => 'Sem plugin.json!',
        ]);

        $installer = new RemotePackageInstaller(
            $this->tempRoot,
            static fn (string $url, string $dest): bool => copy($fixture['path'], $dest)
        );

        $item = $this->makeItem(['sha256' => $fixture['sha256']]);
        $result = $installer->install($item, $this->tempRoot . '/src/Plugins', 'plugin');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('manifesto', strtolower($result->message));
    }
}
