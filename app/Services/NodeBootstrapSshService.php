<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class NodeBootstrapSshService
{
    public function runScript(
        string $host,
        string $username,
        string $privateKey,
        string $script,
        int $timeoutSeconds = 900,
        ?callable $onOutput = null
    ): void {
        $this->assertSshBinaryAvailable();

        $resolvedHost = trim($host);
        $resolvedUser = trim($username);
        if ($resolvedHost === '' || $resolvedUser === '') {
            throw new \RuntimeException('SSH host/username is required.');
        }

        $keyFile = $this->writeTemporaryKey($privateKey);

        try {
            $command = [
                'ssh',
                '-o',
                'StrictHostKeyChecking=no',
                '-o',
                'UserKnownHostsFile=/dev/null',
                '-i',
                $keyFile,
                $resolvedUser . '@' . $resolvedHost,
                'bash -lc ' . escapeshellarg($script),
            ];

            $process = new Process($command);
            $process->setTimeout(max(60, $timeoutSeconds));
            if ($onOutput !== null) {
                $process->run(function (string $type, string $buffer) use ($onOutput): void {
                    if ($buffer === '') {
                        return;
                    }

                    $onOutput($type, $buffer);
                });
            } else {
                $process->run();
            }

            if (!$process->isSuccessful()) {
                $error = trim($process->getErrorOutput());
                if ($error === '') {
                    $error = trim($process->getOutput());
                }

                throw new \RuntimeException(
                    'SSH command failed: ' . mb_substr($error !== '' ? $error : 'unknown error', 0, 2000)
                );
            }
        } finally {
            @unlink($keyFile);
        }
    }

    private function assertSshBinaryAvailable(): void
    {
        $probe = new Process(['ssh', '-V']);
        $probe->setTimeout(10);
        $probe->run();

        if (!$probe->isSuccessful() && stripos($probe->getErrorOutput(), 'OpenSSH') === false) {
            throw new \RuntimeException('OpenSSH client binary is not available on this host.');
        }
    }

    private function writeTemporaryKey(string $privateKey): string
    {
        $resolved = $this->normalizePrivateKey($privateKey);
        if ($resolved === '') {
            throw new \RuntimeException('Bootstrap SSH private key is not configured.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'launch-key-');
        if (!is_string($tmp) || $tmp === '') {
            throw new \RuntimeException('Unable to create temporary key file for SSH.');
        }

        file_put_contents($tmp, $resolved);
        @chmod($tmp, 0600);

        return $tmp;
    }

    private function normalizePrivateKey(string $raw): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        $normalized = trim($normalized);
        if ($normalized === '') {
            return '';
        }

        // Ensure the key file ends with a newline to avoid parser edge-cases in OpenSSH/libcrypto.
        return $normalized . "\n";
    }
}
