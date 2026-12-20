<?php
declare(strict_types=1);

// Photo uploads for room types and the property gallery.
// Files live in storage/photos/p{property}/ and are served by /media/photos/{property}/{file}.
// With GD: resized to large (1600px) and thumb (400px), WebP when the server supports it. Without GD: kept as uploaded.

const PHOTO_MAX_BYTES = 8 * 1024 * 1024;
const PHOTO_LARGE = 1600;
const PHOTO_THUMB = 400;
const PHOTO_MAX_PER_SET = 40;
const PHOTO_LIMITS = ['room_type_photos' => 40, 'property_photos' => 80];
function photo_limit(string $table): int { return PHOTO_LIMITS[$table] ?? PHOTO_MAX_PER_SET; }
const PHOTO_TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

function photo_url(int $propertyId, ?string $path): ?string
{
    if (!$path || !preg_match('#^photos/p(\d+)/([a-z0-9-]+\.(?:webp|jpg|png))$#', $path, $m) || (int)$m[1] !== $propertyId) return null;
    return '/media/photos/' . $propertyId . '/' . $m[2];
}

// Turns $_FILES['x'] with multiple files into a list of single-file arrays.
function uploaded_files(string $key): array
{
    $f = $_FILES[$key] ?? null;
    if (!$f || !isset($f['name'])) return [];
    if (!is_array($f['name'])) return [$f];
    $out = [];
    foreach ($f['name'] as $i => $_) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $out[] = ['name' => $f['name'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
    return $out;
}

// Checks one upload. Returns an error message or null.
function photo_upload_error(array $file): ?string
{
    $name = mb_substr((string)$file['name'], 0, 80);
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) return "$name is too big. Keep photos under 8 MB.";
    if ($file['error'] !== UPLOAD_ERR_OK) return "$name didn't upload. Try again.";
    if ($file['size'] > PHOTO_MAX_BYTES) return "$name is too big. Keep photos under 8 MB.";
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !isset(PHOTO_TYPES[$info[2]])) return "$name isn't a JPG, PNG or WebP image.";
    if ($info[0] * $info[1] > 40_000_000) return "$name has too many pixels. Keep it under 40 megapixels.";
    return null;
}

/**
 * Stores one image file for a property. Returns ['path' => ..., 'thumb_path' => ...] (relative to storage).
 * $source is a file path (an uploaded tmp file or, in tests, any file).
 */
function store_photo(int $propertyId, string $source): array
{
    $info = @getimagesize($source);
    if (!$info || !isset(PHOTO_TYPES[$info[2]])) throw new RuntimeException('Not a supported image.');
    $dir = 'photos/p' . $propertyId;
    storage_path($dir);
    $base = $dir . '/' . random_token(8);

    $img = photo_gd_load($source, $info[2]);
    if (!$img) {
        // No GD (or no support for this format): keep the original for both sizes.
        $path = $base . '.' . PHOTO_TYPES[$info[2]];
        if (!@copy($source, storage_path() . '/' . $path)) throw new RuntimeException('Could not save the file.');
        return ['path' => $path, 'thumb_path' => $path];
    }
    $ext = function_exists('imagewebp') ? 'webp' : 'jpg';
    $large = $base . '-lg.' . $ext;
    $thumb = $base . '-th.' . $ext;
    photo_gd_save(photo_gd_fit($img, PHOTO_LARGE), storage_path() . '/' . $large, $ext, 82);
    photo_gd_save(photo_gd_fit($img, PHOTO_THUMB), storage_path() . '/' . $thumb, $ext, 78);
    imagedestroy($img);
    return ['path' => $large, 'thumb_path' => $thumb];
}

function photo_gd_load(string $file, int $type)
{
    if (!function_exists('imagecreatetruecolor')) return null;
    $img = match ($type) {
        IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($file) : false,
        IMAGETYPE_PNG => function_exists('imagecreatefrompng') ? @imagecreatefrompng($file) : false,
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
        default => false,
    };
    if (!$img) return null;
    // Phone photos: respect the EXIF rotation.
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (int)(@exif_read_data($file)['Orientation'] ?? 1);
        $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($angle && ($r = imagerotate($img, $angle, 0))) { imagedestroy($img); $img = $r; }
    }
    return $img;
}

