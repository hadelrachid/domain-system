<?php

declare(strict_types=1);

/**
 * Script CLI / Cron de sincronização periódica da Esteira de Rastreios (DomainDrop).
 *
 * Protegido com `flock(LOCK_EX | LOCK_NB)` para nunca sobrepor execuções simultâneas.
 * Ponto de entrada único oficial para execução periódica na Hostinger (recomendado: a cada 6 horas).
 */
// Exemplo de crontab (a cada 6 horas):
//   0 */6 * * * /usr/bin/php /caminho/do/domain-system/bin/sync_tracking.php --limit=50 >> /caminho/storage/logs/tracking-sync.log 2>&1

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

$limit = 50;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(200, (int)substr($arg, 8)));
    }
}

$rootDir = dirname(__DIR__);
$lockDir = $rootDir . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}

$lockFile = $lockDir . '/domain_drop_tracking_sync.lock';
$lockHandle = @fopen($lockFile, 'c+');
if ($lockHandle === false) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [tracking-sync] Não foi possível abrir lockfile: {$lockFile}\n");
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
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [tracking-sync] Application não instanciada.\n");
        exit(1);
    }

    $app->boot();
    $container = $app->getContainer();

    if (!$container->has(\DomainSystem\Plugins\domain_drop\Contracts\TrackingContainerInterface::class)) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] [tracking-sync] Plugin domain_drop não está ativo; encerrando.\n");
        exit(0);
    }

    /** @var \DomainSystem\Plugins\domain_drop\Contracts\TrackingContainerInterface $tracking */
    $tracking = $container->make(\DomainSystem\Plugins\domain_drop\Contracts\TrackingContainerInterface::class);
    $summary = $tracking->syncPendingShipments($limit);

    $outboxSummary = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'remaining' => 0];
    if ($container->has(\DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService::class)) {
        /** @var \DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService $notifier */
        $notifier = $container->make(\DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService::class);
        $outboxSummary = $notifier->drainPendingOutbox(50);
    }

    fwrite(STDOUT, sprintf(
        "[%s] [tracking-sync] checked=%d updated=%d errors=%d outbox_sent=%d outbox_failed=%d outbox_remaining=%d\n",
        date('Y-m-d H:i:s'),
        (int)($summary['checked'] ?? 0),
        (int)($summary['updated'] ?? 0),
        (int)($summary['errors'] ?? 0),
        (int)($outboxSummary['sent'] ?? 0),
        (int)($outboxSummary['failed'] ?? 0),
        (int)($outboxSummary['remaining'] ?? 0)
    ));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [tracking-sync] ERRO: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
