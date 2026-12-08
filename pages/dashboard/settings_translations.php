<?php
declare(strict_types=1);

// Property content in other languages. English is what you type everywhere else; empty translations fall back to it.
$p = current_property();
$pid = tenant_id();
$langs = array_values(array_diff(property_languages($p), ['en']));
$lang = in_array(query('lang'), $langs, true) ? query('lang') : ($langs[0] ?? null);
$self = '/dashboard/settings/translations' . ($lang ? '?lang=' . $lang : '');

// Every translatable text of this property: key "type:id:field" → [label, English].
$items = [];
foreach (TRANSLATABLE['property'] as $f => $l) $items["property:$pid:$f"] = [$l, (string)$p[$f]];
foreach (scoped_rows('room_types', '1 = 1', [], 'sort_order, id') as $rt) foreach (TRANSLATABLE['room_type'] as $f => $l) $items["room_type:{$rt['id']}:$f"] = [$rt['name'] . ' · ' . $l, (string)$rt[$f]];
foreach (scoped_rows('addons', '1 = 1', [], 'sort_order, id') as $a) foreach (TRANSLATABLE['addon'] as $f => $l) $items["addon:{$a['id']}:$f"] = ['Add-on: ' . $a['name'] . ' · ' . $l, (string)$a[$f]];
$items = array_filter($items, fn($x) => trim($x[1]) !== '');

$current = $lang ? translations_for($pid, $lang) : [];
$values = [];
foreach ($items as $k => $_) $values[$k] = $current[$k] ?? '';
$err = null;
if (is_post() && $lang) {
    $in = is_array($_POST['tr'] ?? null) ? $_POST['tr'] : [];
    if (post('do') === 'auto') {
        // Fill empty fields with machine translations for review. Nothing is saved yet.
        $todo = [];
        foreach ($items as $k => [, $en]) if (trim((string)($in[$k] ?? '')) === '') $todo[$k] = $en;
        foreach ($items as $k => $_) $values[$k] = (string)($in[$k] ?? '');
        try {
            foreach (auto_translate($todo, $lang) as $k => $txt) if (isset($items[$k])) $values[$k] = $txt;
            flash('Machine translations filled in. Check them, then press Save.', 'warn');
            log_activity('translations.auto', ['property_id' => $pid, 'meta' => ['lang' => $lang, 'count' => count($todo)]]);
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    } else {
        $n = 0;
        foreach ($items as $k => $_) {
            [$type, $id, $field] = explode(':', $k);
            $text = (string)($in[$k] ?? '');
            if ($text === (string)($current[$k] ?? '')) continue;
            save_translation($pid, $type, (int)$id, $field, $lang, $text);
            $n++;
        }
        log_activity('translations.saved', ['property_id' => $pid, 'meta' => ['lang' => $lang, 'changed' => $n]]);
        flash($n ? "Saved $n translation" . ($n === 1 ? '' : 's') . '.' : 'Nothing changed.');
        redirect($self);
    }
}

layout_start('Translations', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'Your descriptions, room names, add-ons and policies in other languages.');
settings_tabs('/dashboard/settings/translations');
if ($err) echo '<div class="flash err" role="alert">' . h($err) . '</div>';
?>
<?php if (!$langs): ?>
  <section class="card"><p>Your site is only in English. Turn on more languages under <a href="/dashboard/settings/website">Website &amp; SEO</a>.</p></section>
<?php else: ?>
  <nav class="tabs" aria-label="Language"><?php foreach ($langs as $l): ?><a href="?lang=<?= h($l) ?>"<?= $l === $lang ? ' class="on" aria-current="page"' : '' ?>><?= h(LANGUAGES[$l]) ?></a><?php endforeach; ?></nav>
  <form method="post" action="<?= h($self) ?>" class="card form">
    <?= csrf_field() ?>
    <p class="muted small">Left: your English text. Right: <?= h(LANGUAGES[$lang]) ?>. Leave a box empty to show English. Buttons, dates and the booking steps are translated for you.</p>
    <?php foreach ($items as $k => [$label, $en]): $long = mb_strlen($en) > 80 || str_contains($en, "\n"); ?>
      <div class="tr-row">
        <div><b class="small"><?= h($label) ?></b><div class="en"><?= h($en) ?></div></div>
        <div><label class="sr-only" for="tr_<?= h(md5($k)) ?>"><?= h($label) ?> (<?= h(LANGUAGES[$lang]) ?>)</label>
          <?php if ($long): ?><textarea id="tr_<?= h(md5($k)) ?>" name="tr[<?= h($k) ?>]" rows="<?= min(10, 2 + intdiv(mb_strlen($en), 90)) ?>" lang="<?= h($lang) ?>"><?= h($values[$k]) ?></textarea>
          <?php else: ?><input id="tr_<?= h(md5($k)) ?>" name="tr[<?= h($k) ?>]" value="<?= h($values[$k]) ?>" lang="<?= h($lang) ?>"><?php endif; ?></div>
      </div>
    <?php endforeach; ?>
    <div class="form-actions"><button class="btn pri" type="submit" name="do" value="save">Save</button>
      <button class="btn ghost" type="submit" name="do" value="auto"<?= env('OPENAI_API_KEY') ? '' : ' disabled title="Needs OPENAI_API_KEY in .env"' ?>>Auto-translate empty boxes</button></div>
  </form>
<?php endif;
layout_end();
