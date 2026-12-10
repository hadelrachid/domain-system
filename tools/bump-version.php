#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * DomainSystem Core OS — Ferramenta Única de Alinhamento & Verificação de Versão (Ring 0).
 *
 * Uso:
 *   php tools/bump-version.php --check        Valida se bootstrap.php, composer.json e todos os manifestos Core batem.
 *   php tools/bump-version.php 2.9.6          Atualiza atomicamente DS_VERSION, composer.json e todos os 12+ plugin.json Core.
 */

$root = dirname(__DIR__);
$arg = $argv[1] ?? '--check';

$bootstrapPath = $root . '/bootstrap.php';
$composerPath = $root . '/composer.json';

if (!is_file($bootstrapPath) || !is_file($composerPath)) {
    fwrite(STDERR, "❌ bootstrap.php ou composer.json não encontrado em {$root}\n");
    exit(1);
}

$manifestFiles = array_merge(
    glob($root . '/src/SystemApps/*/plugin.json') ?: [],
    glob($root . '/src/Plugins/*/plugin.json') ?: [],
    glob($root . '/src/Plugins/*/*/plugin.json') ?: []
);
sort($manifestFiles);

$coreManifests = [];
foreach ($manifestFiles as $file) {
    $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data)) {
        continue;
    }
    $isCore = ($data['core'] ?? false) === true || str_contains($rel, 'SystemApps/');
    if ($isCore) {
        $coreManifests[$rel] = $file;
    }
}

if ($arg === '--check') {
    $bootstrapSrc = (string)file_get_contents($bootstrapPath);
    if (!preg_match("/define\(\s*['\"]DS_VERSION['\"]\s*,\s*['\"]([^'\"]+)['\"]\s*\)\s*;/", $bootstrapSrc, $m)) {
        fwrite(STDERR, "❌ DS_VERSION não encontrada em bootstrap.php\n");
        exit(1);
    }
    $dsVersion = $m[1];
    $composer = json_decode((string)file_get_contents($composerPath), true);
    $composerVersion = (string)($composer['version'] ?? '');

    $errors = [];
    if ($dsVersion !== $composerVersion) {
        $errors[] = "composer.json ({$composerVersion}) != bootstrap.php DS_VERSION ({$dsVersion})";
    }

    foreach ($coreManifests as $rel => $file) {
        $data = json_decode((string)file_get_contents($file), true);
        $ver = (string)($data['version'] ?? '');
        if ($ver !== $dsVersion) {
            $errors[] = "{$rel} ({$ver}) != {$dsVersion}";
        }
    }

    if ($errors !== []) {
        fwrite(STDERR, "❌ Divergência de versão detectada:\n - " . implode("\n - ", $errors) . "\n");
        exit(1);
    }

    echo "✅ Versão Core OS 100% consistente: {$dsVersion} (bootstrap.php + composer.json + " . count($coreManifests) . " manifestos Core)\n";
    exit(0);
}

$targetVersion = ltrim(trim($arg), 'vV');
if (!preg_match('/^\d+\.\d+\.\d+$/', $targetVersion)) {
    fwrite(STDERR, "❌ Versão SemVer inválida: '{$arg}'. Use o formato X.Y.Z (ex.: 2.9.6) ou --check.\n");
    exit(1);
}

$parts = explode('.', $targetVersion);
$osMinor = $parts[0] . '.' . $parts[1];

// 1. Atualiza bootstrap.php
$bootstrapSrc = (string)file_get_contents($bootstrapPath);
$updatedBootstrap = preg_replace(
    "/(define\(\s*['\"]DS_VERSION['\"]\s*,\s*['\"])([^'\"]+)(['\"]\s*\)\s*;)/",
    '${1}' . $targetVersion . '${3}',
    $bootstrapSrc,
    1,
    $countBoot
);
if ($updatedBootstrap === null || $countBoot !== 1) {
    fwrite(STDERR, "❌ Não foi possível atualizar DS_VERSION em bootstrap.php\n");
    exit(1);
}
file_put_contents($bootstrapPath, $updatedBootstrap, LOCK_EX);

// 2. Atualiza composer.json
$composerSrc = (string)file_get_contents($composerPath);
$updatedComposer = preg_replace(
    '/("version"\s*:\s*")([^"]+)(")/',
    '${1}' . $targetVersion . '${3}',
    $composerSrc,
    1,
    $countComp
);
if ($updatedComposer === null || $countComp !== 1) {
    fwrite(STDERR, "❌ Não foi possível atualizar version em composer.json\n");
    exit(1);
}
file_put_contents($composerPath, $updatedComposer, LOCK_EX);

// 3. Atualiza todos os manifestos Core
$updatedCount = 0;
foreach ($coreManifests as $rel => $file) {
    $raw = (string)file_get_contents($file);
    $newRaw = preg_replace('/("version"\s*:\s*")([^"]+)(")/', '${1}' . $targetVersion . '${3}', $raw, 1);
    if ($newRaw !== null) {
        $newRaw = preg_replace('/("os_version"\s*:\s*")([^"]+)(")/', '${1}' . $osMinor . '${3}', $newRaw, 1) ?? $newRaw;
        file_put_contents($file, $newRaw, LOCK_EX);
        $updatedCount++;
    }
}

echo "✅ Core OS atualizado atomicamente para v{$targetVersion} (os_version={$osMinor}): bootstrap.php, composer.json e {$updatedCount} manifestos Core.\n";
exit(0);
