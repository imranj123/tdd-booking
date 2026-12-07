<?php
declare(strict_types=1);

// Runs migrations/NNN_name.sql files in order, once each, recorded in the `migrations` table.
// Statements in a file are separated by ";" at the end of a line.
function run_migrations(): array
{
    db()->exec('CREATE TABLE IF NOT EXISTS migrations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(190) NOT NULL UNIQUE,
        ran_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $done = array_flip(array_column(rows('SELECT name FROM migrations'), 'name'));
    $files = glob(APP_ROOT . '/migrations/*.sql') ?: [];
    sort($files, SORT_STRING);
    $ran = [];
    foreach ($files as $file) {
        $name = basename($file, '.sql');
        if (isset($done[$name])) continue;
        foreach (split_sql((string)file_get_contents($file)) as $stmt) db()->exec($stmt);
        insert('migrations', ['name' => $name, 'ran_at' => now()]);
        $ran[] = $name;
    }
    return $ran;
}

function split_sql(string $sql): array
{
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    return array_values(array_filter(array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: []), 'strlen'));
}

// Drops every table in the database. Only for tests and local resets.
function drop_all_tables(): void
{
    if (is_production()) throw new RuntimeException('Refusing to drop tables in production.');
    db()->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (rows('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()') as $r) db()->exec('DROP TABLE IF EXISTS `' . $r['t'] . '`');
    db()->exec('SET FOREIGN_KEY_CHECKS = 1');
}
