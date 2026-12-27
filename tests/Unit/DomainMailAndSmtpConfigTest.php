<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_mail\Services\MailConfigStore;
use DomainSystem\Plugins\domain_mail\Services\MailLogRepository;
use DomainSystem\SystemApps\auth\Services\PhpMailSender;
use DomainSystem\SystemApps\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DomainMailAndSmtpConfigTest extends TestCase
{
    private string $tempCfg;
    private string $tempLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempCfg = sys_get_temp_dir() . '/test_domain_mail_cfg_' . bin2hex(random_bytes(4)) . '.json';
        $this->tempLog = sys_get_temp_dir() . '/test_domain_mail_log_' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->tempCfg);
        @unlink($this->tempLog);
        @unlink($this->tempLog . '.lock');
        parent::tearDown();
    }

    public function testMailConfigStoreEncryptsPasswordAndPreservesWhenBlank(): void
    {
        if (!class_exists(MailConfigStore::class)) {
            $this->markTestSkipped('Plugin domain_mail não está instalado no ambiente core-isolated.');
        }

        $store = new MailConfigStore($this->tempCfg);
        $this->assertFalse($store->isConfigured());

        $saved = $store->save([
            'enabled'           => '1',
            'provider'          => 'hostinger',
            'smtp_host'         => 'smtp.hostinger.com',
            'smtp_port'         => '465',
            'smtp_encryption'   => 'ssl',
            'smtp_user'         => 'contato@rachidd.com',
            'smtp_pass'         => 'MinhaSenhaSuperSecreta123!',
            'mail_from_name'    => 'RachidD Store',
            'mail_from_address' => 'contato@rachidd.com',
        ]);

        $this->assertTrue($store->isConfigured());
        $this->assertTrue($saved['has_password']);
        $this->assertSame('smtp.hostinger.com', $saved['smtp_host']);

        $rawFile = (string)file_get_contents($this->tempCfg);
        $this->assertStringNotContainsString('MinhaSenhaSuperSecreta123!', $rawFile);
        $this->assertStringContainsString('enc:v1:', $rawFile);

        // Re-salvar com senha em branco preserva a senha criptografada anterior
        $store->save([
            'enabled'           => '1',
            'provider'          => 'hostinger',
            'smtp_host'         => 'smtp.hostinger.com',
            'smtp_port'         => '465',
            'smtp_encryption'   => 'ssl',
            'smtp_user'         => 'contato@rachidd.com',
            'smtp_pass'         => '',
            'mail_from_name'    => 'RachidD Store Oficial',
            'mail_from_address' => 'contato@rachidd.com',
        ]);

        $rawAfter = (string)file_get_contents($this->tempCfg);
        $this->assertStringContainsString('enc:v1:', $rawAfter);
        $this->assertTrue($store->isConfigured());
    }

    public function testMailLogRepositoryReadsAndClears(): void
    {
        if (!class_exists(MailLogRepository::class)) {
            $this->markTestSkipped('Plugin domain_mail não está instalado no ambiente core-isolated.');
        }

        file_put_contents($this->tempLog, json_encode([
            ['sent_at' => '2026-12-27T20:00:00+00:00', 'to' => 'cliente@gmail.com', 'subject' => 'Teste', 'status' => 'sent', 'error' => null],
        ]));

        $repo = new MailLogRepository($this->tempLog);
        $rows = $repo->recent(10);
        $this->assertCount(1, $rows);
        $this->assertSame('sent', $rows[0]['status']);

        $repo->clear();
        $this->assertSame([], $repo->recent(10));
    }

    public function testPhpMailSenderThrowsWhenSmtpIsNotConfiguredInsteadOfFakingSuccess(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (key_name TEXT PRIMARY KEY, key_value TEXT)');

        $conn = $this->createMock(Connection::class);
        $conn->method('getPdo')->willReturn($pdo);

        $sender = new PhpMailSender($conn);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SMTP não configurado');
        $sender->send('cliente@rachidd.com', 'Assunto Teste', '<p>Corpo</p>');
    }
}
