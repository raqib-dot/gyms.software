<?php

declare(strict_types=1);

if ($argc < 3) {
    fwrite(STDERR, "Usage: php tools/mysql_set_password.php <email> <newPassword>\n");
    exit(2);
}

$email = $argv[1];
$newPassword = $argv[2];

function parseEnvFile(string $path): array
{
    $vars = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $eq = strpos($line, '=');
        if ($eq === false) {
            continue;
        }
        $k = trim(substr($line, 0, $eq));
        $v = trim(substr($line, $eq + 1));
        if ($v !== '' && ($v[0] === '"' || $v[0] === "'")) {
            $quote = $v[0];
            if (str_ends_with($v, $quote)) {
                $v = substr($v, 1, -1);
            }
        }
        $vars[$k] = $v;
    }
    return $vars;
}

$root = realpath(__DIR__ . '/..');
if (!$root) {
    fwrite(STDERR, "Could not resolve repo root\n");
    exit(1);
}

$envPath = $root . DIRECTORY_SEPARATOR . '.env';
if (!file_exists($envPath)) {
    fwrite(STDERR, "Missing .env at: {$envPath}\n");
    exit(1);
}

$env = parseEnvFile($envPath);

$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = $env['DB_PORT'] ?? '3306';
$dbName = $env['DB_DATABASE'] ?? '';
$user = $env['DB_USERNAME'] ?? '';
$pass = $env['DB_PASSWORD'] ?? '';

if ($dbName === '' || $user === '') {
    fwrite(STDERR, "DB_DATABASE/DB_USERNAME missing in .env\n");
    exit(1);
}

$dsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "Failed to connect to MySQL: " . $e->getMessage() . "\n");
    exit(1);
}

$hash = password_hash($newPassword, PASSWORD_BCRYPT);

$update = $pdo->prepare('update users set password = ?, updated_at = now() where email = ?');
$update->execute([$hash, $email]);

if ($update->rowCount() < 1) {
    fwrite(STDERR, "No user updated (email not found?): {$email}\n");
    exit(3);
}

echo "Updated password for {$email} (rows={$update->rowCount()})\n";
