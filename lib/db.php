<?php
declare(strict_types=1);

// PDO with real prepared statements. Same helper names as difference-workflow.
function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!env('DB_NAME')) throw new RuntimeException('Database is not configured. Fill in DB_* in .env.');
    $dsn = 'mysql:host=' . env('DB_HOST', 'localhost') . ';port=' . env('DB_PORT', '3306') . ';dbname=' . env('DB_NAME') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, (string)env('DB_USER', ''), (string)env('DB_PASS', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $off = (new DateTime())->format('P');
    $pdo->exec("SET time_zone = '$off'");
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute(array_values($args));
    return $st;
}

function row(string $sql, array $args = []): ?array
{
    $r = q($sql, $args)->fetch();
    return $r ?: null;
}

function rows(string $sql, array $args = []): array
{
    return q($sql, $args)->fetchAll();
}

function val(string $sql, array $args = [])
{
    $v = q($sql, $args)->fetchColumn();
    return $v === false ? null : $v;
}

function ident(string $s): string
{
    if (!preg_match('/^[a-z_][a-z0-9_]*$/', $s)) throw new InvalidArgumentException("Bad SQL identifier: $s");
    return $s;
}

function insert(string $table, array $data): int
{
    $cols = array_map('ident', array_keys($data));
    q('INSERT INTO `' . ident($table) . '` (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($data));
    return (int)db()->lastInsertId();
}

// UPDATE with an explicit WHERE (always pass one).
function update_where(string $table, array $data, string $where, array $args): int
{
    if (!$data) return 0;
    $set = implode(', ', array_map(fn($c) => '`' . ident($c) . '` = ?', array_keys($data)));
    return q('UPDATE `' . ident($table) . "` SET $set WHERE $where", [...array_values($data), ...$args])->rowCount();
}
