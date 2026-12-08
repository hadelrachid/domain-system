<?php

declare(strict_types=1);

/**
 * Script CLI / Cron de Sincronização Diária (24h) de Preços e Estoque via API OFICIAL do AliExpress.
 * ZERO scraping — consulta exclusivamente `AliExpressApiClientInterface::getProductDetails()` (`aliexpress.ds.product.get`).
 *
 * Protegido com `flock(LOCK_EX | LOCK_NB)` para nunca sobrepor execuções simultâneas.
 * Atualiza preços conforme o markup configurado em `config/plugins/domain_drop.json` e pausa (`draft`)
 * automaticamente produtos removidos ou sem estoque no fornecedor.
 *
 * Exemplo de crontab na Hostinger (todo dia às 03:00):
 *   0 3 * * * php /home/u247904688/domains/rachidd.com/public_html/bin/sync_prices.php --limit=100 >> /home/u247904688/domains/rachidd.com/public_html/storage/logs/price-sync.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

$limit = 100;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(500, (int)substr($arg, 8)));
    }
}

$rootDir = dirname(__DIR__);
$lockDir = $rootDir . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}

$lockFile = $lockDir . '/domain_drop_price_sync.lock';
$lockHandle = @fopen($lockFile, 'c+');
if ($lockHandle === false) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [price-sync] Não foi possível abrir lockfile: {$lockFile}\n");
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
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [price-sync] Application não instanciada.\n");
        exit(1);
    }

    $app->boot();
    $container = $app->getContainer();

    $catalogIface = \DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class;
    $apiIface = \DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class;
    $currencyIface = \DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class;

    if (!$container->has($catalogIface) || !$container->has($apiIface)) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] [price-sync] Plugin domain_drop não está ativo; encerrando.\n");
        exit(0);
    }

    /** @var \DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface $catalogRepo */
    $catalogRepo = $container->make($catalogIface);
    /** @var \DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface $apiClient */
    $apiClient = $container->make($apiIface);
    /** @var \DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface|null $currency */
    $currency = $container->has($currencyIface) ? $container->make($currencyIface) : null;

    // Carrega regra oficial de markup configurada no painel do DomainDrop
    $configFile = $rootDir . '/config/plugins/domain_drop.json';
    $cfg = is_file($configFile) ? (json_decode((string)@file_get_contents($configFile), true) ?: []) : [];
    $rawMarkup = (float)($cfg['markup_percent'] ?? $cfg['markup'] ?? 100.0);
    if ($rawMarkup > 0.0 && $rawMarkup < 10.0) {
        $markupMultiplier = $rawMarkup;
    } elseif ($rawMarkup >= 10.0) {
        $markupMultiplier = 1.0 + ($rawMarkup / 100.0);
    } else {
        $markupMultiplier = 2.0;
    }

    $usdToBrl = ($currency !== null) ? (float)$currency->getExchangeRate('USD', 'BRL') : 0.0;
    if ($usdToBrl <= 0.0) {
        $usdToBrl = 5.80;
    }

    $products = $catalogRepo->list(['status' => 'published', 'sort' => 'updated_desc'], $limit, 0);
    $checked = 0;
    $updated = 0;
    $paused = 0;
    $errors = 0;

    foreach ($products as $prod) {
        $rawAeId = trim((string)$prod->aliexpressId);
        if ($rawAeId === '' || str_starts_with(strtoupper($rawAeId), 'SANDBOX_')) {
            continue;
        }
        $aeId = preg_replace('/\D/', '', $rawAeId) ?: '';
        if ($aeId === '') {
            continue;
        }

        $checked++;
        try {
            // Consulta exclusivamente a API oficial do AliExpress (ZERO scraping)
            $resp = $apiClient->getProductDetails($aeId, 'pt', 'BRL');
            $result = $resp['aliexpress_ds_product_get_response']['result'] ?? ($resp['result'] ?? $resp);
            if (!is_array($result) || empty($result)) {
                $errors++;
                continue;
            }

            $baseInfo = is_array($result['ae_item_base_info_dto'] ?? null) ? $result['ae_item_base_info_dto'] : [];
            $statusType = strtolower(trim((string)($baseInfo['product_status_type'] ?? ($result['product_status_type'] ?? 'onSelling'))));
            $isActiveOnSupplier = ($statusType === '' || $statusType === 'onselling' || $statusType === 'active');

            // Extrai preço vigente e estoque total dos SKUs oficiais
            $skuList = $result['ae_item_sku_info_dtos']['ae_item_sku_info_d_t_o']
                ?? $result['ae_item_sku_info_dtos']
                ?? [];
            if (!is_array($skuList)) {
                $skuList = [];
            }

            $minPriceBrl = null;
            $totalStock = 0;
            foreach ($skuList as $sku) {
                if (!is_array($sku)) {
                    continue;
                }
                $stock = (int)($sku['sku_available_stock'] ?? ($sku['ipm_sku_stock'] ?? 0));
                if ($stock > 0) {
                    $totalStock += $stock;
                }
                $offerPrice = (float)($sku['offer_sale_price'] ?? ($sku['sku_price'] ?? 0.0));
                if ($offerPrice > 0.0 && ($minPriceBrl === null || $offerPrice < $minPriceBrl)) {
                    $minPriceBrl = $offerPrice;
                }
            }

            // Se anúncio foi desativado ou zerou estoque no fornecedor -> pausa produto (draft) automaticamente
            if (!$isActiveOnSupplier || ($skuList !== [] && $totalStock <= 0)) {
                $attrs = $prod->attributes;
                $attrs['auto_paused_at'] = date('Y-m-d H:i:s');
                $attrs['auto_paused_reason'] = !$isActiveOnSupplier ? "supplier_status:{$statusType}" : 'out_of_stock';
                $pausedDto = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
                    aliexpressId: $prod->aliexpressId,
                    title: $prod->title,
                    slug: $prod->slug,
                    costPriceUsd: $prod->costPriceUsd,
                    salePriceBrl: $prod->salePriceBrl,
                    mainImageUrl: $prod->mainImageUrl,
                    images: $prod->images,
                    category: $prod->category,
                    description: $prod->description,
                    rating: $prod->rating,
                    ordersCount: $prod->ordersCount,
                    attributes: $attrs,
                    status: 'draft',
                    id: $prod->id
                );
                $catalogRepo->save($pausedDto);
                $paused++;
                continue;
            }

            if ($minPriceBrl === null || $minPriceBrl <= 0.0) {
                continue;
            }

            $newCostBrl = round($minPriceBrl, 2);
            $newCostUsd = round($newCostBrl / $usdToBrl, 2);
            $newSaleBrl = round($newCostBrl * $markupMultiplier, 2);

            // Só grava se houve alteração real de preço (> R$ 0,05) ou estoque
            if (abs($newSaleBrl - $prod->salePriceBrl) >= 0.05 || abs($newCostUsd - $prod->costPriceUsd) >= 0.02) {
                $attrs = $prod->attributes;
                $attrs['cost_price_brl'] = $newCostBrl;
                $attrs['price_synced_at'] = date('Y-m-d H:i:s');
                $attrs['stock_quantity'] = $totalStock > 0 ? $totalStock : ($attrs['stock_quantity'] ?? 0);

                $updatedDto = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
                    aliexpressId: $prod->aliexpressId,
                    title: $prod->title,
                    slug: $prod->slug,
                    costPriceUsd: $newCostUsd,
                    salePriceBrl: $newSaleBrl,
                    mainImageUrl: $prod->mainImageUrl,
                    images: $prod->images,
                    category: $prod->category,
                    description: $prod->description,
                    rating: $prod->rating,
                    ordersCount: $prod->ordersCount,
                    attributes: $attrs,
                    status: $prod->status,
                    id: $prod->id
                );
                $catalogRepo->save($updatedDto);
                $updated++;
            }
        } catch (Throwable $e) {
            $errors++;
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] [price-sync] product_id={$prod->id} ae_id={$aeId} erro: " . $e->getMessage() . "\n");
        }

        // Pausa gentil entre chamadas à API oficial (250 ms)
        usleep(250000);
    }

    fwrite(STDOUT, sprintf(
        "[%s] [price-sync] checked=%d updated=%d paused=%d errors=%d markup=%.2fx\n",
        date('Y-m-d H:i:s'),
        $checked,
        $updated,
        $paused,
        $errors,
        $markupMultiplier
    ));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [price-sync] ERRO FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
