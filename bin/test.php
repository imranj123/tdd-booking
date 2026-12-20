<?php
declare(strict_types=1);
// Test runner (no PHPUnit, no Composer).  php bin/test.php [filter]
// TEST_SHARD=1/4 runs every 4th test only (CI runs the 4 parts at once, each with its own database).
// Needs a MySQL database whose name ends in _test. All its tables are dropped and rebuilt.
if (PHP_SAPI !== 'cli') exit;

putenv('APP_ENV=testing');
putenv('MAIL_DRIVER=array');
putenv('APP_URL=https://booking.test');
putenv('PLATFORM_HOSTS=booking.test');
if (!getenv('APP_KEY')) putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
if (!getenv('APP_ENV_FILE') && is_file(dirname(__DIR__) . '/.env.testing')) putenv('APP_ENV_FILE=' . dirname(__DIR__) . '/.env.testing');
require dirname(__DIR__) . '/lib/bootstrap.php';

if (!str_ends_with((string)env('DB_NAME'), '_test')) { fwrite(STDERR, "Refusing to run: DB_NAME must end in _test.\n"); exit(2); }

// Any PHP warning or notice fails the test it happens in.
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no)) return false; // silenced with @
    throw new ErrorException($msg, 0, $no, $file, $line);
});

drop_all_tables();
run_migrations();
require dirname(__DIR__) . '/tests/helpers.php';

$filter = $argv[1] ?? '';
$pass = 0;
$fail = [];
$n = 0;
[$shard, $shards] = array_map('intval', explode('/', getenv('TEST_SHARD') ?: '1/1')) + [1, 1];
if ($shards < 1 || $shard < 1 || $shard > $shards) { fwrite(STDERR, "TEST_SHARD must look like 1/4.\n"); exit(2); }
// Load every file first: test files share fixtures.
$suites = [];
foreach (glob(dirname(__DIR__) . '/tests/*Test.php') ?: [] as $file) {
    $before = get_defined_functions()['user'];
    require $file;
    $suites[basename($file, '.php')] = array_filter(array_diff(get_defined_functions()['user'], $before), fn($f) => str_starts_with($f, 'test_'));
}
foreach ($suites as $suite => $tests) {
    echo $suite . "\n";
    foreach ($tests as $t) {
        if ($filter !== '' && !str_contains($t, strtolower($filter))) continue;
        if ($n++ % $shards !== $shard - 1) continue;
        reset_state();
        try {
            $t();
            $pass++;
            echo "  \033[32m✓\033[0m $t\n";
        } catch (Throwable $e) {
            $fail[] = $t;
            echo "  \033[31m✗ $t\033[0m\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    at " . str_replace(dirname(__DIR__) . DIRECTORY_SEPARATOR, '', $e->getFile()) . ':' . $e->getLine() . "\n";
        }
    }
}
echo "\n$pass passed, " . count($fail) . " failed\n";
exit($fail ? 1 : 0);
