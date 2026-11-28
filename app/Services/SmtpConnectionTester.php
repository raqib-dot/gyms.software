<?php

namespace App\Services;

use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * Live SMTP connection test for the platform mailer, used by the
 * Email tab of System Settings. Opens a real connection with the saved
 * host/port/encryption/credentials and reports the outcome — nothing
 * is assumed and no email is sent.
 */
class SmtpConnectionTester
{
    private const CONNECT_TIMEOUT_SECONDS = 12;

    /**
     * @return array{ok: bool, message: string, host: string, port: int, encryption: string, authenticated: bool, elapsedMs: int}
     */
    public function test(string $mailer): array
    {
        $config = (array) config("mail.mailers.{$mailer}", []);
        $transportType = (string) ($config['transport'] ?? '');

        $host = trim((string) ($config['host'] ?? ''));
        $port = (int) ($config['port'] ?? 587);
        $scheme = (string) ($config['scheme'] ?? 'smtp');
        $username = trim((string) ($config['username'] ?? ''));
        $password = (string) ($config['password'] ?? '');

        $result = [
            'ok' => false,
            'message' => '',
            'host' => $host,
            'port' => $port,
            'encryption' => $scheme === 'smtps' ? 'SSL/TLS' : 'STARTTLS',
            'authenticated' => false,
            'elapsedMs' => 0,
        ];

        if ($transportType !== 'smtp') {
            $result['message'] = "The \"{$mailer}\" mailer does not use SMTP, so there is no connection to test.";

            return $result;
        }

        if ($host === '') {
            $result['message'] = 'No SMTP host is configured. Save the SMTP settings first.';

            return $result;
        }

        $startedAt = microtime(true);

        try {
            $transport = $this->makeTransport($host, $port, $scheme === 'smtps');
            if ($username !== '') {
                $transport->setUsername($username);
                $transport->setPassword($password);
            }

            $transport->start();
            $transport->stop();

            $result['ok'] = true;
            $result['authenticated'] = $username !== '';
            $result['message'] = $username !== ''
                ? "Connected to {$host}:{$port} and signed in as {$username}."
                : "Connected to {$host}:{$port}. No username is configured, so sign-in was not tested.";
        } catch (\Throwable $e) {
            $result['message'] = 'Connection failed: '.$e->getMessage();
        }

        $result['elapsedMs'] = (int) round((microtime(true) - $startedAt) * 1000);

        return $result;
    }

    protected function makeTransport(string $host, int $port, bool $tls): EsmtpTransport
    {
        $transport = new EsmtpTransport($host, $port, $tls);
        $transport->getStream()->setTimeout(self::CONNECT_TIMEOUT_SECONDS);

        return $transport;
    }
}
