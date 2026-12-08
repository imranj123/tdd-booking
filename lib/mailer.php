<?php
declare(strict_types=1);

// MAIL_DRIVER: smtp (send), log (write to storage/logs/mail.log), array (tests: kept in memory).
// $opts: reply_to, from_name, attachments [[name, mime, data], ...]
function send_mail(string $to, string $subject, string $html, array $opts = []): void
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Bad recipient address.');
    if (isset($opts['reply_to']) && !filter_var($opts['reply_to'], FILTER_VALIDATE_EMAIL)) unset($opts['reply_to']);
    $driver = env('MAIL_DRIVER', 'log');
    if ($driver === 'array') {
        if (!empty($GLOBALS['__mail_fail'])) throw new RuntimeException('The email could not be sent: test failure');
        $GLOBALS['__mail'][] = ['to' => $to, 'subject' => $subject, 'html' => $html] + $opts;
        return;
    }
    if ($driver === 'log') {
        @file_put_contents(storage_path('logs') . '/mail.log', '[' . now() . "] To: $to | $subject\n" . strip_tags(str_replace(['<br>', '</p>'], "\n", $html)) . "\n\n", FILE_APPEND | LOCK_EX);
        return;
    }
    try {
        smtp_send($to, $subject, $html, $opts);
    } catch (Throwable $e) {
        error_log('[tdd-booking mail] ' . $e->getMessage());
        throw new RuntimeException('The email could not be sent: ' . $e->getMessage());
    }
}

function mail_layout(string $title, string $bodyHtml, ?string $button = null, ?string $url = null): string
{
    $btn = $button && $url ? '<p style="margin:28px 0"><a href="' . h($url) . '" style="background:#0E4A2F;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600;display:inline-block">' . h($button) . '</a></p><p style="color:#6b7280;font-size:13px">Or paste this link into your browser:<br>' . h($url) . '</p>' : '';
    return '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px;color:#111827;line-height:1.55">'
        . '<p style="font-weight:700;color:#0E4A2F;margin:0 0 20px">TDD Booking</p><h1 style="font-size:20px;margin:0 0 12px">' . h($title) . '</h1>'
        . $bodyHtml . $btn . '<p style="color:#9ca3af;font-size:12px;margin-top:32px">The Difference Digital · booking.thedifferencedigital.com</p></div>';
}

function smtp_send(string $to, string $subject, string $html, array $opts = []): void
{
    $host = (string)env('MAIL_HOST');
    $port = (int)env('MAIL_PORT', '465');
    $enc = env('MAIL_ENCRYPTION', 'ssl');
    $from = (string)env('MAIL_FROM');
    if ($host === '' || $from === '') throw new RuntimeException('MAIL_HOST and MAIL_FROM must be set.');
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) throw new RuntimeException("Could not connect to the mail server ($errstr).");
    stream_set_timeout($s, 20);
    $read = function () use ($s): string {
        $data = '';
        while (($line = fgets($s, 1024)) !== false) { $data .= $line; if (strlen($line) < 4 || $line[3] === ' ') break; }
        return $data;
    };
    $cmd = function (string $c, array $ok) use ($s, $read): string {
        if ($c !== '') fwrite($s, $c . "\r\n");
        $r = $read();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException('Mail server replied: ' . trim($r));
        return $r;
    };
    $ehlo = 'EHLO ' . (parse_url(app_url(), PHP_URL_HOST) ?: 'localhost');
    $cmd('', [220]);
    $cmd($ehlo, [250]);
    if ($enc === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('Could not start TLS with the mail server.');
        $cmd($ehlo, [250]);
    }
    if (env('MAIL_USER')) {
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode((string)env('MAIL_USER')), [334]);
        $cmd(base64_encode((string)env('MAIL_PASS', '')), [235]);
    }
    $cmd("MAIL FROM:<$from>", [250]);
    $cmd("RCPT TO:<$to>", [250, 251]);
    $cmd('DATA', [354]);
    $boundary = 'b' . random_token(8);
    $text = html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</h1>'], "\n", $html)), ENT_QUOTES, 'UTF-8');
    $enc64 = fn(string $x) => '=?UTF-8?B?' . base64_encode($x) . '?=';
    $alt = implode("\r\n", [
        "--$boundary",
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        '',
        rtrim(chunk_split(base64_encode($text), 76, "\r\n")),
        "--$boundary",
        'Content-Type: text/html; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        '',
        rtrim(chunk_split(base64_encode($html), 76, "\r\n")),
        "--$boundary--",
    ]);
    $headers = [
        'From: ' . $enc64((string)($opts['from_name'] ?? env('MAIL_FROM_NAME', 'TDD Booking'))) . " <$from>",
        "To: <$to>",
        'Subject: ' . $enc64($subject),
        'Date: ' . date('r'),
        'Message-ID: <' . random_token(12) . '@' . substr(strrchr($from, '@') ?: '@localhost', 1) . '>',
        'MIME-Version: 1.0',
    ];
    if (!empty($opts['reply_to'])) $headers[] = 'Reply-To: <' . $opts['reply_to'] . '>';
    if (empty($opts['attachments'])) {
        $msg = implode("\r\n", array_merge($headers, ["Content-Type: multipart/alternative; boundary=\"$boundary\"", '', $alt]));
    } else {
        $mixed = 'm' . random_token(8);
        $parts = ["--$mixed", "Content-Type: multipart/alternative; boundary=\"$boundary\"", '', $alt];
        foreach ($opts['attachments'] as [$name, $mime, $data]) {
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$name);
            $parts = array_merge($parts, ["--$mixed", "Content-Type: $mime; name=\"$name\"", 'Content-Transfer-Encoding: base64',
                "Content-Disposition: attachment; filename=\"$name\"", '', rtrim(chunk_split(base64_encode((string)$data), 76, "\r\n"))]);
        }
        $parts[] = "--$mixed--";
        $msg = implode("\r\n", array_merge($headers, ["Content-Type: multipart/mixed; boundary=\"$mixed\"", ''], $parts));
    }
    $msg = (string)preg_replace('/^\./m', '..', $msg); // SMTP dot-stuffing
    fwrite($s, $msg . "\r\n.\r\n");
    $r = $read();
    if ((int)substr($r, 0, 3) !== 250) throw new RuntimeException('Mail server rejected the message: ' . trim($r));
    try { $cmd('QUIT', [221]); } catch (Throwable) {}
    fclose($s);
}
