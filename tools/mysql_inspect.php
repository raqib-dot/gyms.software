<?php

declare(strict_types=1);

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

echo "[db]\n";
echo "host={$host}\n";
echo "port={$port}\n";
echo "database={$dbName}\n";
echo "username={$user}\n";
echo "password=" . ($pass === '' ? '[empty]' : '[set]') . "\n";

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

function heading(string $title): void
{
    echo "\n[{$title}]\n";
}

heading('tables');
$tables = $pdo->prepare('select table_name from information_schema.tables where table_schema = ? order by table_name');
$tables->execute([$GLOBALS['dbName']]);
foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $t) {
    echo $t . "\n";
}

function tryQuery(PDO $pdo, string $title, string $sql, array $params = []): void
{
    heading($title);
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if (!$rows) {
            echo "(no rows)\n";
            return;
        }
        foreach ($rows as $row) {
            echo json_encode($row, JSON_UNESCAPED_SLASHES) . "\n";
        }
    } catch (Throwable $e) {
        echo "(query failed) " . $e->getMessage() . "\n";
    }
}

tryQuery($pdo, 'gyms_sample', 'select id, name, created_at from gyms order by id desc limit 10');
tryQuery($pdo, 'users_roles_sample', 'select id, email, role, gym_id, created_at from users order by id desc limit 20');
tryQuery($pdo, 'products_sample', 'select id, name, price, gym_id, show_on_pos, is_active, created_at from products order by id desc limit 20');
