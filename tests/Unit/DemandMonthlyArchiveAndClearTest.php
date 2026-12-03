<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Plugins\domain_drop\DTO\DemandEvent;
use DomainSystem\Plugins\domain_drop\Services\FileDemandLogStorage;
use PHPUnit\Framework\TestCase;

/**
 * Testes unitários de compactação mensal (.json.gz), leitura transparente e limpeza de emergência
 * do Livro de Presença de Demanda (DomainDrop v2.10.30).
 */
final class DemandMonthlyArchiveAndClearTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(FileDemandLogStorage::class) || !class_exists(DemandEvent::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente isolado.');
        }

        $this->tempDir = sys_get_temp_dir() . '/ds_demand_gz_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            $this->removeDir($this->tempDir);
        }
        parent::tearDown();
    }

    public function testArchiveAndCompressPeriodRemainsReadableAndClearPeriodDeletesFiles(): void
    {
        $storage = new FileDemandLogStorage($this->tempDir);
        $period = date('Y-m');

        $storage->appendInteraction(new DemandEvent(
            productId: '100500111',
            productTitle: 'Fone Bluetooth',
            categorySlug: 'eletronicos',
            actionType: 'click_buy',
            sessionId: 'sess_1',
            customerId: 12,
            customerName: 'Ana',
            customerEmail: 'ana@teste.com',
            userType: 'cliente_logado'
        ));

        // Compacta o mês em .json.gz + summary.json.gz
        $res = $storage->archiveAndCompressPeriod($period, ['period' => $period, 'rankings' => [['id' => '100500111']]]);
        $this->assertTrue($res['archived']);
        $this->assertFileExists($res['archive_path']);
        $this->assertFileDoesNotExist($storage->getFilePathForPeriod($period));

        // Continua 100% legível pelo combobox mesmo compactado
        $recent = $storage->getRecentInteractions($period, 10);
        $this->assertCount(1, $recent);
        $this->assertSame('Fone Bluetooth', $recent[0]['product_title']);

        $emails = $storage->getLeadEmails($period);
        $this->assertSame(['ana@teste.com'], $emails);

        $info = $storage->getPeriodStorageInfo($period);
        $this->assertTrue($info['is_compressed']);
        $this->assertGreaterThan(0, $info['size_bytes']);

        // Botão de emergência zera o mês por completo
        $this->assertTrue($storage->clearPeriod($period));
        $this->assertSame([], $storage->getRecentInteractions($period, 10));
        $this->assertFalse($storage->getPeriodStorageInfo($period)['is_compressed']);
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($p) ? $this->removeDir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
