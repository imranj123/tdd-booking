<?php
declare(strict_types=1);

// Minimal .env loader (no Composer). Real environment variables win over the file.
function load_env(string $file): void
{
    if (!is_file($file)) return;
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (!preg_match('/^(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m)) continue;
        [$k, $v] = [$m[1], $m[2]];
        if ($v !== '' && ($v[0] === '"' || $v[0] === "'")) {
            $q = $v[0];
            $end = strrpos($v, $q);
            $v = $end > 0 ? substr($v, 1, $end - 1) : substr($v, 1);
            if ($q === '"') $v = str_replace(['\\n', '\\"', '\\\\'], ["\n", '"', '\\'], $v);
        } else {
            $v = trim((string)preg_replace('/\s+#.*$/', '', $v));
        }
        if (getenv($k) !== false) continue;
        $_ENV[$k] = $v;
        putenv("$k=$v");
    }
}

function env(string $k, ?string $default = null): ?string
{
    $v = getenv($k);
    if ($v === false) $v = $_ENV[$k] ?? false;
    return ($v === false || $v === null || $v === '') ? $default : (string)$v;
}
