<?php

declare(strict_types=1);

/**
 * Script CLI / Cron da Sentinela de Saúde de Fornecedor (DomainDrop — ciclo 12h).
 *
 * Protegido com `flock(LOCK_EX | LOCK_NB)` para nunca sobrepor execuções simultâneas.
 * Verifica produtos publicados na API oficial do AliExpress, pausando automaticamente
 * apenas itens com confirmação factual de offline/removido ou estoque zerado.
 *
 * Exemplo de crontab (a cada 12 horas):
 *   0 0,12 * * * php /caminho/do/domain-system/bin/check_supplier_health.php --limit=30 >> /caminho/storage/logs/supplier-health.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

$limit = 30;
$staleSeconds = 43200;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(100, (int)substr($arg, 8)));
    } elseif ($arg === '--force') {
        $staleSeconds = 0;
    }
}

$rootDir = dirname(__DIR__);
$lockDir = $rootDir . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}

$lockFile = $lockDir . '/domain_drop_supplier_health.lock';
$lockHandle = @fopen($lockFile, 'c+');
if ($lockHandle === false) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [supplier-health] Não foi possível abrir lockfile: {$lockFile}\n");
    exit(1);
}

if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fclose($lockHandle);
    exit(0);
}

try {
    require_once $rootDir . '/bootstrap.php';

    $app = \DomainSystem\Core\Application::getInstance();
    if (!$app) {
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [supplier-health] Application não instanciada.\n");
        exit(1);
    }

    $app->boot();
    $container = $app->getContainer();

    if (!$container->has(\DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService::class)) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] [supplier-health] Plugin domain_drop não está ativo; encerrando.\n");
        exit(0);
    }

    /** @var \DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService $sentinel */
    $sentinel = $container->make(\DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService::class);
    $summary = $sentinel->sweepPublishedBatch($limit, $staleSeconds);

    fwrite(STDOUT, sprintf(
        "[%s] [supplier-health] checked=%d ok=%d offline=%d out_of_stock=%d transient_errors=%d skipped=%d\n",
        date('Y-m-d H:i:s'),
        (int)($summary['checked'] ?? 0),
        (int)($summary['ok'] ?? 0),
        (int)($summary['offline'] ?? 0),
        (int)($summary['out_of_stock'] ?? 0),
        (int)($summary['transient_errors'] ?? 0),
        (int)($summary['skipped'] ?? 0)
    ));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [supplier-health] ERRO: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
