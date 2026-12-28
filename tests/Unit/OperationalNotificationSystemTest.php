<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Support\OperationalNotification;
use DomainSystem\Plugins\domain_drop\Services\OperationalMessageTranslator;
use PHPUnit\Framework\TestCase;

final class OperationalNotificationSystemTest extends TestCase
{
    public function testOperationalNotificationValueObjectNormalizesLevelAndFormatsSummary(): void
    {
        $n = new OperationalNotification(
            level: 'INVALID_LEVEL',
            title: 'Encomenda em trânsito',
            message: 'O pacote NN502357195BR segue a caminho.',
            hint: 'Monitoramento automático ativo.',
            technical: 'code=IN_TRANSIT',
            action: ['label' => 'Abrir DomainMail', 'url' => '/admin/mail']
        );

        $arr = $n->toArray();
        $this->assertSame('info', $arr['level']);
        $this->assertSame('Encomenda em trânsito', $arr['title']);
        $this->assertSame('Encomenda em trânsito — O pacote NN502357195BR segue a caminho.', $n->toPlainSummary());
        $this->assertSame(['label' => 'Abrir DomainMail', 'url' => '/admin/mail'], $arr['action']);
        $this->assertSame('code=IN_TRANSIT', $arr['technical']);

        // Guarda anti-XSS: URLs javascript: ou protocol-relative (//) devem ser descartadas
        $unsafe = OperationalNotification::error('Erro', 'Falha', '', '', ['label' => 'XSS', 'url' => 'javascript:alert(1)']);
        $this->assertNull($unsafe->toArray()['action']);
        $protoRel = OperationalNotification::error('Erro', 'Falha', '', '', ['label' => 'OpenRedirect', 'url' => '//evil.example/phish']);
        $this->assertNull($protoRel->toArray()['action']);
    }

    public function testDomainDropTranslatorHidesRawTechnicalJargonFromMainOperatorText(): void
    {
        if (!class_exists(OperationalMessageTranslator::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }

        $inTransit = OperationalMessageTranslator::trackingInTransit(
            'ORD_20261222160717_2a0027',
            'NN502357195BR',
            'IN_TRANSIT',
            'IN_TRANSIT'
        );

        $this->assertSame('info', $inTransit->getLevel());
        $this->assertStringNotContainsString('SDK', $inTransit->getTitle());
        $this->assertStringNotContainsString('SDK', $inTransit->getMessage());
        $this->assertStringNotContainsString('IN_TRANSIT', $inTransit->getMessage());
        $this->assertStringContainsString('NN502357195BR', $inTransit->getMessage());
        $this->assertStringContainsString('status_code=IN_TRANSIT', $inTransit->getTechnical());

        $awaiting = OperationalMessageTranslator::trackingAwaitingCode('ORD_123', '8216808987679708', 'awaiting_code');
        $this->assertStringNotContainsString('awaiting_code', $awaiting->getTitle());
        $this->assertStringNotContainsString('awaiting_code', $awaiting->getMessage());
        $this->assertStringContainsString('status=awaiting_code', $awaiting->getTechnical());

        $emailFail = OperationalMessageTranslator::emailFailed('shipped', 'Erro SMTP (AUTH): 535 Authentication failed', '/admin/mail');
        $this->assertSame('error', $emailFail->getLevel());
        $this->assertSame('/admin/mail', $emailFail->toArray()['action']['url']);
        $this->assertStringContainsString('535 Authentication failed', $emailFail->getTechnical());
    }
}
