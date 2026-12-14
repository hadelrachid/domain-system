<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Core\Container\Container;
use DomainSystem\Core\Error\CircuitBreaker;
use DomainSystem\Core\Storage\AtomicJsonStore;
use DomainSystem\Core\Theme\ShortcodeManager;
use DomainSystem\Plugins\pages\Contracts\PageRepositoryInterface;
use DomainSystem\Plugins\pages\Controllers\PageFrontController;
use Exception;
use PDOException;
use PHPUnit\Framework\TestCase;

class CircuitBreakerInfrastructureResilienceTest extends TestCase
{
    public function testCircuitBreakerDoesNotDisarmPluginsOnHostingerMysql2002Error(): void
    {
        $tmpDir = sys_get_temp_dir() . '/ds_cb_infra_' . uniqid('', true);
        mkdir($tmpDir, 0777, true);
        $configPath = $tmpDir . '/plugins.json';
        $disarmedPath = $tmpDir . '/disarmed.json';

        file_put_contents($configPath, json_encode([
            'domain_drop' => true,
            'seo'         => true,
        ], JSON_PRETTY_PRINT));

        try {
            $cb = new CircuitBreaker($configPath, $disarmedPath, new AtomicJsonStore());

            $pdoEx = new PDOException('SQLSTATE[HY000] [2002] Operation not permitted');
            $wrapped = new Exception('Connection failed: SQLSTATE[HY000] [2002] Operation not permitted', 0, $pdoEx);

            $this->assertTrue($cb->isInfrastructureException($pdoEx));
            $this->assertTrue($cb->isInfrastructureException($wrapped));
            $this->assertNull($cb->detectCulpritPlugin($wrapped));
            $this->assertNull($cb->analyzeAndDisarm($wrapped));
            $this->assertNull($cb->recordRouteException($wrapped, 1));

            $states = json_decode((string)file_get_contents($configPath), true);
            $this->assertTrue($states['domain_drop'], 'domain_drop nunca pode ser desarmado por falha transitória do MySQL');
            $this->assertTrue($states['seo'], 'seo nunca pode ser desarmado por falha transitória do MySQL');
            $this->assertFileDoesNotExist($disarmedPath);
        } finally {
            @unlink($configPath);
            @unlink($disarmedPath);
            @rmdir($tmpDir);
        }
    }

    public function testCircuitBreakerDetectsCommonTransientDatabaseInfrastructureErrors(): void
    {
        $cb = new CircuitBreaker(
            sys_get_temp_dir() . '/nonexistent_plugins.json',
            sys_get_temp_dir() . '/nonexistent_disarmed.json',
            new AtomicJsonStore()
        );

        $cases = [
            new Exception('Connection failed: SQLSTATE[HY000] [2002] Operation not permitted'),
            new Exception('SQLSTATE[HY000] [2006] MySQL server has gone away'),
            new Exception('SQLSTATE[08004] [1040] Too many connections'),
            new Exception('SQLSTATE[HY000] [1203] User u247904688 already has more than max_user_connections active connections'),
            new Exception('Lost connection to MySQL server during query'),
            new PDOException('could not find driver'),
        ];

        foreach ($cases as $ex) {
            $this->assertTrue(
                $cb->isInfrastructureException($ex),
                'Esperava detectar falha de infraestrutura para: ' . $ex->getMessage()
            );
            $this->assertNull($cb->detectCulpritPlugin($ex));
        }

        // Erro comum de código PHP (não infraestrutura) continua sendo avaliado normalmente
        $regularBug = new \RuntimeException('Call to undefined method Foo::bar()');
        $this->assertFalse($cb->isInfrastructureException($regularBug));
    }

    public function testPageFrontControllerAutowiresCleanlyWhenSeoIsUnbound(): void
    {
        $container = new Container();

        $repo = $this->createMock(PageRepositoryInterface::class);
        $repo->method('findBySlug')->with('sobre')->willReturn([
            'id'      => 1,
            'slug'    => 'sobre',
            'title'   => 'Sobre a Loja',
            'content' => '<p>Conteúdo institucional resiliente.</p>',
        ]);

        $container->singleton(PageRepositoryInterface::class, static fn() => $repo);
        $container->singleton(ShortcodeManager::class, static fn() => new ShortcodeManager());
        // Propositalmente NÃO vinculamos SeoManagerInterface nem ThemeManagerInterface!

        $controller = $container->make(PageFrontController::class);
        $this->assertInstanceOf(PageFrontController::class, $controller);

        $response = $controller->show('sobre');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Sobre a Loja', $response->getContent());
        $this->assertStringContainsString('Conteúdo institucional resiliente.', $response->getContent());
    }
}
