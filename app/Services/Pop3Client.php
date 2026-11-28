<?php

namespace App\Services;

/**
 * Minimal POP3-over-TLS client used to pull inbound mail from Mailcow
 * reply mailboxes. Implemented on raw sockets because PHP 8.4+ no longer
 * bundles ext-imap, and POP3 is all the puller needs: list, retrieve,
 * delete, quit.
 */
class Pop3Client
{
    /** @var resource|null */
    private $stream = null;

    public function connect(string $host, int $port = 995, int $timeoutSeconds = 15): void
    {
        $stream = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errorCode,
            $errorMessage,
            $timeoutSeconds,
        );

        if ($stream === false) {
            throw new \RuntimeException("POP3 connection to {$host}:{$port} failed: {$errorMessage}");
        }

        stream_set_timeout($stream, $timeoutSeconds);
        $this->stream = $stream;
        $this->expectOk('connect');
    }

    public function login(string $username, string $password): void
    {
        $this->sendLine('USER '.$username);
        $this->expectOk('USER');
        $this->sendLine('PASS '.$password);
        $this->expectOk('PASS');
    }

    /**
     * @return array<int,int> message number => size in bytes
     */
    public function listMessages(): array
    {
        $this->sendLine('LIST');
        $this->expectOk('LIST');

        $messages = [];
        foreach ($this->readMultiLine() as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if (count($parts) >= 2 && ctype_digit($parts[0])) {
                $messages[(int) $parts[0]] = (int) $parts[1];
            }
        }

        return $messages;
    }

    public function retrieve(int $number): string
    {
        $this->sendLine('RETR '.$number);
        $this->expectOk('RETR '.$number);

        return implode("\r\n", $this->readMultiLine());
    }

    public function delete(int $number): void
    {
        $this->sendLine('DELE '.$number);
        $this->expectOk('DELE '.$number);
    }

    /**
     * Commits pending deletions and closes the connection.
     */
    public function quit(): void
    {
        if ($this->stream === null) {
            return;
        }

        try {
            $this->sendLine('QUIT');
            $this->readLine();
        } finally {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    private function sendLine(string $line): void
    {
        if ($this->stream === null) {
            throw new \RuntimeException('POP3 connection is not open.');
        }

        if (@fwrite($this->stream, $line."\r\n") === false) {
            throw new \RuntimeException('POP3 write failed.');
        }
    }

    private function readLine(): string
    {
        if ($this->stream === null) {
            throw new \RuntimeException('POP3 connection is not open.');
        }

        $line = fgets($this->stream, 8192);
        if ($line === false) {
            throw new \RuntimeException('POP3 read failed or timed out.');
        }

        return rtrim($line, "\r\n");
    }

    private function expectOk(string $context): void
    {
        $line = $this->readLine();
        if (! str_starts_with($line, '+OK')) {
            throw new \RuntimeException("POP3 {$context} failed: {$line}");
        }
    }

    /**
     * Reads a multi-line response body up to the bare "." terminator,
     * un-stuffing lines that start with "..".
     *
     * @return array<int,string>
     */
    private function readMultiLine(): array
    {
        $lines = [];

        while (true) {
            $line = $this->readLine();
            if ($line === '.') {
                break;
            }
            if (str_starts_with($line, '..')) {
                $line = substr($line, 1);
            }
            $lines[] = $line;
        }

        return $lines;
    }
}
