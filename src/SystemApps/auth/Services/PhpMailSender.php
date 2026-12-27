<?php

declare(strict_types=1);

namespace DomainSystem\SystemApps\auth\Services;

use DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface;
use DomainSystem\SystemApps\Database\Connection;
use PDO;
use RuntimeException;
use Throwable;

class PhpMailSender implements EmailSenderInterface
{
    private PDO $db;

    public function __construct(Connection $connection)
    {
        $this->db = $connection->getPdo();
    }

    public function send(string $to, string $subject, string $message): void
    {
        $to = trim($to);
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Destinatário de e-mail inválido.');
        }

        $rootDir = defined('DOMAIN_SYSTEM_ROOT') ? rtrim((string)DOMAIN_SYSTEM_ROOT, '/\\') : dirname(__DIR__, 4);

        $host = '';
        $port = 465;
        $encryption = '';
        $user = '';
        $pass = '';
        $fromName = '';
        $fromAddress = '';

        // 0. Prioridade máxima: plugin oficial DomainMail (config/plugins/domain_mail.json)
        $domainMailCfgPath = $rootDir . '/config/plugins/domain_mail.json';
        if (is_file($domainMailCfgPath)) {
            $dm = @json_decode((string)@file_get_contents($domainMailCfgPath), true);
            if (is_array($dm) && (($dm['enabled'] ?? true) !== false)) {
                $host = trim((string)($dm['smtp_host'] ?? ''));
                $port = (int)($dm['smtp_port'] ?? 465);
                $encryption = strtolower(trim((string)($dm['smtp_encryption'] ?? '')));
                $user = trim((string)($dm['smtp_user'] ?? ''));
                $pass = $this->decryptSecret((string)($dm['smtp_pass'] ?? ''));
                $fromName = trim((string)($dm['mail_from_name'] ?? ''));
                $fromAddress = trim((string)($dm['mail_from_address'] ?? ''));
            }
        }

        // 1. Tabela settings (se DomainMail não definiu)
        if ($host === '' || $user === '' || $pass === '') {
            $settings = [];
            try {
                $stmt = $this->db->query("SELECT key_name, key_value FROM settings WHERE key_name LIKE 'smtp_%' OR key_name LIKE 'mail_%'");
                if ($stmt) {
                    $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
                }
            } catch (Throwable $e) {
                $settings = [];
            }

            $host = $host !== '' ? $host : trim((string)($settings['smtp_host'] ?? (getenv('SMTP_HOST') ?: '')));
            if ($port <= 0) {
                $port = (int)($settings['smtp_port'] ?? (getenv('SMTP_PORT') ?: 465));
            } elseif (!empty($settings['smtp_port']) || getenv('SMTP_PORT')) {
                $port = (int)($settings['smtp_port'] ?? getenv('SMTP_PORT'));
            }
            $user = $user !== '' ? $user : trim((string)($settings['smtp_user'] ?? (getenv('SMTP_USER') ?: '')));
            $pass = $pass !== '' ? $pass : $this->decryptSecret((string)($settings['smtp_pass'] ?? (getenv('SMTP_PASS') ?: '')));
            $fromName = $fromName !== '' ? $fromName : trim((string)($settings['mail_from_name'] ?? (getenv('MAIL_FROM_NAME') ?: '')));
            $fromAddress = $fromAddress !== '' ? $fromAddress : trim((string)($settings['mail_from_address'] ?? (getenv('MAIL_FROM_ADDRESS') ?: '')));
        }

        // 2. Fallback legado: DomainCommerce (config/plugins/commerce.json)
        if ($host === '' || $user === '' || $pass === '') {
            $commerceCfgPath = $rootDir . '/config/plugins/commerce.json';
            if (is_file($commerceCfgPath)) {
                $decoded = @json_decode((string)@file_get_contents($commerceCfgPath), true);
                if (is_array($decoded)) {
                    $host = $host !== '' ? $host : trim((string)($decoded['merchant_smtp_host'] ?? ''));
                    if (!empty($decoded['merchant_smtp_port']) && $port === 465) {
                        $port = (int)$decoded['merchant_smtp_port'];
                    }
                    $user = $user !== '' ? $user : trim((string)($decoded['merchant_smtp_user'] ?? ''));
                    $pass = $pass !== '' ? $pass : trim((string)($decoded['merchant_smtp_pass'] ?? ''));
                    if ($fromName === '' && !empty($decoded['merchant_store_name'])) {
                        $fromName = trim((string)$decoded['merchant_store_name']);
                    }
                    if ($fromAddress === '') {
                        $fromAddress = trim((string)($decoded['merchant_smtp_from'] ?? ''));
                    }
                }
            }
        }