// Scales down so the longest side is at most $max (never scales up).
function photo_gd_fit($img, int $max)
{
    $w = imagesx($img);
    $h = imagesy($img);
    $scale = min(1, $max / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $out = imagecreatetruecolor($nw, $nh);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // transparent PNGs get a white background
    imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
    return $out;
}

function photo_gd_save($img, string $file, string $ext, int $quality): void
{
    $ok = $ext === 'webp' ? imagewebp($img, $file, $quality) : imagejpeg($img, $file, $quality);
    imagedestroy($img);
    if (!$ok) throw new RuntimeException('Could not save the resized photo.');
}

function delete_photo_files(array $photo): void
{
    foreach (array_unique(array_filter([$photo['path'] ?? null, $photo['thumb_path'] ?? null])) as $p) {
        if (preg_match('#^photos/p\d+/[a-z0-9-]+\.(webp|jpg|png)$#', $p)) @unlink(storage_path() . '/' . $p);
    }
}

// Uploaded file → stored photo. In tests (no real upload) the file is copied.
function store_uploaded_photo(int $propertyId, array $file): array
{
    if (!is_uploaded_file($file['tmp_name']) && app_env() !== 'testing') throw new RuntimeException('Not an uploaded file.');
    return store_photo($propertyId, $file['tmp_name']);
}

/**
 * Handles the shared photo actions (upload, alt, delete, order) for one set of photos.
 * $table = room_type_photos or property_photos; $set = extra columns that pick the set (e.g. ['room_type_id' => 5]).
 */
function handle_photo_post(string $table, int $propertyId, array $set): void
{
    assert_tenant_table($table);
    $setWhere = '';
    $setArgs = [];
    foreach ($set as $k => $v) { $setWhere .= ' AND ' . ident($k) . ' = ?'; $setArgs[] = $v; }
    $do = post('do');

    if ($do === 'photo_upload') {
        $files = uploaded_files('photos');
        if (!$files) { flash('Choose one or more photos to upload.', 'err'); return; }
        $have = (int)val("SELECT COUNT(*) FROM `$table` WHERE property_id = ?$setWhere", [$propertyId, ...$setArgs]);
        $next = (int)val("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM `$table` WHERE property_id = ?$setWhere", [$propertyId, ...$setArgs]);
        $added = 0;
        foreach ($files as $f) {
            if ($have + $added >= photo_limit($table)) { flash('You can have up to ' . photo_limit($table) . ' photos here.', 'warn'); break; }
            if ($err = photo_upload_error($f)) { flash($err, 'err'); continue; }
            try {
                $stored = store_uploaded_photo($propertyId, $f);
            } catch (Throwable $e) {
                flash(mb_substr((string)$f['name'], 0, 80) . ' could not be saved. Try another file.', 'err');
                continue;
            }
            $alt = mb_substr(trim((string)preg_replace('/[_-]+/', ' ', pathinfo((string)$f['name'], PATHINFO_FILENAME))), 0, 255);
            $cat = isset(PHOTO_CATEGORIES[post('category')]) ? post('category') : null;
            insert($table, ['property_id' => $propertyId] + $set + $stored + ['alt' => $alt ?: null, 'category' => $cat, 'sort_order' => $next++, 'created_at' => now()]);
            $added++;
        }
        if ($added) {
            flash($added === 1 ? 'Photo added.' : "$added photos added.");
            log_activity('photos.added', ['property_id' => $propertyId, 'meta' => $set + ['count' => $added]]);
        }
        return;
    }
    if ($do === 'photo_order') {
        $ids = $_POST['order'] ?? [];
        if (is_array($ids)) save_order($table, $propertyId, $ids, ltrim($setWhere, ' AND'), $setArgs);
        log_activity('photos.changed', ['property_id' => $propertyId, 'meta' => $set + ['what' => 'order']]);
        flash('Photo order saved.');
        return;
    }
    $photo = row("SELECT * FROM `$table` WHERE id = ? AND property_id = ?$setWhere", [(int)post('photo_id'), $propertyId, ...$setArgs]);
    if (!$photo) abort(404);
    if ($do === 'photo_alt') {
        $cat = isset(PHOTO_CATEGORIES[post('category')]) ? post('category') : null;
        q("UPDATE `$table` SET alt = ?, category = ? WHERE id = ? AND property_id = ?", [mb_substr(post('alt'), 0, 255) ?: null, $cat, $photo['id'], $propertyId]);
        log_activity('photos.changed', ['property_id' => $propertyId, 'meta' => $set + ['what' => 'description', 'photo_id' => (int)$photo['id']]]);
        flash('Description saved.');
    } elseif ($do === 'photo_delete') {
        q("DELETE FROM `$table` WHERE id = ? AND property_id = ?", [$photo['id'], $propertyId]);
        delete_photo_files($photo);
        log_activity('photos.deleted', ['property_id' => $propertyId, 'meta' => $set + ['photo_id' => (int)$photo['id']]]);
        flash('Photo deleted.');
    } elseif ($do === 'photo_cover') {
        $ids = array_column(rows("SELECT id FROM `$table` WHERE property_id = ?$setWhere ORDER BY sort_order, id", [$propertyId, ...$setArgs]), 'id');
        save_order($table, $propertyId, array_merge([(int)$photo['id']], $ids), ltrim($setWhere, ' AND'), $setArgs);
        log_activity('photos.changed', ['property_id' => $propertyId, 'meta' => $set + ['what' => 'cover', 'photo_id' => (int)$photo['id']]]);
        flash('Cover photo set.');
    } else {
        abort(400);
    }
}

// Renders the photo manager for one set. $action = form URL.
function photo_manager(string $table, int $propertyId, array $photos, string $action, string $intro): void
{
    ?>
    <?php $catOpts = function (?string $sel): string { $o = '<option value="">No category</option>'; foreach (PHOTO_CATEGORIES as $k => $l) $o .= '<option value="' . h($k) . '"' . ($sel === $k ? ' selected' : '') . '>' . h($l) . '</option>'; return $o; }; ?>
    <p class="muted small"><?= h($intro) ?> JPG, PNG or WebP up to 8 MB each, up to <?= photo_limit($table) ?> photos. Large photos are resized and compressed for you. The first photo is the cover. Drag to reorder.</p>
    <form method="post" action="<?= h($action) ?>" enctype="multipart/form-data" class="upload-row" data-bulk-upload>
      <?= csrf_field() ?><input type="hidden" name="do" value="photo_upload">
      <label class="sr-only" for="photos">Photos</label>
      <input type="file" id="photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>
      <label class="sr-only" for="up_cat">Category</label><select id="up_cat" name="category"><?= $catOpts(null) ?></select>
      <button class="btn pri" type="submit">Upload</button>
    </form>
    <?php if (!$photos): ?>
      <p class="muted">No photos yet.</p>
    <?php else: ?>
      <ul class="photo-grid" data-sortable data-sort-form="sort-<?= h($table) ?>">
      <?php foreach ($photos as $i => $ph): ?>
        <li class="photo" draggable="true" data-id="<?= (int)$ph['id'] ?>">
          <img src="<?= h(photo_url($propertyId, $ph['thumb_path'] ?: $ph['path'])) ?>" alt="<?= h($ph['alt'] ?? '') ?>" loading="lazy">
          <?php if ($i === 0): ?><span class="badge ok cover-badge">Cover</span><?php endif; ?>
          <form method="post" action="<?= h($action) ?>" class="photo-alt"><?= csrf_field() ?><input type="hidden" name="do" value="photo_alt"><input type="hidden" name="photo_id" value="<?= (int)$ph['id'] ?>">
            <label class="sr-only" for="alt<?= (int)$ph['id'] ?>">Description</label>
            <input type="text" id="alt<?= (int)$ph['id'] ?>" name="alt" value="<?= h($ph['alt'] ?? '') ?>" maxlength="255" placeholder="Describe the photo">
            <label class="sr-only" for="cat<?= (int)$ph['id'] ?>">Category</label><select id="cat<?= (int)$ph['id'] ?>" name="category"><?= $catOpts($ph['category'] ?? null) ?></select>
            <button class="btn sm" type="submit">Save</button></form>
          <div class="photo-actions">
            <?php if ($i > 0): ?><form method="post" action="<?= h($action) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="photo_cover"><input type="hidden" name="photo_id" value="<?= (int)$ph['id'] ?>"><button class="btn sm ghost" type="submit">Make cover</button></form><?php endif; ?>
            <form method="post" action="<?= h($action) ?>" data-confirm="Delete this photo?"><?= csrf_field() ?><input type="hidden" name="do" value="photo_delete"><input type="hidden" name="photo_id" value="<?= (int)$ph['id'] ?>"><button class="btn sm danger" type="submit">Delete</button></form>
          </div>
        </li>
      <?php endforeach; ?>
      </ul>
      <form method="post" action="<?= h($action) ?>" id="sort-<?= h($table) ?>" hidden><?= csrf_field() ?><input type="hidden" name="do" value="photo_order"></form>
    <?php endif;
}
