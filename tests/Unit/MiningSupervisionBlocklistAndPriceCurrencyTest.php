<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Services\DeletedProductBlocklist;
use PHPUnit\Framework\TestCase;

final class MiningSupervisionBlocklistAndPriceCurrencyTest extends TestCase
{
    private string $tempFile;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(DeletedProductBlocklist::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
        $this->tempFile = sys_get_temp_dir() . '/test_deleted_blocklist_' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->tempFile);
        @unlink($this->tempFile . '.lock');
        parent::tearDown();
    }

    public function testDeletedProductBlocklistBlocksManyIgnoresOwnStockAndUnblocks(): void
    {
        $bl = new DeletedProductBlocklist($this->tempFile);
        $this->assertSame(0, $bl->count());
        $this->assertFalse($bl->isBlocked('100500111222333'));

        $bl->blockMany(['100500111222333', '100500444555666', 'OWN_MEIAS_01', '']);

        $this->assertTrue($bl->isBlocked('100500111222333'));
        $this->assertTrue($bl->isBlocked('100500444555666'));
        $this->assertFalse($bl->isBlocked('OWN_MEIAS_01'));
        $this->assertSame(2, $bl->count());

        $bl->unblock('100500111222333');
        $this->assertFalse($bl->isBlocked('100500111222333'));
        $this->assertSame(1, $bl->count());
    }
}
