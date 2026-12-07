<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

try {
    start_web_session();
    [$status, $headers, $body] = dispatch();
} catch (Throwable $e) {
    error_log('[tdd-booking] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $status = 500;
    $headers = [];
    $msg = app_debug() ? $e->getMessage() : ($e instanceof PDOException ? 'A database error happened. Details are in the server error log.' : '');
    try { $body = render_error_page(500, $msg); } catch (Throwable) { $body = '<h1>Something went wrong</h1>'; }
}

http_response_code($status);
foreach (security_headers() + $headers as $k => $v) header($k . ': ' . $v);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $body;
