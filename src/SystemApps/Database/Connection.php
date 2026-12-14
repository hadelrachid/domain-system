<?php

declare(strict_types=1);

namespace DomainSystem\SystemApps\Database;

use DomainSystem\Core\Contracts\DatabaseConnectionInterface;
use PDO;
use PDOException;
use Exception;

class Connection implements DatabaseConnectionInterface
{
    private ?PDO $pdo = null;
    private float $lastActivityAt = 0.0;
    private string $dsn;
    private string $user;
    private string $pass;
    private array $options;

    public function __construct(string $dsn, string $user = '', string $pass = '', array $options = [])
    {
        $this->dsn = $dsn;
        $this->user = $user;
        $this->pass = $pass;

        $defaultOptions = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        
        $this->options = array_replace($defaultOptions, $options);
        // Conexão estritamente lazy: só abre PDO no primeiro getPdo(), evitando abrir MySQL em requisições bloqueadas pelo No-Break Shield.
    }

    private function connect(): void
    {
        $maxAttempts = 2;
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $this->pdo = new PDO($this->dsn, $this->user, $this->pass, $this->options);
                $this->lastActivityAt = microtime(true);
                if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                    try {
                        $this->pdo->exec("SET SESSION wait_timeout = 28800, interactive_timeout = 28800");
                    } catch (\Throwable $e) {}
                }
                return;
            } catch (PDOException $e) {
                $lastException = $e;
                if ($attempt < $maxAttempts && $this->isTransientConnectionError($e)) {
                    usleep(150000);
                    continue;
                }
                throw new Exception("Connection failed: " . $e->getMessage(), 0, $e);
            }
        }

        if ($lastException !== null) {
            throw new Exception("Connection failed: " . $lastException->getMessage(), 0, $lastException);
        }
    }

    private function isTransientConnectionError(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());
        foreach ([
            '[2002]',
            '[2006]',
            '[1040]',
            '[1203]',
            '[2013]',
            'server has gone away',
            'too many connections',
            'max_user_connections',
            'operation not permitted',
            'connection refused',
        ] as $needle) {
            if (str_contains($msg, $needle)) {
                return true;
            }
        }
        return false;
    }

    public function getPdo(): PDO
    {
        if ($this->pdo === null) {
            $this->connect();
        } elseif ((microtime(true) - $this->lastActivityAt) >= 30.0) {
            try {
                @$this->pdo->query('SELECT 1');
                $this->lastActivityAt = microtime(true);
            } catch (\Throwable $e) {
                $this->connect();
            }
        }
        return $this->pdo;
    }
}
