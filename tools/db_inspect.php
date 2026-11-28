<?php

declare(strict_types=1);

$dbPath = __DIR__ . '/../database/database.sqlite';

if (!file_exists($dbPath)) {
    fwrite(STDERR, "Missing SQLite DB at: {$dbPath}\n");
    exit(1);
}

$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function heading(string $title): void
{
    echo "\n[{$title}]\n";
}

heading('db_path');
echo $dbPath . "\n";

heading('tables');
$tables = $db->query("select name from sqlite_master where type='table' order by name")
    ->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $t) {
    echo $t . "\n";
}

$hasTable = static fn (string $name): bool => in_array($name, $tables, true);

if ($hasTable('gyms')) {
    heading('gyms');
    $stmt = $db->query('select id, name from gyms order by id limit 50');
    foreach ($stmt as $r) {
        echo $r['id'] . "\t" . ($r['name'] ?? '') . "\n";
    }
} else {
    heading('gyms');
    echo "(missing)\n";
}

if ($hasTable('products')) {
    heading('products_by_gym');
    $stmt = $db->query('select gym_id, count(*) as c from products group by gym_id order by c desc');
    foreach ($stmt as $r) {
        $gid = $r['gym_id'];
        echo (($gid === null) ? 'NULL' : $gid) . "\t" . $r['c'] . "\n";
    }

    heading('sample_products');
    $stmt = $db->query('select id, name, price, gym_id, show_on_pos, is_active from products order by id desc limit 20');
    foreach ($stmt as $r) {
        echo $r['id']
            . "\t" . ($r['name'] ?? '')
            . "\t price=" . $r['price']
            . "\t gym_id=" . $r['gym_id']
            . "\t show_on_pos=" . $r['show_on_pos']
            . "\t is_active=" . $r['is_active']
            . "\n";
    }
} else {
    heading('products');
    echo "(missing)\n";
}

if ($hasTable('users')) {
    heading('users');
    $stmt = $db->query("select id, email, role, gym_id from users order by id limit 100");
    foreach ($stmt as $r) {
        $gid = $r['gym_id'];
        echo $r['id']
            . "\t" . ($r['email'] ?? '')
            . "\t" . ($r['role'] ?? '')
            . "\t gym_id=" . (($gid === null) ? 'NULL' : $gid)
            . "\n";
    }
} else {
    heading('users');
    echo "(missing)\n";
}
