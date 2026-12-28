<?php

declare(strict_types=1);

namespace DomainSystem\Core\Support;

/**
 * Value Object imutável para notificações operacionais estruturadas do CockPit (Ring 0).
 *
 * Separa claramente o que o operador precisa ler/decidir (`title`, `message`, `hint`, `action`)
 * dos dados técnicos opcionais (`technical`), exibidos em bloco expansível para auditoria.
 */
final class OperationalNotification
{
    public const LEVEL_SUCCESS = 'success';
    public const LEVEL_INFO = 'info';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_ERROR = 'error';

    private string $level;
    private string $title;
    private string $message;
    private string $hint;
    private string $technical;

    /** @var array{label: string, url: string}|null */
    private ?array $action;

    /**
     * @param array{label: string, url: string}|null $action
     */
    public function __construct(
        string $level,
        string $title,
        string $message,
        string $hint = '',
        string $technical = '',
        ?array $action = null
    ) {
        $cleanLevel = strtolower(trim($level));
        if (!in_array($cleanLevel, [self::LEVEL_SUCCESS, self::LEVEL_INFO, self::LEVEL_WARNING, self::LEVEL_ERROR], true)) {
            $cleanLevel = self::LEVEL_INFO;
        }
        $this->level = $cleanLevel;
        $this->title = trim($title);
        $this->message = trim($message);
        $this->hint = trim($hint);
        $this->technical = trim($technical);

        if (is_array($action) && !empty($action['label']) && !empty($action['url'])) {
            $rawUrl = trim((string)$action['url']);
            if (preg_match('#^(/|https?://)#i', $rawUrl) === 1 && !str_starts_with($rawUrl, '//')) {
                $this->action = [
                    'label' => trim((string)$action['label']),
                    'url'   => $rawUrl,
                ];
            } else {
                $this->action = null;
            }
        } else {
            $this->action = null;
        }
    }

    /**
     * @param array{label: string, url: string}|null $action
     */
    public static function success(string $title, string $message, string $hint = '', string $technical = '', ?array $action = null): self
    {
        return new self(self::LEVEL_SUCCESS, $title, $message, $hint, $technical, $action);
    }

    /**
     * @param array{label: string, url: string}|null $action
     */
    public static function info(string $title, string $message, string $hint = '', string $technical = '', ?array $action = null): self
    {
        return new self(self::LEVEL_INFO, $title, $message, $hint, $technical, $action);
    }

    /**
     * @param array{label: string, url: string}|null $action
     */
    public static function warning(string $title, string $message, string $hint = '', string $technical = '', ?array $action = null): self
    {
        return new self(self::LEVEL_WARNING, $title, $message, $hint, $technical, $action);
    }

    /**
     * @param array{label: string, url: string}|null $action
     */
    public static function error(string $title, string $message, string $hint = '', string $technical = '', ?array $action = null): self
    {
        return new self(self::LEVEL_ERROR, $title, $message, $hint, $technical, $action);
    }

    public function getLevel(): string
    {
        return $this->level;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getHint(): string
    {
        return $this->hint;
    }

    public function getTechnical(): string
    {
        return $this->technical;
    }

    /**
     * Resumo em texto único para fallbacks de flash/logs.
     */
    public function toPlainSummary(): string
    {
        if ($this->title === '') {
            return $this->message;
        }
        if ($this->message === '') {
            return $this->title;
        }
        return $this->title . ' — ' . $this->message;
    }

    /**
     * @return array{
     *   level: string,
     *   title: string,
     *   message: string,
     *   hint: string,
     *   technical: string,
     *   action: array{label: string, url: string}|null
     * }
     */
    public function toArray(): array
    {
        return [
            'level'     => $this->level,
            'title'     => $this->title,
            'message'   => $this->message,
            'hint'      => $this->hint,
            'technical' => $this->technical,
            'action'    => $this->action,
        ];
    }
}