        if ($fromName === '') {
            $fromName = 'RachidD Store';
        }
        if ($fromAddress === '') {
            $fromAddress = $user;
        }
        if ($port <= 0) {
            $port = 465;
        }

        if ($host === '' || $user === '' || $pass === '') {
            $err = 'SMTP não configurado. Instale e configure o plugin DomainMail (/admin/mail) ou defina SMTP_HOST, SMTP_USER e SMTP_PASS no .env.';
            error_log("[PhpMailSender] Tentou enviar email para {$to}: {$err}");
            $this->appendMailLog($rootDir, $to, $subject, 'failed', $err);
            throw new RuntimeException($err);
        }

        // 3. Sender SMTP nativo com SSL (465) ou STARTTLS (587)
        try {
            $this->sendSmtpNative($host, $port, $encryption, $user, $pass, $fromName, $fromAddress, $to, $subject, $message);
            $this->appendMailLog($rootDir, $to, $subject, 'sent', null);
        } catch (Throwable $e) {
            $err = $e->getMessage();
            error_log("[PhpMailSender] Falha ao enviar email SMTP para {$to}: {$err}");
            $this->appendMailLog($rootDir, $to, $subject, 'failed', $err);
            throw new RuntimeException($err, 0, $e);
        }
    }

    private function sendSmtpNative(
        string $host,
        int $port,
        string $encryption,
        string $user,
        string $pass,
        string $fromName,
        string $fromAddress,
        string $to,
        string $subject,
        string $message
    ): void {
        $useSsl = $encryption === 'ssl' || ($encryption === '' && $port === 465);
        $useStartTls = $encryption === 'tls' || ($encryption === '' && $port !== 465);
        $protocol = $useSsl ? 'ssl://' : '';

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ],
        ]);

        $socket = @stream_socket_client(
            $protocol . $host . ':' . $port,
            $errno,
            $errstr,
            12,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$socket) {
            throw new RuntimeException("Não foi possível conectar ao SMTP ({$host}:{$port}): {$errstr} (código {$errno})");
        }

        try {
            stream_set_timeout($socket, 12);
            $this->expectSmtpCode($this->readSmtp($socket), ['220'], 'Banner SMTP');

            $clientHost = !empty($_SERVER['SERVER_NAME']) ? (string)$_SERVER['SERVER_NAME'] : 'localhost';
            $clientHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', $clientHost) ?: 'localhost';

            fwrite($socket, "EHLO {$clientHost}\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['250'], 'EHLO');

            if ($useStartTls) {
                fwrite($socket, "STARTTLS\r\n");
                $this->expectSmtpCode($this->readSmtp($socket), ['220'], 'STARTTLS');
                $cryptoOk = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if ($cryptoOk !== true) {
                    throw new RuntimeException("Falha ao negociar STARTTLS com {$host}:{$port}.");
                }
                fwrite($socket, "EHLO {$clientHost}\r\n");
                $this->expectSmtpCode($this->readSmtp($socket), ['250'], 'EHLO pós-TLS');
            }

            fwrite($socket, "AUTH LOGIN\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['334'], 'AUTH LOGIN');

            fwrite($socket, base64_encode($user) . "\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['334'], 'AUTH usuário');

            fwrite($socket, base64_encode($pass) . "\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['235'], "Falha de autenticação SMTP para {$user}");

            $senderMail = preg_replace('/[\r\n]+/', '', $fromAddress !== '' ? $fromAddress : $user) ?? '';
            $senderMail = trim($senderMail);
            if ($senderMail === '' || filter_var($senderMail, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('Endereço de remetente (MAIL FROM) inválido.');
            }
            fwrite($socket, "MAIL FROM:<{$senderMail}>\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['250'], 'MAIL FROM');

            fwrite($socket, "RCPT TO:<{$to}>\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['250', '251'], 'RCPT TO');

            fwrite($socket, "DATA\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['354'], 'DATA');

            $senderName = $fromName !== '' ? $fromName : 'RachidD Store';
            $msgIdHost = str_contains($senderMail, '@') ? substr($senderMail, (int)strpos($senderMail, '@') + 1) : $clientHost;
            $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $msgIdHost . '>';

            $headers = "Date: " . date('r') . "\r\n";
            $headers .= "Message-ID: {$messageId}\r\n";
            $headers .= "From: =?UTF-8?B?" . base64_encode($senderName) . "?= <{$senderMail}>\r\n";
            $headers .= "Reply-To: <{$senderMail}>\r\n";
            $headers .= "To: <{$to}>\r\n";
            $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
            $headers .= "MIME-Version: 1.0\r\n";
            $headers .= "Content-Type: text/html; charset=utf-8\r\n";
            $headers .= "Content-Transfer-Encoding: 8bit\r\n";

            // Dot-stuffing RFC 5321 para linhas que começam com '.'
            $normalizedBody = preg_replace('/\r\n|\r|\n/', "\r\n", $message) ?? $message;
            $normalizedBody = preg_replace('/^\./m', '..', $normalizedBody) ?? $normalizedBody;

            fwrite($socket, $headers . "\r\n" . $normalizedBody . "\r\n.\r\n");
            $this->expectSmtpCode($this->readSmtp($socket), ['250'], 'Envio da mensagem');

            fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param array<int, string> $expectedCodes
     */
    private function expectSmtpCode(string $response, array $expectedCodes, string $stage): void
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($response)) ?: [];
        $lastLine = '';
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t !== '') {
                $lastLine = $t;
            }
        }
        $code = substr($lastLine, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            $detail = $lastLine !== '' ? $lastLine : 'sem resposta do servidor';
            throw new RuntimeException("Erro SMTP ({$stage}): {$detail}");
        }
    }

    private function readSmtp($socket): string
    {
        $data = '';
        while ($str = fgets($socket, 515)) {
            $data .= $str;
            if (strlen($str) >= 4 && $str[3] === ' ') {
                break;
            }
        }
        return $data;
    }

    private function decryptSecret(string $value): string
    {
        $trimmed = trim($value);
        if (!str_starts_with($trimmed, 'enc:v1:')) {
            return $trimmed;
        }
        $raw = base64_decode(substr($trimmed, 7), true);
        if (!is_string($raw) || strlen($raw) <= 28) {
            return '';
        }
        $appKey = (string)(getenv('APP_KEY') ?: ($_ENV['APP_KEY'] ?? 'domain-system-fallback-mail-key'));
        $key = hash('sha256', $appKey, true);
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = @openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return is_string($plain) ? $plain : '';
    }

    private function appendMailLog(string $rootDir, string $to, string $subject, string $status, ?string $error): void
    {
        $logPath = $rootDir . '/storage/cache/domain_mail_log.json';
        $dir = dirname($logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $fp = @fopen($logPath . '.lock', 'c+');
        if ($fp !== false) {
            @flock($fp, LOCK_EX);
        }
        try {
            $entries = [];
            if (is_file($logPath)) {
                $decoded = @json_decode((string)@file_get_contents($logPath), true);
                if (is_array($decoded)) {
                    $entries = $decoded;
                }
            }
            array_unshift($entries, [
                'sent_at' => gmdate('c'),
                'to'      => $to,
                'subject' => mb_substr($subject, 0, 180, 'UTF-8'),
                'status'  => $status,
                'error'   => $error !== null ? mb_substr($error, 0, 300, 'UTF-8') : null,
            ]);
            if (count($entries) > 100) {
                $entries = array_slice($entries, 0, 100);
            }
            $encoded = json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                @file_put_contents($logPath, $encoded, LOCK_EX);
            }
        } finally {
            if ($fp !== false) {
                @flock($fp, LOCK_UN);
                fclose($fp);
            }
        }
    }
}
