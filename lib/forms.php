<?php
declare(strict_types=1);

// Field definitions drive both rendering and validation.
// Keys: label, type (text|email|tel|textarea|select|time|decimal|int|color|slug|currency|timezone|checkbox|password),
//       required, maxlen, min, max, scale, options, help, default, rows, placeholder.

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = random_token(16);
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_token" value="' . h(csrf_token()) . '">'; }

function field(string $name, array $def, $value, ?string $error = null): string
{
    $id = $def['id'] ?? 'f_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $name);
    $type = $def['type'] ?? 'text';
    $n = h($name);
    $req = !empty($def['required']) ? ' required' : '';
    $ph = isset($def['placeholder']) ? ' placeholder="' . h($def['placeholder']) . '"' : '';
    $help = isset($def['help']) ? '<small class="help">' . h($def['help']) . '</small>' : '';
    $err = $error ? '<small class="error">' . h($error) . '</small>' : '';
    $val = $value === null ? '' : (string)$value;
    $label = h($def['label']) . (!empty($def['required']) ? '' : ' <span class="opt">optional</span>');

    if ($type === 'checkbox') {
        return '<div class="field check' . ($error ? ' has-error' : '') . '"><input type="hidden" name="' . $n . '" value="0"><label><input type="checkbox" id="' . $id . '" name="' . $n . '" value="1"' . ($val === '1' || $val === 'on' ? ' checked' : '') . '> ' . h($def['label']) . '</label>' . $help . $err . '</div>';
    }
    switch ($type) {
        case 'textarea':
            $input = '<textarea id="' . $id . '" name="' . $n . '" rows="' . (int)($def['rows'] ?? 4) . '"' . $req . $ph . '>' . h($val) . '</textarea>';
            break;
        case 'select':
            $opts = '';
            foreach ($def['options'] as $k => $l) $opts .= '<option value="' . h($k) . '"' . ((string)$k === $val ? ' selected' : '') . '>' . h($l) . '</option>';
            $input = '<select id="' . $id . '" name="' . $n . '"' . $req . '>' . $opts . '</select>';
            break;
        case 'date':
            $input = '<input type="date" id="' . $id . '" name="' . $n . '" value="' . h(substr($val, 0, 10)) . '"' . $req . '>';
            break;
        case 'time':
            $input = '<input type="time" id="' . $id . '" name="' . $n . '" value="' . h(substr($val, 0, 5)) . '"' . $req . '>';
            break;
        case 'color':
            $input = '<div class="color-row"><input type="color" id="' . $id . '" name="' . $n . '" value="' . h(safe_color($val, $def['default_display'] ?? '#0E4A2F')) . '"><code>' . h($val ?: 'not set') . '</code></div>';
            break;
        case 'password':
            $input = '<input type="password" id="' . $id . '" name="' . $n . '" autocomplete="' . h($def['autocomplete'] ?? 'new-password') . '"' . $req . $ph . '>';
            break;
        case 'decimal':
        case 'int':
            $input = '<input type="text" inputmode="decimal" id="' . $id . '" name="' . $n . '" value="' . h($val) . '"' . $req . $ph . '>';
            break;
        default:
            $html = ['email' => 'email', 'tel' => 'tel', 'url' => 'url'][$type] ?? 'text';
            $max = isset($def['maxlen']) ? ' maxlength="' . (int)$def['maxlen'] . '"' : '';
            $input = '<input type="' . $html . '" id="' . $id . '" name="' . $n . '" value="' . h($val) . '"' . $max . $req . $ph . '>';
    }
    return '<div class="field' . ($error ? ' has-error' : '') . '"><label for="' . $id . '">' . $label . '</label>' . $input . $help . $err . '</div>';
}

function fields(array $defs, array $names, array $values, array $errors): string
{
    $out = '';
    foreach ($names as $n) $out .= field($n, $defs[$n], $values[$n] ?? null, $errors[$n] ?? null);
    return $out;
}

// Returns [data, errors]. Empty optional values become the field's 'default' (or null).
function validate_fields(array $defs, array $names, array $in): array
{
    $data = [];
    $errors = [];
    foreach ($names as $n) {
        $d = $defs[$n];
        $type = $d['type'] ?? 'text';
        $raw = $in[$n] ?? '';
        if (!is_string($raw)) { $errors[$n] = 'Invalid value.'; continue; }
        $v = trim($raw);
        if ($type === 'checkbox') { $data[$n] = in_array($v, ['1', 'on'], true) ? 1 : 0; continue; }
        if ($v === '') {
            if (!empty($d['required'])) $errors[$n] = 'This is required.';
            $data[$n] = $d['default'] ?? null;
            continue;
        }
        switch ($type) {
            case 'email':
                $v = mb_strtolower($v);
                if (!filter_var($v, FILTER_VALIDATE_EMAIL)) $errors[$n] = 'Enter a valid email address.';
                break;
            case 'tel':
                if (!preg_match('/^[0-9 +()\-]{6,30}$/', $v)) $errors[$n] = 'Enter a valid phone number.';
                break;
            case 'select':
                if (!array_key_exists($v, $d['options'])) $errors[$n] = 'Choose one of the options.';
                break;
            case 'decimal':
            case 'int':
                if (!preg_match($type === 'int' ? '/^-?\d+$/' : '/^-?\d+(\.\d+)?$/', $v)) { $errors[$n] = $type === 'int' ? 'Enter a whole number.' : 'Enter a number.'; break; }
                $f = (float)$v;
                if ((isset($d['min']) && $f < $d['min']) || (isset($d['max']) && $f > $d['max'])) {
                    $errors[$n] = isset($d['max']) ? "Must be between {$d['min']} and {$d['max']}." : "Must be at least {$d['min']}.";
                }
                $v = $type === 'int' ? (int)$v : number_format($f, $d['scale'] ?? 2, '.', '');
                break;
            case 'date':
                if (!valid_date($v)) $errors[$n] = 'Enter a date like 2026-12-20.';
                break;
            case 'time':
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v)) $errors[$n] = 'Enter a time like 14:00.';
                $v = substr($v, 0, 5) . ':00';
                break;
            case 'color':
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $v)) $errors[$n] = 'Enter a colour like #0E4A2F.';
                $v = strtoupper($v);
                break;
            case 'slug':
                $v = strtolower($v);
                if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $v)) $errors[$n] = 'Use lowercase letters, numbers and single hyphens only.';
                elseif (in_array($v, RESERVED_SLUGS, true)) $errors[$n] = 'That slug is reserved. Choose another.';
                break;
            case 'currency':
                $v = strtoupper($v);
                if (!preg_match('/^[A-Z]{3}$/', $v)) $errors[$n] = 'Use a 3-letter currency code like LKR.';
                break;
            case 'timezone':
                if (!in_array($v, timezone_identifiers_list(), true)) $errors[$n] = 'Use a timezone like Asia/Colombo.';
                break;
        }
        if (isset($d['maxlen']) && is_string($v) && mb_strlen($v) > $d['maxlen']) $errors[$n] = "Keep this under {$d['maxlen']} characters.";
        $data[$n] = $v;
    }
    return [$data, $errors];
}
