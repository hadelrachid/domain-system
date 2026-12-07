<?php

declare(strict_types=1);

namespace DomainSystem\Core\Theme;

/**
 * Container de Fallback Temporário de Assets (CSS/JS) e Meta Tags (Core / Zero acoplamento ao plugin SEO).
 *
 * REGRA CRÍTICA DE PAGESPEED:
 * - Este container NUNCA é instanciado nem executado quando o plugin `seo` está ativo e saudável
 *   (pois o `SeoMiddleware` já envelopa o HTML com `<html>` e usa o `AssetPipeline` minificado).
 * - Ele entra em cena EXCLUSIVAMENTE quando o plugin `seo` está desabilitado ou foi desarmado pelo
 *   Circuit Breaker, garantindo que o tema continue renderizando CSS/JS em arquivos temporários
 *   (`public/assets/cache/fallback/`) sem jamais derrubar o visual do site.
 */
final class FallbackSeoAssetContainer
{
    private string $title = 'Domain System OS';
    private string $description = '';
    private string $canonical = '';
    private string $favicon = '';
    /** @var array<string, array{content: string, type: string}> */
    private array $metas = [];
    /** @var array<int, array<string, mixed>> */
    private array $jsonLd = [];
    private bool $socialCardSet = false;
    /** @var list<string> */
    private array $cssFiles = [];
    /** @var list<string> */
    private array $jsFiles = [];

    public function __construct(
        private readonly string $fallbackCacheDir,
        private readonly string $fallbackPublicUrl
    ) {
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setDescription(string $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setCanonical(string $url): self
    {
        $this->canonical = $url;
        return $this;
    }

    public function setFavicon(string $url): self
    {
        $this->favicon = $url;
        return $this;
    }

    public function addMeta(string $name, string $content, string $type = 'name'): self
    {
        $this->metas[$type . ':' . $name] = ['name' => $name, 'content' => $content, 'type' => $type];
        return $this;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function addJsonLd(array $schema): self
    {
        $this->jsonLd[] = $schema;
        return $this;
    }

    public function hasJsonLd(): bool
    {
        return $this->jsonLd !== [];
    }

    /**
     * @param array<string, mixed> $cardData
     */
    public function setSocialCard(array $cardData): self
    {
        $this->socialCardSet = $cardData !== [];
        return $this;
    }

    public function hasSocialCard(): bool
    {
        return $this->socialCardSet;
    }

    public function generateTags(): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $tags = ['<title>' . $e($this->title) . '</title>'];
        if ($this->description !== '') {
            $tags[] = '<meta name="description" content="' . $e($this->description) . '">';
        }
        if ($this->canonical !== '') {
            $tags[] = '<link rel="canonical" href="' . $e($this->canonical) . '">';
        }
        if ($this->favicon !== '') {
            $tags[] = '<link rel="icon" href="' . $e($this->favicon) . '">';
        }
        foreach ($this->metas as $meta) {
            $attr = $meta['type'] === 'property' ? 'property' : 'name';
            $tags[] = '<meta ' . $attr . '="' . $e((string)$meta['name']) . '" content="' . $e((string)$meta['content']) . '">';
        }
        $tags[] = '<!-- DomainSystem SEO Fallback Container Active -->';

        return implode("\n    ", $tags);
    }

    public function enqueueCss(string $absolutePath): self
    {
        if (is_file($absolutePath) && !in_array($absolutePath, $this->cssFiles, true)) {
            $this->cssFiles[] = $absolutePath;
        }
        return $this;
    }

    public function enqueueJs(string $absolutePath): self
    {
        if (is_file($absolutePath) && !in_array($absolutePath, $this->jsFiles, true)) {
            $this->jsFiles[] = $absolutePath;
        }
        return $this;
    }

    public function renderCssTags(): string
    {
        if ($this->cssFiles === []) {
            return '';
        }

        $bundleUrl = $this->publishTempBundle($this->cssFiles, 'css');
        if ($bundleUrl !== null) {
            return '<link rel="stylesheet" href="' . htmlspecialchars($bundleUrl, ENT_QUOTES, 'UTF-8') . '">';
        }

        // Último recurso se o diretório de cache não tiver permissão de escrita
        $inline = '';
        foreach ($this->cssFiles as $file) {
            $raw = @file_get_contents($file);
            if (is_string($raw)) {
                $inline .= "\n" . $raw;
            }
        }
        return $inline !== '' ? '<style>' . $inline . '</style>' : '';
    }

    public function renderJsTags(): string
    {
        if ($this->jsFiles === []) {
            return '';
        }

        $bundleUrl = $this->publishTempBundle($this->jsFiles, 'js');
        if ($bundleUrl !== null) {
            return '<script src="' . htmlspecialchars($bundleUrl, ENT_QUOTES, 'UTF-8') . '" defer></script>';
        }

        $inline = '';
        foreach ($this->jsFiles as $file) {
            $raw = @file_get_contents($file);
            if (is_string($raw)) {
                $inline .= "\n;" . $raw;
            }
        }
        return $inline !== '' ? '<script>' . $inline . '</script>' : '';
    }

    /**
     * Publica um bundle temporário em `public/assets/cache/fallback/` com hash determinístico.
     *
     * @param list<string> $files
     */
    private function publishTempBundle(array $files, string $ext): ?string
    {
        $sigParts = [];
        foreach ($files as $f) {
            $sigParts[] = $f . '|' . (string)@filemtime($f) . '|' . (string)@filesize($f);
        }
        $hash = substr(sha1(implode(';', $sigParts)), 0, 14);
        $fileName = 'fallback_' . $hash . '.' . $ext;
        $dir = rtrim($this->fallbackCacheDir, '/\\');

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        $target = $dir . DIRECTORY_SEPARATOR . $fileName;
        if (!is_file($target)) {
            $combined = '';
            foreach ($files as $f) {
                $raw = @file_get_contents($f);
                if (is_string($raw)) {
                    $combined .= ($ext === 'js' ? "\n;" : "\n") . $raw;
                }
            }
            if (@file_put_contents($target, $combined, LOCK_EX) === false) {
                return null;
            }
        }

        return rtrim($this->fallbackPublicUrl, '/') . '/' . $fileName;
    }
}
