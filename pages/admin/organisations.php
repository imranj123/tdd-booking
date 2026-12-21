<?php
declare(strict_types=1);

// Super admin: groups of properties owned by one business. A group only labels properties for the combined report;
// who sees what always comes from each person's role on each property.
if (is_post()) {
    $do = post('do');
    if ($do === 'create') {
        $name = trim(post('name'));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 150) flash('Enter a name.', 'err');
        elseif (val('SELECT id FROM organisations WHERE name = ?', [$name])) flash('A group with that name exists.', 'err');
        else { $id = insert('organisations', ['name' => $name, 'created_at' => now(), 'updated_at' => now()]); log_activity('organisation.created', ['entity_type' => 'organisation', 'entity_id' => $id, 'meta' => ['name' => $name]]); flash('Group added.'); }
    } elseif ($do === 'assign') {
        $pid = (int)post('property_id');
        $org = (int)post('organisation_id') ?: null;
        if (val('SELECT id FROM properties WHERE id = ?', [$pid]) && ($org === null || val('SELECT id FROM organisations WHERE id = ?', [$org]))) {
            q('UPDATE properties SET organisation_id = ? WHERE id = ?', [$org, $pid]);
            log_activity('organisation.property_set', ['property_id' => $pid, 'entity_type' => 'property', 'entity_id' => $pid, 'meta' => ['organisation_id' => $org]]);
            flash('Saved.');
        }
    }
    redirect('/admin/organisations');
}
$orgs = rows('SELECT o.*, (SELECT COUNT(*) FROM properties p WHERE p.organisation_id = o.id) AS n FROM organisations o ORDER BY o.name');
$props = rows('SELECT id, name, organisation_id FROM properties ORDER BY name');
$opts = ['' => 'No group'] + array_column($orgs, 'name', 'id');
layout_start('Property groups', ['zone' => 'admin']);
page_head('Property groups', 'Group properties that belong to one business. Owners on several of them see a combined report; access still comes from each property\'s team.');
?>
<div class="grid-main"><section class="card"><h2>Properties</h2><div class="table-wrap"><table class="table"><thead><tr><th>Property</th><th>Group</th></tr></thead><tbody>
<?php foreach ($props as $x): ?><tr><td><?= h($x['name']) ?></td><td><form method="post" action="/admin/organisations" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="assign"><input type="hidden" name="property_id" value="<?= (int)$x['id'] ?>">
  <select name="organisation_id" aria-label="Group for <?= h($x['name']) ?>" data-autosubmit><?php foreach ($opts as $k => $l): ?><option value="<?= h((string)$k) ?>"<?= (string)$x['organisation_id'] === (string)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select><noscript><button class="btn sm" type="submit">Save</button></noscript></form></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<aside class="card"><h2>Groups</h2><ul class="feed"><?php foreach ($orgs as $o): ?><li><b><?= h($o['name']) ?></b> · <?= (int)$o['n'] ?> properties</li><?php endforeach; ?></ul>
<form method="post" action="/admin/organisations" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="create"><?= field('name', ['label' => 'New group', 'required' => true, 'maxlen' => 150], '') ?><button class="btn pri" type="submit">Add group</button></form></aside></div>
<?php layout_end();
