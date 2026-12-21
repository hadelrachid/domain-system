<?php

declare(strict_types=1);

/**
 * Script CLI / Cron de despacho automático de pedidos pagos no AliExpress (DomainDrop).
 *
 * Protegido com `flock(LOCK_EX | LOCK_NB)` para nunca sobrepor execuções simultâneas.
 * Quando `dispatch_mode = automatic` em `config/plugins/domain_drop.json`, reconcilia
 * pedidos `paid` órfãos e drena a fila `SupplierDispatchQueueService` com alerta por e-mail.
 *
 * Exemplo de crontab (a cada 2 minutos):
 *   (a cada 2 min) php /caminho/do/domain-system/bin/dispatch_orders.php --limit=10 >> /caminho/storage/logs/dispatch-orders.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

$limit = 10;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(50, (int)substr($arg, 8)));
    }
}

$rootDir = dirname(__DIR__);
$lockDir = $rootDir . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}

$lockFile = $lockDir . '/domain_drop_dispatch_orders.lock';
$lockHandle = @fopen($lockFile, 'c+');
if ($lockHandle === false) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [dispatch-orders] Não foi possível abrir lockfile: {$lockFile}\n");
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
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [dispatch-orders] Application não instanciada.\n");
        exit(1);
    }

    $app->boot();
    $container = $app->getContainer();

    if (
        !$container->has(\DomainSystem\Plugins\domain_drop\Services\SupplierDispatchQueueService::class)
        || !$container->has(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderDispatchServiceInterface::class)
    ) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] [dispatch-orders] Plugin domain_drop não está ativo; encerrando.\n");
        exit(0);
    }

    $cfgFile = $rootDir . '/config/plugins/domain_drop.json';
    $cfgData = is_file($cfgFile) ? @json_decode((string)@file_get_contents($cfgFile), true) : [];
    $isAutoDispatch = is_array($cfgData) && strtolower(trim((string)($cfgData['dispatch_mode'] ?? 'manual'))) === 'automatic';
    $alertEmail = is_array($cfgData) ? trim((string)($cfgData['dispatch_alert_email'] ?? '')) : '';
    if ($alertEmail === '') {
        $alertEmail = trim((string)(getenv('ADMIN_EMAIL') ?: getenv('MAIL_FROM_ADDRESS') ?: ''));
    }

    /** @var \DomainSystem\Plugins\domain_drop\Services\SupplierDispatchQueueService $queue */
    $queue = $container->make(\DomainSystem\Plugins\domain_drop\Services\SupplierDispatchQueueService::class);
    /** @var \DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderDispatchServiceInterface $dispatcher */
    $dispatcher = $container->make(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderDispatchServiceInterface::class);

    $reconciledOrphans = 0;
    if ($isAutoDispatch && $container->has(\DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface::class)) {
        /** @var \DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface $orderRepo */
        $orderRepo = $container->make(\DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface::class);
        if (method_exists($orderRepo, 'list')) {
            foreach ($orderRepo->list(['status' => 'paid'], 25) as $po) {
                $poRef = trim((string)($po['order_ref'] ?? ''));
                $poAeOrderId = trim((string)($po['aliexpress_order_id'] ?? ''));
                $poProductAeId = trim((string)($po['aliexpress_product_id'] ?? ''));
                if ($poRef !== '' && $poAeOrderId === '' && $poProductAeId !== '' && !str_starts_with(strtoupper($poProductAeId), 'OWN_')) {
                    $queue->enqueue($poRef, true);
                    $reconciledOrphans++;
                }
            }
        }
    }

    $mailer = $container->has(\DomainSystem\Core\Mail\MailerInterface::class)
        ? $container->make(\DomainSystem\Core\Mail\MailerInterface::class)
        : null;

    $summary = $queue->processPending(
        $dispatcher,
        $limit,
        static function (string $cRef, array $res) use ($alertEmail, $mailer): void {
            $st = (string)($res['supplier_status'] ?? 'unknown');
            $msg = (string)($res['message'] ?? 'Ação manual necessária no fornecedor.');
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [dispatch-orders] ALERTA {$cRef} ({$st}): {$msg}\n");
            if ($mailer !== null && $alertEmail !== '' && filter_var($alertEmail, FILTER_VALIDATE_EMAIL) !== false) {
                try {
                    $safeRef = htmlspecialchars($cRef, ENT_QUOTES, 'UTF-8');
                    $safeSt = htmlspecialchars($st, ENT_QUOTES, 'UTF-8');
                    $safeMsg = htmlspecialchars($msg, ENT_QUOTES, 'UTF-8');
                    $mailer->send(
                        $alertEmail,
                        "[Atenção DomainDrop] Intervenção necessária no pedido {$cRef} ({$st})",
                        "<p>O despacho automático do pedido <strong>{$safeRef}</strong> exigiu atenção manual.</p>"
                        . "<p><strong>Status:</strong> {$safeSt}<br><strong>Detalhes:</strong> {$safeMsg}</p>"
                        . "<p>Acesse o painel <code>/admin/dropship/orders</code> para conferir ou finalizar.</p>"
                    );
                } catch (Throwable $mailErr) {
                    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [dispatch-orders] Falha e-mail alerta: ' . $mailErr->getMessage() . "\n");
                }
            }
        }
    );

    fwrite(STDOUT, sprintf(
        "[%s] [dispatch-orders] mode=%s orphans=%d processed=%d dispatched=%d deferred=%d failed=%d remaining=%d\n",
        date('Y-m-d H:i:s'),
        $isAutoDispatch ? 'automatic' : 'manual',
        $reconciledOrphans,
        (int)($summary['processed'] ?? 0),
        (int)($summary['dispatched'] ?? 0),
        (int)($summary['deferred'] ?? 0),
        (int)($summary['failed'] ?? 0),
        (int)($summary['remaining'] ?? 0)
    ));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [dispatch-orders] ERRO: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
