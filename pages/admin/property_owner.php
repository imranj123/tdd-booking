<?php
declare(strict_types=1);

$id = (int)$params['id'];
if (!val('SELECT id FROM properties WHERE id = ?', [$id])) abort(404);

$name = post('name');
$email = mb_strtolower(post('email'));
if ($name === '' || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flash('Enter the owner\'s name and a valid email.', 'err');
    redirect('/admin/properties/' . $id);
}

try {
    [$user, $link] = add_user_to_property($id, $name, $email, 'owner');
    flash($link ? "Invite sent to $email." : "$email already had an account and is now an owner.");
} catch (RuntimeException $e) {
    // Mail failed: the user exists, so give the admin the link to send by hand.
    $user = row('SELECT * FROM users WHERE email = ?', [$email]);
    $link = $user && !$user['password_hash'] ? invite_link(create_password_token((int)$user['id'], 'invite')) : null;
    flash('The owner was added, but the email didn\'t send: ' . $e->getMessage(), 'warn');
}
if ($link) flash_link('Invite link (send it on WhatsApp if the email doesn\'t arrive):', $link);
log_activity('property.owner_added', ['property_id' => $id, 'entity_type' => 'user', 'entity_id' => (int)$user['id'], 'meta' => ['email' => $email]]);
redirect('/admin/properties/' . $id);
