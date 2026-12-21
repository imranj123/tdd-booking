<?php
declare(strict_types=1);

// Builds lang/{code}.php from lang/source.tsv (English, de, fr, ru, zh, si, ta; tab-separated). Edit the TSV, then run: php bin/lang_build.php
$dir = dirname(__DIR__) . '/lang';
$lines = file($dir . '/source.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$head = explode("\t", array_shift($lines));
$out = [];
foreach ($lines as $n => $line) {
    $cols = explode("\t", $line);
    if (count($cols) !== count($head)) { fwrite(STDERR, 'Line ' . ($n + 2) . " has the wrong number of columns\n"); exit(1); }
    foreach (array_slice($head, 1, null, true) as $i => $code) if (trim($cols[$i]) !== '') $out[$code][$cols[0]] = $cols[$i];
}
foreach ($out as $code => $map) {
    file_put_contents("$dir/$code.php", "<?php\n// Generated from lang/source.tsv by bin/lang_build.php. Edit the TSV, not this file.\nreturn " . var_export($map, true) . ";\n");
    echo "$code: " . count($map) . " strings\n";
}
