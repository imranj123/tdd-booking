<?php
declare(strict_types=1);

$p = current_property();
$errors = [];
$values = $p;

if (is_post()) {
    if (post('remove_logo') === '1') {
        if ($p['logo_path']) @unlink(storage_path() . '/' . $p['logo_path']);
        update_current_property(['logo_path' => null]);
        log_activity('branding.logo_removed', ['property_id' => tenant_id()]);
        flash('Logo removed.');
        redirect('/dashboard/settings/branding');
    }

    [$data, $errors] = validate_property(PROPERTY_GROUPS['branding'], $_POST, (int)$p['id']);

    $file = $_FILES['logo'] ?? null;
    $newLogo = null;
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
        $info = $file['error'] === UPLOAD_ERR_OK ? @getimagesize($file['tmp_name']) : false;
        if ($file['error'] !== UPLOAD_ERR_OK) $errors['logo'] = 'The upload failed. Try again with a smaller file.';
        elseif ($file['size'] > 2 * 1024 * 1024) $errors['logo'] = 'Keep the logo under 2 MB.';
        elseif (!$info || !isset($types[$info[2]])) $errors['logo'] = 'Upload a PNG, JPG or WebP image.';
        elseif ($info[0] > 4000 || $info[1] > 4000) $errors['logo'] = 'Keep the logo under 4000 × 4000 pixels.';
        else {
            $name = 'logos/p' . tenant_id() . '-' . random_token(6) . '.' . $types[$info[2]];
            storage_path('logos');
            if (!move_uploaded_file($file['tmp_name'], storage_path() . '/' . $name)) $errors['logo'] = 'Could not save the file. Try again.';
            else $newLogo = $name;
        }
    }

    if (!$errors) {
        if ($newLogo) {
            if ($p['logo_path']) @unlink(storage_path() . '/' . $p['logo_path']);
            $data['logo_path'] = $newLogo;
        }
        update_current_property($data);
        log_activity('branding.updated', ['property_id' => tenant_id(), 'meta' => ['logo_changed' => (bool)$newLogo, 'changes' => change_set($p, array_diff_key($data, ['logo_path' => 1]))]]);
        flash('Branding saved.');
        redirect('/dashboard/settings/branding');
    }
    if ($newLogo) @unlink(storage_path() . '/' . $newLogo);
    $values = array_merge($values, array_intersect_key($_POST, array_flip(PROPERTY_GROUPS['branding'])));
}

layout_start('Branding', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'Your logo and colours appear in this dashboard and, later, on your booking page.');
settings_tabs('/dashboard/settings/branding');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<form method="post" action="/dashboard/settings/branding" enctype="multipart/form-data" class="card form">
  <?= csrf_field() ?>
  <div class="field<?= isset($errors['logo']) ? ' has-error' : '' ?>">
    <label for="logo">Logo <span class="opt">PNG, JPG or WebP, up to 2 MB</span></label>
    <div class="logo-row">
      <div class="logo-preview"><?php if ($u = logo_url($p)): ?><img src="<?= h($u) ?>" alt="Current logo"><?php else: ?><span class="muted small">No logo</span><?php endif; ?></div>
      <input type="file" id="logo" name="logo" accept="image/png,image/jpeg,image/webp">
    </div>
    <?php if (isset($errors['logo'])): ?><small class="error"><?= h($errors['logo']) ?></small><?php endif; ?>
  </div>
  <div class="grid-2"><?= fields(property_defs(), PROPERTY_GROUPS['branding'], $values, $errors) ?></div>
  <div class="brand-preview" aria-hidden="true"><span>Header preview</span></div>
  <div class="form-actions">
    <button class="btn pri" type="submit">Save</button>
    <?php if ($p['logo_path']): ?><button class="btn ghost" type="submit" name="remove_logo" value="1" formnovalidate>Remove logo</button><?php endif; ?>
  </div>
</form>
<?php layout_end();
