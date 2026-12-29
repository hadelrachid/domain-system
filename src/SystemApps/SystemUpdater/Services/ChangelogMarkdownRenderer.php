<?php

declare(strict_types=1);

namespace DomainSystem\SystemApps\SystemUpdater\Services;

/**
 * Renderizador leve e seguro (anti-XSS) de Markdown para HTML das Notas de Lançamento (Changelog).
 */
final class ChangelogMarkdownRenderer
{
    public static function render(string $markdown): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $markdown));
        if ($text === '') {
            return '<p class="ds-cl-empty">Sem notas de lançamento informadas.</p>';
        }

        $lines = explode("\n", $text);
        $out = [];
        $inUl = false;
        $inOl = false;

        $closeLists = static function () use (&$inUl, &$inOl, &$out): void {
            if ($inUl) {
                $out[] = '</ul>';
                $inUl = false;
            }
            if ($inOl) {
                $out[] = '</ol>';
                $inOl = false;
            }
        };

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);

            if ($line === '') {
                $closeLists();
                continue;
            }

            if (preg_match('/^[-*_]{3,}$/', $line) === 1) {
                $closeLists();
                $out[] = '<hr class="ds-cl-hr">';
                continue;
            }

            if (preg_match('/^(#{1,4})\s+(.+)$/', $line, $m) === 1) {
                $closeLists();
                $level = min(4, strlen($m[1]) + 1);
                $out[] = "<h{$level} class=\"ds-cl-h{$level}\">" . self::renderInline($m[2]) . "</h{$level}>";
                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/', $line, $m) === 1) {
                if ($inOl) {
                    $out[] = '</ol>';
                    $inOl = false;
                }
                if (!$inUl) {
                    $out[] = '<ul class="ds-cl-ul">';
                    $inUl = true;
                }
                $out[] = '<li>' . self::renderInline($m[1]) . '</li>';
                continue;
            }

            if (preg_match('/^\d+\.\s+(.+)$/', $line, $m) === 1) {
                if ($inUl) {
                    $out[] = '</ul>';
                    $inUl = false;
                }
                if (!$inOl) {
                    $out[] = '<ol class="ds-cl-ol">';
                    $inOl = true;
                }
                $out[] = '<li>' . self::renderInline($m[1]) . '</li>';
                continue;
            }

            $closeLists();
            $out[] = '<p class="ds-cl-p">' . self::renderInline($line) . '</p>';
        }

        $closeLists();
        return implode("\n", $out);
    }

    private static function renderInline(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $escaped = preg_replace('/`([^`]+)`/', '<code class="ds-cl-code">$1</code>', $escaped) ?? $escaped;
        $escaped = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/\*([^*]+)\*/', '<em>$1</em>', $escaped) ?? $escaped;
        $escaped = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/',
            static fn (array $m): string => '<a href="' . $m[2] . '" target="_blank" rel="noopener noreferrer" class="ds-cl-link">' . $m[1] . '</a>',
            $escaped
        ) ?? $escaped;

        return $escaped;
    }
}
