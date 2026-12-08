<?php
declare(strict_types=1);

// Tiny PDF writer (no libraries): A4 pages, Helvetica / Helvetica-Bold, text, filled rectangles, lines.
// Coordinates are in points from the TOP-left (converted to PDF's bottom-left internally).

final class TinyPdf
{
    private array $pages = [];
    private string $cur = '';
    public const W = 595.28;
    public const H = 841.89;

    public function addPage(): void
    {
        if ($this->cur !== '') $this->pages[] = $this->cur;
        $this->cur = ' ';
    }

    private static function rgb(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) $hex = '000000';
        return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
    }

    // PDF strings use WinAnsi here: convert UTF-8 and escape ( ) \.
    private static function str(string $s): string
    {
        $s = str_replace(['–', '—', '’', '‘', '“', '”', '→', '·', '…'], ['-', '-', "'", "'", '"', '"', '->', '-', '...'], $s);
        $c = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        if ($c === false) $c = preg_replace('/[^\x20-\x7E]/', '?', $s);
        return '(' . str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $c) . ')';
    }

    public function text(float $x, float $y, string $s, float $size = 10, bool $bold = false, string $color = '#111111'): void
    {
        $this->cur .= sprintf("BT /%s %.2F Tf %s rg %.2F %.2F Td %s Tj ET\n", $bold ? 'F2' : 'F1', $size, self::rgb($color), $x, self::H - $y, self::str($s));
    }

    public function rect(float $x, float $y, float $w, float $h, string $color): void
    {
        $this->cur .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", self::rgb($color), $x, self::H - $y - $h, $w, $h);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = '#DDDDDD', float $w = 0.7): void
    {
        $this->cur .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", self::rgb($color), $w, $x1, self::H - $y1, $x2, self::H - $y2);
    }

    // Approximate width of Helvetica text (average glyph ≈ 0.5em, bold ≈ 0.55em).
    public static function width(string $s, float $size, bool $bold = false): float
    {
        return mb_strlen($s) * $size * ($bold ? 0.56 : 0.5);
    }

    public static function wrap(string $s, float $size, float $maxWidth): array
    {
        $out = [];
        foreach (preg_split('/\R/', $s) as $para) {
            $line = '';
            foreach (preg_split('/\s+/', trim($para)) as $word) {
                $try = $line === '' ? $word : "$line $word";
                if ($line !== '' && self::width($try, $size) > $maxWidth) { $out[] = $line; $line = $word; } else { $line = $try; }
            }
            $out[] = $line;
        }
        return $out;
    }

    public function output(): string
    {
        if ($this->cur !== '') { $this->pages[] = $this->cur; $this->cur = ''; }
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = 5;
        $pageObjs = [];
        foreach ($this->pages as $content) {
            $pageObjs[] = [$n, $n + 1, $content];
            $kids[] = "$n 0 R";
            $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        foreach ($pageObjs as [$p, $c, $content]) {
            $objs[$p] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $c);
            $objs[$c] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        }
        ksort($objs);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $i => $o) { $offsets[$i] = strlen($pdf); $pdf .= "$i 0 obj\n$o\nendobj\n"; }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
        return $pdf . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}

