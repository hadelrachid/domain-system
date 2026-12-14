<?php

declare(strict_types=1);

namespace DomainSystem\Core\Error;

use DomainSystem\Core\Contracts\JsonStoreInterface;
use DomainSystem\Core\Contracts\NotificationManagerInterface;
use DomainSystem\Core\Storage\AtomicJsonStore;
use Throwable;

class CircuitBreaker
{
    private const PROTECTED_PLUGINS = ['SystemMonitor', 'SystemAdmin'];

    private string $configPath;
    private string $disarmedPath;
    private JsonStoreInterface $jsonStore;
    private ?NotificationManagerInterface $notifications;

    /** @var array<string, int> */
    private array $routeFailureCounts = [];

    public function __construct(
        string $configPath,
        string $disarmedPath,
        JsonStoreInterface $jsonStore = new AtomicJsonStore(),
        ?NotificationManagerInterface $notifications = null
    ) {
        $this->configPath = $configPath;
        $this->disarmedPath = $disarmedPath;
        $this->jsonStore = $jsonStore;
        $this->notifications = $notifications;
    }

    public function isInfrastructureException(Throwable $e): bool
    {
        return self::isTransientInfrastructureError($e);
    }

    public static function isTransientInfrastructureError(Throwable $e): bool
    {
        $current = $e;
        $depth = 0;

        while ($current !== null && $depth < 6) {
            if ($current instanceof \PDOException) {
                return true;
            }

            $file = $current->getFile();
            if (preg_match('/src[\/\\\\]SystemApps[\/\\\\]Database[\/\\\\]Connection\.php$/i', $file)) {
                return true;
            }

            $msg = strtolower($current->getMessage());
            $transientSignatures = [
                'connection failed:',
                'sqlstate[hy000] [2002]',
                'sqlstate[hy000] [2006]',
                'sqlstate[hy000] [1040]',
                'sqlstate[hy000] [1203]',
                'sqlstate[hy000] [2013]',
                'sqlstate[08004]',
                'sqlstate[08s01]',
                'mysql server has gone away',
                'lost connection to mysql server',
                'too many connections',
                'max_user_connections',
            ];

            foreach ($transientSignatures as $signature) {
                if (str_contains($msg, $signature)) {
                    return true;
                }
            }

            $current = $current->getPrevious();
            $depth++;
        }

        return false;
    }

    public function detectCulpritPlugin(Throwable $e): ?string
    {
        if ($this->isInfrastructureException($e)) {
            return null;
        }

        $file = $e->getFile();
        $trace = $e->getTraceAsString();

        // Inspeciona exclusivamente arquivo e stack frames (nunca $e->getMessage(), prevenindo desarme remoto via input)
        if (preg_match("/src[\/\\\\]Plugins[\/\\\\]([a-zA-Z0-9_-]+)/i", $file, $matches)) {
            return $matches[1];
        }
        if (preg_match("/src[\/\\\\]Plugins[\/\\\\]([a-zA-Z0-9_-]+)/i", $trace, $matches)) {
            return $matches[1];
        }

        return null;
    }

    public function analyzeAndDisarm(Throwable $e): ?string
    {
        $pluginName = $this->detectCulpritPlugin($e);
        if ($pluginName === null || in_array($pluginName, self::PROTECTED_PLUGINS, true)) {
            return null;
        }

        return $this->disarmPlugin($pluginName);
    }

    /**
     * Registra uma falha durante o despacho de uma rota HTTP de plugin (Pilar 2 v2.4).
     * Persiste a janela de 60s em disco para funcionar entre requisições PHP distintas.
     * Só desarma o plugin quando o número de falhas na janela atinge o threshold configurado.
     */
    public function recordRouteException(Throwable $e, int $threshold = 3, int $windowSeconds = 60): ?string
    {
        $pluginName = $this->detectCulpritPlugin($e);
        if ($pluginName === null || in_array($pluginName, self::PROTECTED_PLUGINS, true)) {
            return null;
        }

        $threshold = max(1, $threshold);
        $windowSeconds = max(10, $windowSeconds);
        $now = time();

        $count = ($this->routeFailureCounts[$pluginName] ?? 0) + 1;
        $counterFile = dirname($this->disarmedPath) . '/cb_route_counts.json';
        if (is_dir(dirname($counterFile))) {
            $persistedCount = $count;
            $this->jsonStore->update($counterFile, static function (array $data) use ($pluginName, $now, $windowSeconds, &$persistedCount): array {
                $entry = $data[$pluginName] ?? null;
                $windowStart = is_array($entry) && isset($entry['window_start']) ? (int)$entry['window_start'] : $now;
                $prevCount = is_array($entry) && isset($entry['count']) ? (int)$entry['count'] : 0;

                if (($now - $windowStart) >= $windowSeconds) {
                    $windowStart = $now;
                    $prevCount = 0;
                }

                $persistedCount = $prevCount + 1;
                $data[$pluginName] = [
                    'window_start' => $windowStart,
                    'count'        => $persistedCount,
                ];
                return $data;
            });
            $count = $persistedCount;
        }

        $this->routeFailureCounts[$pluginName] = $count;

        if ($count >= $threshold) {
            if (is_dir(dirname($counterFile))) {
                $this->jsonStore->update($counterFile, static function (array $data) use ($pluginName): array {
                    unset($data[$pluginName]);
                    return $data;
                });
            }
            return $this->disarmPlugin($pluginName);
        }

        return null;
    }

    public function getRouteFailureCount(string $pluginName): int
    {
        return $this->routeFailureCounts[$pluginName] ?? 0;
    }

    private function disarmPlugin(string $pluginName): ?string
    {
        if (file_exists($this->configPath)) {
            $this->jsonStore->update($this->configPath, static function (array $states) use ($pluginName): array {
                $states[$pluginName] = false;
                foreach ($states as $key => $val) {
                    if (strcasecmp((string)$key, $pluginName) === 0) {
                        $states[$key] = false;
                    }
                }
                return $states;
            });
        }

        $this->jsonStore->update($this->disarmedPath, static function (array $disarmed) use ($pluginName): array {
            $disarmed[$pluginName] = date('Y-m-d H:i:s');
            return $disarmed;
        });

        $altDisarmedPath = dirname($this->disarmedPath, 2) . '/temp/disarmed.json';
        if ($altDisarmedPath !== $this->disarmedPath && is_dir(dirname($altDisarmedPath))) {
            $this->jsonStore->update($altDisarmedPath, static function (array $altData) use ($pluginName): array {
                $altData[$pluginName] = date('Y-m-d H:i:s');
                return $altData;
            });
        }

        if ($this->notifications !== null) {
            try {
                $isSeo = strcasecmp($pluginName, 'seo') === 0;
                $msg = $isSeo
                    ? '⚡ DISJUNTOR: O plugin SEO foi desarmado por falha! O fallback visual temporário (CSS/JS) assumiu automaticamente para manter o site no ar.'
                    : "⚡ DISJUNTOR: O plugin '{$pluginName}' foi desarmado automaticamente para proteger o núcleo. Confira o Painel de Supervisão.";
                $this->notifications->push(
                    message: $msg,
                    type: 'error',
                    source: 'CircuitBreaker',
                    context: [
                        'code'   => $isSeo ? 'seo_fallback_active' : 'plugin_disarmed',
                        'plugin' => $pluginName,
                        'url'    => '/admin/monitor/errors',
                    ]
                );
            } catch (Throwable $ignored) {
            }
        }

        return $pluginName;
    }
}
