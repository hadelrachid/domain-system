<?php

declare(strict_types=1);

/**
 * Script CLI / Cron de reconciliação de fulfillment do Commerce (N3).
 *
 * Protegido com `flock(LOCK_EX | LOCK_NB)` para nunca sobrepor execuções simultâneas.
 *
 * Exemplo de crontab (a cada 1 minuto):
 *   * * * * * php /caminho/do/domain-system/bin/reconcile_fulfillment.php --limit=20 >> /caminho/storage/logs/commerce-reconcile.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

$limit = 20;
$maxAttempts = 10;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(200, (int)substr($arg, 8)));
    } elseif (str_starts_with($arg, '--max-attempts=')) {
        $maxAttempts = max(1, min(50, (int)substr($arg, 15)));
    }
}

$rootDir = dirname(__DIR__);
$lockDir = $rootDir . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}

$lockFile = $lockDir . '/commerce_reconcile.lock';
$lockHandle = @fopen($lockFile, 'c+');
if ($lockHandle === false) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [commerce-reconcile] Não foi possível abrir arquivo de lock: {$lockFile}\n");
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
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [commerce-reconcile] Application não instanciada.\n");
        exit(1);
    }

    $app->boot();
    $container = $app->getContainer();

    if (!$container->has(\DomainSystem\Plugins\commerce\Services\FulfillmentReconciler::class)) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] [commerce-reconcile] Plugin commerce não está ativo; encerrando.\n");
        exit(0);
    }

    /** @var \DomainSystem\Plugins\commerce\Services\FulfillmentReconciler $reconciler */
    $reconciler = $container->make(\DomainSystem\Plugins\commerce\Services\FulfillmentReconciler::class);
    $summary = $reconciler->run($limit, $maxAttempts, 120, true);

    fwrite(STDOUT, sprintf(
        "[%s] [commerce-reconcile] processed=%d fixed=%d failed=%d\n",
        date('Y-m-d H:i:s'),
        $summary['processed'],
        $summary['fixed'],
        $summary['failed']
    ));
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [commerce-reconcile] Erro: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
