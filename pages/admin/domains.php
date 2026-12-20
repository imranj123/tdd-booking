<?php
declare(strict_types=1);

$platformHost = platform_hosts()[0] ?? 'booking.thedifferencedigital.com';
$back = safe_path(post('return')) ?? '/admin/domains' . (query('property_id') !== '' ? '?property_id=' . (int)query('property_id') : '');

if (is_post()) {
    $do = post('do');
    if ($do === 'add') {
        $pid = (int)post('property_id');
        $domain = clean_domain(post('domain'));
        $valid = (bool)preg_match('/^(?=.{4,190}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain);
        if (!val('SELECT id FROM properties WHERE id = ?', [$pid])) flash('Choose a property.', 'err');
        elseif (!$valid) flash('That doesn\'t look like a domain. Use something like book.clientsite.com.', 'err');
        elseif (is_platform_host($domain) || str_ends_with($domain, '.' . $platformHost)) flash('That address belongs to ' . BRAND . ' itself.', 'err');
        elseif (val('SELECT id FROM property_domains WHERE domain = ?', [$domain])) flash("$domain is already added.", 'err');
        else {
            $first = !val('SELECT id FROM property_domains WHERE property_id = ?', [$pid]);
            $did = insert('property_domains', ['property_id' => $pid, 'domain' => $domain, 'is_primary' => $first ? 1 : 0, 'created_at' => now()]);
            log_activity('domain.added', ['property_id' => $pid, 'entity_type' => 'domain', 'entity_id' => $did, 'meta' => ['domain' => $domain]]);
            flash("$domain added. Ask the client to create the CNAME record, then mark it verified.");
        }
        redirect($back);
    }

    $d = row('SELECT * FROM property_domains WHERE id = ?', [(int)post('id')]);
    if (!$d) abort(404);
    $log = fn(string $action, array $meta = []) => log_activity($action, ['property_id' => (int)$d['property_id'], 'entity_type' => 'domain', 'entity_id' => (int)$d['id'], 'meta' => ['domain' => $d['domain']] + $meta]);
    switch ($do) {
        case 'verify':
            q('UPDATE property_domains SET verified_at = NOW() WHERE id = ?', [$d['id']]);
            $log('domain.verified');
            flash($d['domain'] . ' is verified. Guests visiting it now see the booking page.');
            break;
        case 'unverify':
            q('UPDATE property_domains SET verified_at = NULL WHERE id = ?', [$d['id']]);
            $log('domain.unverified');
            flash($d['domain'] . ' is no longer verified, so it stops serving the booking page.');
            break;
        case 'ssl':
            $s = post('ssl_status');
            if (!in_array($s, ['pending', 'active', 'failed'], true)) abort(400);
            q('UPDATE property_domains SET ssl_status = ? WHERE id = ?', [$s, $d['id']]);
            $log('domain.ssl_changed', ['ssl_status' => $s]);
            flash('SSL status updated.');
            break;
        case 'primary':
            q('UPDATE property_domains SET is_primary = (id = ?) WHERE property_id = ?', [$d['id'], $d['property_id']]);
            $log('domain.primary');
            flash($d['domain'] . ' is now the primary domain.');
            break;
        case 'delete':
            q('DELETE FROM property_domains WHERE id = ?', [$d['id']]);
            $log('domain.removed');
            flash($d['domain'] . ' removed.');
            break;
        default:
            abort(400);
    }
    redirect($back);
}

// DNS check on request only (it's slow): does the domain point at the platform?
$checkId = (int)query('check');
$check = null;
if ($checkId && ($cd = row('SELECT * FROM property_domains WHERE id = ?', [$checkId]))) {
    $cname = @dns_get_record($cd['domain'], DNS_CNAME) ?: [];
    $targets = array_map(fn($r) => rtrim(strtolower($r['target'] ?? ''), '.'), $cname);
    $platformIps = @gethostbynamel($platformHost) ?: [];
    $ips = @gethostbynamel($cd['domain']) ?: [];
    $check = ['domain' => $cd['domain'], 'cname' => $targets, 'ok' => in_array($platformHost, $targets, true) || ($ips && array_intersect($ips, $platformIps)), 'ips' => $ips];
}

$filter = (int)query('property_id');
$list = rows('SELECT d.*, p.name AS property_name FROM property_domains d JOIN properties p ON p.id = d.property_id'
    . ($filter ? ' WHERE d.property_id = ?' : '') . ' ORDER BY p.name, d.is_primary DESC, d.domain', $filter ? [$filter] : []);
$properties = rows('SELECT id, name FROM properties ORDER BY name');

layout_start('Domains', ['zone' => 'admin']);
page_head('Custom domains', 'Let a property use its own address, like book.clientsite.com.');
?>
<section class="card callout">
  <h2>How to connect a client domain</h2>
  <ol>
    <li>The client adds this DNS record where their domain is managed:
      <div class="dns"><span><b>Type</b> CNAME</span><span><b>Name</b> book</span><span><b>Points to</b> <?= h($platformHost) ?></span></div>
      <small class="muted">For book.clientsite.com the name is "book". TTL can stay on the default.</small></li>
    <li>In cPanel → Domains, add the domain as an <b>alias</b> of the booking site (same folder), then run <b>AutoSSL</b>.</li>
    <li>Use <b>Check DNS</b> below. When it points here, click <b>Mark verified</b> and set SSL to active once https works.</li>
  </ol>
</section>

<?php if ($check): ?>
  <div class="flash <?= $check['ok'] ? 'ok' : 'warn' ?>" role="status">
    <b><?= h($check['domain']) ?></b>: <?= $check['ok'] ? 'points to ' . BRAND . '.' : 'doesn\'t point here yet.' ?>
    <?= $check['cname'] ? 'CNAME → ' . h(implode(', ', $check['cname'])) . '.' : 'No CNAME found.' ?>
    <?= $check['ips'] ? 'Resolves to ' . h(implode(', ', $check['ips'])) . '.' : '' ?>
  </div>
<?php endif; ?>

<section class="card">
  <div class="card-head"><h2>Add a domain</h2></div>
  <form method="post" action="/admin/domains" class="form inline-form wrap">
    <?= csrf_field() ?><input type="hidden" name="do" value="add">
    <label class="sr-only" for="dp">Property</label>
    <select id="dp" name="property_id" required><option value="">Choose property…</option>
      <?php foreach ($properties as $p): ?><option value="<?= (int)$p['id'] ?>"<?= $filter === (int)$p['id'] ? ' selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?>
    </select>
    <label class="sr-only" for="dd">Domain</label><input id="dd" name="domain" placeholder="book.clientsite.com" required>
    <button class="btn pri" type="submit">Add domain</button>
  </form>
</section>

<?php if (!$list): ?>
  <div class="card empty"><p>No custom domains yet.</p></div>
<?php else: ?>
<div class="table-wrap card">
<table class="table">
  <thead><tr><th>Domain</th><th>Property</th><th>Verified</th><th>SSL</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach ($list as $d): $hid = '<input type="hidden" name="id" value="' . (int)$d['id'] . '">' . csrf_field(); ?>
    <tr>
      <td><b><?= h($d['domain']) ?></b> <?= $d['is_primary'] ? badge('Primary') : '' ?></td>
      <td><a href="/admin/properties/<?= (int)$d['property_id'] ?>"><?= h($d['property_name']) ?></a></td>
      <td><?= $d['verified_at'] ? badge('Verified', 'ok') . '<br><small class="muted">' . h(nice_date($d['verified_at'])) . '</small>' : badge('Not verified', 'warn') ?></td>
      <td>
        <form method="post" action="/admin/domains" class="inline"><?= $hid ?><input type="hidden" name="do" value="ssl">
          <label class="sr-only" for="ssl<?= (int)$d['id'] ?>">SSL status</label>
          <select id="ssl<?= (int)$d['id'] ?>" name="ssl_status" data-autosubmit>
            <?php foreach (['pending', 'active', 'failed'] as $s): ?><option value="<?= $s ?>"<?= $d['ssl_status'] === $s ? ' selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?>
          </select><noscript><button class="btn sm">Set</button></noscript>
        </form>
      </td>
      <td class="actions-cell">
        <a class="btn sm ghost" href="/admin/domains?check=<?= (int)$d['id'] ?><?= $filter ? '&property_id=' . $filter : '' ?>">Check DNS</a>
        <form method="post" action="/admin/domains" class="inline"><?= $hid ?><input type="hidden" name="do" value="<?= $d['verified_at'] ? 'unverify' : 'verify' ?>"><button class="btn sm <?= $d['verified_at'] ? 'ghost' : 'pri' ?>" type="submit"><?= $d['verified_at'] ? 'Unverify' : 'Mark verified' ?></button></form>
        <?php if (!$d['is_primary']): ?><form method="post" action="/admin/domains" class="inline"><?= $hid ?><input type="hidden" name="do" value="primary"><button class="btn sm ghost" type="submit">Make primary</button></form><?php endif; ?>
        <form method="post" action="/admin/domains" class="inline" data-confirm="Remove <?= h($d['domain']) ?>? Guests using it will get an error page."><?= $hid ?><input type="hidden" name="do" value="delete"><button class="btn sm danger" type="submit">Remove</button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php layout_end();
