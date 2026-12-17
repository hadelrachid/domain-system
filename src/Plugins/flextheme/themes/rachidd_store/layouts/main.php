<?php

declare(strict_types=1);

if (!empty($title)) {
    $seo->setTitle($title);
} elseif ($seo->getTitle() === 'Domain System OS') {
    $seo->setTitle('RachidD.com | Curadoria Inteligente & Ofertas Selecionadas')
        ->setDescription('Descubra produtos selecionados com curadoria especializada na RachidD.com. Envio direto de centros parceiros no Brasil e no exterior, rastreamento oficial e pagamento protegido com Pix, Cartão, Mercado Pago, Stripe e PayPal.');
}

$layoutData = (isset($layoutData) && is_array($layoutData)) ? $layoutData : [];
$baseUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
$originUrl = trim((string)($layoutData['origin_url'] ?? ''));
if ($originUrl === '') {
    if (preg_match('#^https?://#i', $baseUrl)) {
        $originUrl = $baseUrl;
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        $originUrl = $host !== '' ? ($scheme . '://' . $host . $baseUrl) : $baseUrl;
    }
}

$requestPath = (string)($layoutData['request_path'] ?? (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
$currentCat = trim((string)($layoutData['current_cat'] ?? ($_GET['cat'] ?? '')));
$currentQ = trim((string)($layoutData['current_q'] ?? ($_GET['q'] ?? '')));
$currentSort = trim((string)($layoutData['current_sort'] ?? ($_GET['sort'] ?? '')));

$existingCanonical = method_exists($seo, 'getCanonical') ? trim((string)$seo->getCanonical()) : '';
$canonicalUrl = $existingCanonical;
if ($existingCanonical === '') {
    $canonicalUrl = rtrim($originUrl, '/') . ($requestPath === '/' ? '' : $requestPath);
    if ($currentCat !== '' && $requestPath === '/loja') {
        $canonicalUrl .= '?cat=' . rawurlencode($currentCat);
    }
    $seo->setCanonical($canonicalUrl);
}

$seo->setFavicon($baseUrl . '/assets/img/site-home/logo-lampada.svg')
    ->addMeta('theme-color', '#06090e');

if ($currentQ !== '' || $currentSort !== '') {
    $seo->addMeta('robots', 'noindex,follow');
}

// Fallback automático de OpenGraph / Twitter Cards para páginas que não definiram um card específico
$assetOrigin = rtrim($originUrl !== '' ? $originUrl : $baseUrl, '/');
$defaultLogoAbs = $assetOrigin . '/assets/img/site-home/logo-lampada.svg';
$defaultOgImageAbs = $assetOrigin . '/assets/img/og-default.jpg';
$hasSocialCard = method_exists($seo, 'hasSocialCard') ? (bool)$seo->hasSocialCard() : false;
if (!$hasSocialCard) {
    $currentDesc = method_exists($seo, 'getDescription') ? (string)$seo->getDescription() : '';
    $ogLocale = str_replace('-', '_', (string)(($layoutData['i18n']['locale'] ?? '') ?: 'pt-BR'));
    $seo->setSocialCard([
        'type'         => 'website',
        'locale'       => $ogLocale,
        'site_name'    => 'RachidD.com',
        'title'        => $seo->getTitle(),
        'description'  => $currentDesc !== '' ? $currentDesc : 'Produtos selecionados com curadoria especializada na RachidD.com. Envio rastreado Brasil e Global e pagamento protegido.',
        'url'          => $canonicalUrl,
        'image'        => $defaultOgImageAbs,
        'image_type'   => 'image/jpeg',
        'image_width'  => 1200,
        'image_height' => 630,
        'image_alt'    => 'RachidD.com — Curadoria Especializada & Ofertas Selecionadas',
    ]);
}

// Schema.org Organization + OnlineStore + WebSite (SearchAction) na Home e como fallback institucional
$hasJsonLd = method_exists($seo, 'hasJsonLd') ? (bool)$seo->hasJsonLd() : false;
if (($requestPath === '/' || !$hasJsonLd) && $originUrl !== '') {
    $cleanOrigin = rtrim($originUrl, '/');
    $postalAddress = [
        '@type'           => 'PostalAddress',
        'streetAddress'   => 'Rua Antonio Vaz Santoro, 84, Casa, Residencial Altos do Bosque',
        'addressLocality' => 'São José dos Campos',
        'addressRegion'   => 'SP',
        'postalCode'      => '12239-853',
        'addressCountry'  => 'BR',
    ];
    $sameAsProfiles = [
        'https://github.com/hadelrachid/domain-system',
    ];
    $seo->addJsonLd([
        '@context'     => 'https://schema.org',
        '@type'        => 'Organization',
        'name'         => 'RachidD.com',
        'legalName'    => '67.761.709 MAURA PEREIRA DE AZEVEDO',
        'url'          => $cleanOrigin,
        'logo'         => $defaultLogoAbs,
        'description'  => 'Loja online com curadoria especializada, envio rastreado Brasil e Global e pagamento protegido.',
        'email'        => 'contato@rachidd.com',
        'taxID'        => '67.761.709/0001-80',
        'address'      => $postalAddress,
        'contactPoint' => [
            '@type'             => 'ContactPoint',
            'contactType'       => 'customer service',
            'email'             => 'contato@rachidd.com',
            'url'               => $cleanOrigin . '/sobre#contato',
            'availableLanguage' => ['Portuguese', 'English', 'Spanish'],
        ],
        'sameAs'       => $sameAsProfiles,
    ]);
    if ($requestPath === '/') {
        $seo->addJsonLd([
            '@context'           => 'https://schema.org',
            '@type'              => 'OnlineStore',
            'name'               => 'RachidD.com',
            'url'                => $cleanOrigin,
            'logo'               => $defaultLogoAbs,
            'image'              => $defaultOgImageAbs,
            'email'              => 'contato@rachidd.com',
            'priceRange'         => '$$',
            'currenciesAccepted' => 'BRL, USD, EUR',
            'paymentAccepted'    => 'Pix, Credit Card, Mercado Pago, Stripe, PayPal',
            'address'            => $postalAddress,
            'sameAs'             => $sameAsProfiles,
        ]);
        $seo->addJsonLd([
            '@context'        => 'https://schema.org',
            '@type'           => 'WebSite',
            'name'            => 'RachidD.com',
            'url'             => $cleanOrigin,
            'potentialAction' => [
                '@type'       => 'SearchAction',
                'target'      => [
                    '@type'       => 'EntryPoint',
                    'urlTemplate' => $cleanOrigin . '/loja?q={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ]);
    }
}

// Registra os arquivos CSS e JS do tema no AssetPipeline do DomainSEO
$themeDir = dirname(__DIR__);
$seo->enqueueCss($themeDir . '/assets/css/hero-stars.css')
    ->enqueueCss($themeDir . '/assets/css/theme-rachidd.css')
    ->enqueueJs($themeDir . '/assets/js/theme-rachidd.js');

$googleFontsHref = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Fira+Code:wght@600;700&display=optional';
$i18nCtx = (isset($layoutData['i18n']) && is_array($layoutData['i18n'])) ? $layoutData['i18n'] : [];
$htmlLang = is_string($i18nCtx['locale'] ?? null) && trim($i18nCtx['locale']) !== '' ? trim($i18nCtx['locale']) : 'pt-BR';
$dsI18nJs = [
    'locale'       => $htmlLang,
    'currency'     => strtoupper((string)($i18nCtx['currency'] ?? 'BRL')),
    'symbol'       => (string)($i18nCtx['currency_symbol'] ?? 'R$'),
    'rateFromBrl'  => (float)($i18nCtx['rate_from_brl'] ?? 1.0),
    'ratesFromBrl' => is_array($i18nCtx['rates_from_brl'] ?? null)
        ? $i18nCtx['rates_from_brl']
        : ['BRL' => 1.0, 'EUR' => 0.16, 'USD' => 0.17, 'GBP' => 0.14],
    'switchUrl'    => $baseUrl . (string)($i18nCtx['switch_url'] ?? '/i18n/switch'),
];
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($htmlLang, ENT_QUOTES, 'UTF-8') ?>">
<head>
    <script>
        window.DS_I18N = <?= json_encode($dsI18nJs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        window.DS_FORMAT_BRL = function(brlVal, overrideCur) {
            var cfg = window.DS_I18N || { currency: 'BRL', symbol: 'R$', locale: 'pt-BR', rateFromBrl: 1, ratesFromBrl: { BRL: 1 } };
            var cur = String(overrideCur || cfg.currency || 'BRL').toUpperCase();
            var rates = cfg.ratesFromBrl || {};
            var rate = parseFloat(rates[cur]) || (cur === String(cfg.currency || 'BRL').toUpperCase() ? (parseFloat(cfg.rateFromBrl) || 1) : 1);
            var amount = (parseFloat(brlVal) || 0) * rate;
            if (cur === 'EUR') {
                return amount.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
            }
            if (cur === 'USD') {
                return '$' + amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }
            if (cur === 'GBP') {
                return '£' + amount.toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }
            return 'R$ ' + amount.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        };
        window.DS_SET_CURRENCY = function(curCode, skipFetch) {
            var cur = String(curCode || 'BRL').toUpperCase();
            var cfg = window.DS_I18N || {};
            var rates = cfg.ratesFromBrl || { BRL: 1 };
            var symMap = { BRL: 'R$', EUR: '€', USD: '$', GBP: '£' };
            cfg.currency = cur;
            cfg.symbol = symMap[cur] || cur;
            cfg.rateFromBrl = parseFloat(rates[cur]) || 1;
            window.DS_I18N = cfg;

            document.querySelectorAll('[data-price-brl]').forEach(function(el) {
                var brl = parseFloat(el.getAttribute('data-price-brl') || '0');
                var prefix = el.getAttribute('data-price-prefix') || '';
                el.textContent = prefix + window.DS_FORMAT_BRL(brl, cur);
            });
            document.querySelectorAll('.ds-card-cur-select').forEach(function(sel) {
                if (sel.value !== cur) sel.value = cur;
            });
            var hdr = document.getElementById('dsHeaderCurLabel');
            if (hdr) hdr.textContent = cur + ' (' + cfg.symbol + ')';

            if (!skipFetch && cfg.switchUrl && typeof fetch === 'function') {
                fetch(cfg.switchUrl + '?currency=' + encodeURIComponent(cur), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                }).catch(function() {});
            }
        };
    </script>
    <!-- Google Tag (GTM-M7G6LHQM) -->
    <script async src="https://www.googletagmanager.com/gtm.js?id=GTM-M7G6LHQM"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
    </script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= $seo->generateTags() ?>
    
    <!-- Preload da imagem LCP (Lâmpada Hero) para eliminação de atraso mobile -->
    <link rel="preload" as="image" href="<?= $baseUrl ?>/assets/img/site-home/logo-lampada.svg" fetchpriority="high">

    <!-- Modern Fonts com Preconnect + Carregamento Não-Bloqueante (PageSpeed FCP/LCP) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preload" as="style" href="<?= $googleFontsHref ?>">
    <link href="<?= $googleFontsHref ?>" rel="stylesheet" media="print" onload="this.media='all'">
    <noscript><link href="<?= $googleFontsHref ?>" rel="stylesheet"></noscript>
    
    <!-- CSS Otimizado e Minificado pelo DomainSEO AssetPipeline -->
    <?= $seo->renderCssTags() ?>
</head>
<body data-base-url="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>">

    <?php require __DIR__ . '/../partials/header.php'; ?>

    <main>
        <?= $content ?>
    </main>

    <?php require __DIR__ . '/../partials/footer.php'; ?>

    <!-- JavaScript Otimizado com carregamento não-bloqueante (defer) -->
    <?= $seo->renderJsTags() ?>

</body>
</html>