// Booking voucher PDF (guest email attachment and download).
function booking_voucher_pdf(array $booking, array $property): string
{
    $pb = json_decode((string)$booking['price_breakdown'], true) ?: [];
    $cur = $booking['currency'];
    $brand = safe_color($property['primary_color'], TDD_COLOR);
    $accent = safe_color($property['secondary_color'], TDD_ACCENT);
    $ink = contrast_ink($brand) === '#FFFFFF' ? '#FFFFFF' : '#0B2B1C';
    $pdf = new TinyPdf();
    $pdf->addPage();
    $pdf->rect(0, 0, TinyPdf::W, 118, $brand);
    $pdf->rect(0, 118, TinyPdf::W, 5, $accent);
    $pdf->text(40, 52, $property['name'], 22, true, $ink);
    $pdf->text(40, 76, trim(implode(', ', array_filter([$property['address'], $property['city'], $property['country']]))), 10, false, $ink);
    $pdf->text(40, 98, t('BOOKING VOUCHER'), 10, true, $ink);
    $label = booking_status_label($booking);
    $pdf->text(TinyPdf::W - 40 - TinyPdf::width($booking['reference'], 20, true), 58, $booking['reference'], 20, true, $ink);
    $pdf->text(TinyPdf::W - 40 - TinyPdf::width($label, 11, true), 80, $label, 11, true, $ink);

    $y = 160;
    $row = function (string $k, string $v) use ($pdf, &$y): void {
        $pdf->text(40, $y, $k, 9, true, '#6B7C70');
        foreach (TinyPdf::wrap($v, 11, 360) as $i => $line) { $pdf->text(170, $y + $i * 15, $line, 11); }
        $y += 15 * max(1, count(TinyPdf::wrap($v, 11, 360))) + 8;
    };
    $row(t('GUEST'), $booking['guest_name'] . ' · ' . $booking['guest_email'] . ' · ' . $booking['guest_phone']);
    $row(t('CHECK-IN'), ldate($booking['check_in'], true) . ', ' . t('from') . ' ' . substr((string)$property['check_in_time'], 0, 5));
    $row(t('CHECK-OUT'), ldate($booking['check_out'], true) . ', ' . t('by') . ' ' . substr((string)$property['check_out_time'], 0, 5));
    $row(t('STAY'), tn((int)$booking['nights'], '{n} night', '{n} nights') . ' · ' . tn((int)$booking['adults'], '{n} adult', '{n} adults') . ($booking['children'] ? ', ' . tn((int)$booking['children'], '{n} child', '{n} children') : ''));
    $rooms = rows('SELECT rt.name, u.name AS unit FROM booking_rooms br JOIN room_types rt ON rt.id = br.room_type_id AND rt.property_id = br.property_id
                   LEFT JOIN units u ON u.id = br.unit_id AND u.property_id = br.property_id WHERE br.property_id = ? AND br.booking_id = ?', [$booking['property_id'], $booking['id']]);
    $row(t('ROOMS'), implode(', ', array_map(fn($r) => $r['name'], $rooms)) ?: '-');
    if ($booking['special_requests']) $row(t('REQUESTS'), (string)$booking['special_requests']);

    $y += 6;
    $pdf->line(40, $y, TinyPdf::W - 40, $y, '#CCCCCC');
    $y += 22;
    $money = fn($v) => money($v, $cur);
    $line = function (string $k, string $v, bool $bold = false) use ($pdf, &$y): void {
        $pdf->text(40, $y, $k, $bold ? 12 : 10.5, $bold);
        $pdf->text(TinyPdf::W - 40 - TinyPdf::width($v, $bold ? 12 : 10.5, $bold), $y, $v, $bold ? 12 : 10.5, $bold);
        $y += $bold ? 20 : 17;
    };
    foreach ($pb['rooms'] ?? [] as $r) $line($r['name'] . ' (' . tn(count($r['nights']), '{n} night', '{n} nights') . ')', $money($r['line_total']));
    foreach ($pb['discounts'] ?? [] as $d) $line(t('Discount') . ': ' . $d['name'], '-' . $money($d['amount']));
    foreach ($pb['addons'] ?? [] as $a) {
        $line(t('Add-on') . ': ' . $a['name'] . ($a['pricing_type'] === 'per_item' && (int)$a['quantity'] > 1 ? ' x ' . (int)$a['quantity'] : ''), $money($a['total']));
        foreach ($a['info'] ?? [] as $k => $v) if ((string)$v !== '') { $pdf->text(52, $y - 4, $k . ': ' . $v, 8.5, false, '#6B7C70'); $y += 11; }
    }
    if ($booking['override_reason']) $line(t('Price agreed with the property'), '');
    $line(t('Subtotal'), $money($booking['subtotal']));
    if ((float)$booking['service_charge']) $line(t('Service charge'), $money($booking['service_charge']));
    if ((float)$booking['vat']) $line(t('VAT'), $money($booking['vat']));
    $line(t('Total'), $money($booking['total']), true);
    $line(t('Paid'), $money($booking['amount_paid']));
    $line(t('Balance due at the property'), $money(from_cents(max(0, to_cents($booking['total']) - to_cents($booking['amount_paid'])))), true);

    $y += 14;
    foreach ([[t('Cancellation policy'), (string)tr((int)$property['id'], 'property', (int)$property['id'], 'cancellation_policy', $property['cancellation_policy'])], [t('Contact'), trim(implode(' · ', array_filter([$property['phone'], $property['whatsapp'] && $property['whatsapp'] !== $property['phone'] ? 'WhatsApp ' . $property['whatsapp'] : null, $property['email']])))]] as [$k, $v]) {
        if ($v === '') continue;
        $pdf->text(40, $y, $k, 10, true, $brand === '#FFFFFF' ? '#0E4A2F' : $brand);
        $y += 15;
        foreach (TinyPdf::wrap($v, 9.5, TinyPdf::W - 80) as $l) { if ($y > 800) break; $pdf->text(40, $y, $l, 9.5, false, '#333333'); $y += 13; }
        $y += 10;
    }
    $pdf->text(40, 822, t('Booked online with {name}', ['name' => $property['name']]) . ' · powered by The Difference Digital', 8, false, '#888888');
    return $pdf->output();
}

// The voucher in the guest's language where the PDF font can show it (Latin scripts); Russian and Chinese get English.
function voucher_pdf_localised(array $b, array $p): string
{
    $l = in_array($b['lang'] ?? 'en', ['de', 'fr'], true) ? $b['lang'] : 'en';
    return with_lang($l, fn() => booking_voucher_pdf($b, $p));
}
